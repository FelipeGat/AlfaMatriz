//! O Caixa por baixo de Receitas e Despesas: o que entra, o que sai e o saldo de cada conta.
//! Espelha `ContaFinanceira` e `MovimentacaoFinanceira`.

use chrono::NaiveDate;
use sqlx::Row;

use crate::acoes::{Acao, Feito, regra};
use crate::dominio::Id;
use crate::funil::dinheiro;
use crate::registro::{self, MOVIMENTACAO, Valor};

/// De onde veio o dinheiro, ou para onde foi.
#[derive(Clone, Copy)]
pub(crate) struct Origem {
    /// "entrada" ou "saida".
    pub tipo: &'static str,
    /// O nome da classe no Laravel.
    pub classe: &'static str,
    pub id: Id,
}

/// O que a baixa deixou escrito. É por aqui que se acham os lançamentos que não guardaram a origem.
pub(crate) struct Baixado<'a> {
    pub conta: Option<Id>,
    pub descricao: &'a str,
    pub valor: Option<i64>,
    pub data: Option<NaiveDate>,
}

impl Acao {
    /// Trancadas antes de qualquer leitura, e sempre na mesma ordem: duas baixas juntas esperam uma pela outra.
    pub(crate) async fn trancar_contas(&mut self, mut contas: Vec<Id>) -> Feito<()> {
        contas.sort_unstable();
        contas.dedup();
        for c in contas {
            sqlx::query("SELECT id FROM contas_financeiras WHERE id = ? FOR UPDATE").bind(c).execute(self.conexao()).await?;
        }
        Ok(())
    }

    /// A conta já precisa estar trancada.
    pub(crate) async fn lancar_no_caixa(&mut self, o: Origem, conta: Id, descricao: String, valor: i64, data: NaiveDate) -> Feito<()> {
        let quem = self.quem.clone();
        let campos = vec![
            ("conta_financeira_id", conta.into()),
            ("tipo", o.tipo.into()),
            ("descricao", descricao.into()),
            ("valor", dinheiro(Some(valor))?),
            ("saldo_resultante", "0.00".into()),
            ("data", data.into()),
            ("origem_type", o.classe.into()),
            ("origem_id", o.id.into()),
        ];
        registro::inserir(self.conexao(), &quem, &MOVIMENTACAO, campos).await?;
        self.refazer_saldo(conta).await
    }

    /// O PHP não guarda de onde veio o lançamento: esses se reconhecem pelo que foi escrito.
    pub(crate) async fn achar_no_caixa(&mut self, o: Origem, b: Baixado<'_>) -> Feito<Option<Id>> {
        Ok(sqlx::query_scalar(
            "SELECT id FROM movimentacoes_financeiras
              WHERE conta_financeira_id = ? AND tipo = ?
                AND ((origem_type = ? AND origem_id = ?)
                     OR (origem_id IS NULL AND descricao = ? AND CAST(valor * 100 AS SIGNED) = ? AND data = ?))
              ORDER BY origem_id IS NULL, id DESC LIMIT 1 FOR UPDATE",
        )
        .bind(b.conta)
        .bind(o.tipo)
        .bind(o.classe)
        .bind(o.id)
        .bind(b.descricao)
        .bind(b.valor)
        .bind(b.data)
        .fetch_optional(self.conexao())
        .await?)
    }

    /// Para a baixa que ficou sem conta: a saída pode estar em qualquer uma. Todas ficam trancadas.
    /// O lançamento que é de outra despesa paga não conta.
    pub(crate) async fn achar_a_saida_sem_conta(&mut self, o: Origem, b: Baixado<'_>) -> Feito<Vec<(Id, Id)>> {
        sqlx::query("SELECT id FROM contas_financeiras ORDER BY id FOR UPDATE").fetch_all(self.conexao()).await?;
        Ok(sqlx::query_as(
            "SELECT m.id, m.conta_financeira_id FROM movimentacoes_financeiras m
              WHERE m.tipo = ?
                AND ((m.origem_type = ? AND m.origem_id = ?)
                     OR (m.origem_id IS NULL AND m.descricao = ? AND CAST(m.valor * 100 AS SIGNED) = ? AND m.data = ?
                         AND NOT EXISTS (SELECT 1 FROM contas_pagar p WHERE p.status = 'pago' AND p.conta_financeira_id = m.conta_financeira_id
                                            AND p.descricao = m.descricao AND p.valor_pago = m.valor AND p.data_pagamento = m.data)))
              ORDER BY m.id",
        )
        .bind(o.tipo)
        .bind(o.classe)
        .bind(o.id)
        .bind(b.descricao)
        .bind(b.valor)
        .bind(b.data)
        .fetch_all(self.conexao())
        .await?)
    }

    pub(crate) async fn tirar_do_caixa(&mut self, movimento: Id, conta: Id) -> Feito<()> {
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &MOVIMENTACAO, movimento).await?;
        self.refazer_saldo(conta).await
    }

    /// Escreve no lançamento antigo de onde ele veio: com outro nome, não seria mais achado na hora de desfazer.
    pub(crate) async fn amarrar_no_caixa(&mut self, o: Origem, b: Baixado<'_>) -> Feito<()> {
        self.trancar_contas(b.conta.into_iter().collect()).await?;
        if let Some(movimento) = self.achar_no_caixa(o, b).await? {
            let origem = vec![("origem_type", o.classe.into()), ("origem_id", o.id.into())];
            registro::regravar(self.conexao(), "movimentacoes_financeiras", movimento, origem).await?;
        }
        Ok(())
    }

    /// O saldo da conta é a soma do que passou por ela, na ordem das datas.
    pub(crate) async fn refazer_saldo(&mut self, conta: Id) -> Feito<()> {
        // Quem chama já trancou a conta. A soma também tranca, para ler o que acabou de entrar por outra janela: a leitura
        // comum vê o banco como estava na primeira leitura da transação.
        let linhas = sqlx::query(
            "SELECT id, CAST(IF(tipo = 'saida', -valor, valor) * 100 AS SIGNED) AS valor, CAST(saldo_resultante * 100 AS SIGNED) AS saldo
               FROM movimentacoes_financeiras WHERE conta_financeira_id = ? ORDER BY data, id FOR UPDATE",
        )
        .bind(conta)
        .fetch_all(self.conexao())
        .await?;
        let mut saldo = 0i64;
        for l in &linhas {
            saldo += l.try_get::<i64, _>("valor")?;
            if saldo.unsigned_abs() > MAIOR {
                return regra("O saldo da conta passaria do maior valor que o sistema guarda.");
            }
            if l.try_get::<i64, _>("saldo")? != saldo {
                registro::regravar(self.conexao(), "movimentacoes_financeiras", l.try_get("id")?, vec![("saldo_resultante", com_sinal(saldo))]).await?;
            }
        }
        registro::regravar(self.conexao(), "contas_financeiras", conta, vec![("saldo", com_sinal(saldo))]).await?;
        Ok(())
    }

    pub(crate) async fn confere(&mut self, sql: &'static str, id: Option<Id>, frase: &str) -> Feito<()> {
        let Some(id) = id else { return Ok(()) };
        let achou: Option<i64> = sqlx::query_scalar(sql).bind(id).fetch_optional(self.conexao()).await?;
        if achou.is_some() { Ok(()) } else { regra(frase) }
    }
}

/// O que cabe nas colunas de dinheiro, em centavos.
pub(crate) const MAIOR: u64 = 999_999_999_999;

/// O Caixa pode estar no vermelho.
pub(crate) fn com_sinal(centavos: i64) -> Valor {
    let sinal = if centavos < 0 { "-" } else { "" };
    let v = centavos.unsigned_abs();
    format!("{sinal}{}.{:02}", v / 100, v % 100).into()
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_saldo_pode_ser_negativo() {
        assert_eq!(com_sinal(-5), Valor::Texto("-0.05".into()));
        assert_eq!(com_sinal(-515_444), Valor::Texto("-5154.44".into()));
        assert_eq!(com_sinal(0), Valor::Texto("0.00".into()));
    }
}
