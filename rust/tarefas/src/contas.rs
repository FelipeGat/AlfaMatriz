//! O Caixa: as contas, o saldo de cada uma e tudo o que entrou e saiu. O que grava entrada e saída é a baixa,
//! em Receitas e Despesas (`caixa.rs`). Espelha `ContaFinanceiraController`.
//!
//! Diferente do PHP: conta com lançamento não é removida, porque o extrato iria junto; o saldo se acerta depois de
//! criada a conta, dizendo quanto o banco mostra; e acerto conta como entrada na variação, com o sinal que tem.

use std::collections::HashMap;

use chrono::{Days, NaiveDate, NaiveDateTime};
use serde::{Deserialize, Serialize};
use sqlx::Row;

use crate::acoes::{Acao, Erro, Feito, ate, dia, presente, regra};
use crate::banco::{Banco, instante, texto};
use crate::caixa::{MAIOR, com_sinal};
use crate::dominio::{Id, Instante};
use crate::faturamento::{Mes, em_reais};
use crate::historia::{self, Campo, Como, Evento};
use crate::receitas::Periodo;
use crate::registro::{self, CONTA, Campos, MOVIMENTACAO};
use crate::sessao::Quem;

const TETO: usize = 3000;
const EVENTOS: usize = 12;
const DA_CONTA: &str = "App\\Models\\ContaFinanceira";
const DA_COBRANCA: &str = "App\\Models\\Cobranca";
const DA_DESPESA: &str = "App\\Models\\ContaPagar";
const TIPOS: [(&str, &str); 4] = [("corrente", "Conta corrente"), ("poupanca", "Poupança"), ("cartao", "Cartão"), ("caixa", "Dinheiro em caixa")];

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Conta {
    pub id: Id,
    pub nome: String,
    /// "corrente", "poupanca", "cartao" ou "caixa".
    pub tipo: String,
    pub banco: Option<String>,
    pub agencia: Option<String>,
    pub numero: Option<String>,
    pub ativa: bool,
    pub saldo: i64,
    pub lancamentos: i64,
    /// Alguém já disse quanto havia nela.
    pub acertada: bool,
}

/// De onde veio o dinheiro, ou para onde foi.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct DeOnde {
    /// "receitas" ou "despesas": a tela que o mostra.
    pub tela: &'static str,
    pub id: Id,
    /// O cliente, a revenda ou o fornecedor.
    pub nome: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Movimento {
    pub id: Id,
    pub conta: Id,
    /// "entrada", "saida", "transferencia" ou "ajuste".
    pub tipo: String,
    pub descricao: String,
    /// Já com o sinal: o que sai é negativo.
    pub valor: i64,
    /// O saldo da conta depois dele.
    pub saldo: i64,
    pub data: NaiveDate,
    pub origem: Option<DeOnde>,
}

/// Quanto o saldo de uma conta mudou num dia. Com o saldo de hoje, dá o de qualquer dia.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct NoDia {
    pub dia: NaiveDate,
    pub conta: Id,
    pub valor: i64,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Adiante {
    /// Até quando vai a conta: o fim do mês de hoje.
    pub ate: NaiveDate,
    /// Em aberto com vencimento até lá, com o que já atrasou.
    pub a_receber: i64,
    pub a_pagar: i64,
    /// A despesa de um mês, pela média dos três últimos.
    pub gasto_por_mes: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct Caixa {
    /// Muda quando algo daqui muda.
    pub marca: String,
    pub hoje: NaiveDate,
    pub periodo: Periodo,
    pub contas: Vec<Conta>,
    /// O extrato do período, do mais novo para o mais antigo.
    pub itens: Vec<Movimento>,
    /// Passou do teto: ficaram os mais novos.
    pub cortada: bool,
    pub dias: Vec<NoDia>,
    pub adiante: Adiante,
}

/// Quem aponta para a conta, e fica sem ela se ela for removida.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Usos {
    pub receitas: i64,
    pub despesas: i64,
    pub recorrentes: i64,
    pub revendas: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct Ficha {
    pub conta: Conta,
    pub criada_em: Option<Instante>,
    /// Só o que ainda está em aberto ou ativo.
    pub usos: Usos,
    /// Vazio para quem não vê a Auditoria.
    pub historico: Option<Vec<Evento>>,
    pub mais_historico: bool,
}

const COLUNAS: &str = "c.id, c.nome, CAST(c.tipo AS CHAR) AS tipo, c.banco_codigo, c.agencia, c.numero_conta, c.ativo, CAST(c.saldo * 100 AS SIGNED) AS saldo,
    (SELECT COUNT(*) FROM movimentacoes_financeiras m WHERE m.conta_financeira_id = c.id) AS lancamentos,
    EXISTS (SELECT 1 FROM movimentacoes_financeiras m WHERE m.conta_financeira_id = c.id AND m.tipo = 'ajuste') AS acertada";

fn conta(l: &sqlx::mysql::MySqlRow) -> sqlx::Result<Conta> {
    Ok(Conta {
        id: l.try_get("id")?,
        nome: l.try_get("nome")?,
        tipo: l.try_get("tipo")?,
        banco: texto(l, "banco_codigo")?,
        agencia: texto(l, "agencia")?,
        numero: texto(l, "numero_conta")?,
        ativa: l.try_get("ativo")?,
        saldo: l.try_get("saldo")?,
        lancamentos: l.try_get("lancamentos")?,
        acertada: l.try_get::<i64, _>("acertada")? != 0,
    })
}

/// O que foi pago, para achar de onde veio cada lançamento.
struct Pago {
    id: Id,
    conta: Id,
    descricao: String,
    valor: i64,
    data: NaiveDate,
    nome: Option<String>,
}

/// O lançamento do PHP não guarda a origem: reconhece-se pelo que a baixa escreveu. Havendo dois iguais, de um lado ou do outro,
/// não se aponta nenhum: o PHP apaga a despesa paga e deixa a saída.
struct Origens {
    por_id: HashMap<Id, Option<String>>,
    pelo_escrito: HashMap<Escrito, Vec<Id>>,
    /// Quantos lançamentos sem origem se escrevem assim.
    lancados: HashMap<Escrito, usize>,
}
/// Conta, valor, dia e descrição.
type Escrito = (Id, i64, NaiveDate, String);
fn escrito(m: &Movimento) -> Escrito {
    (m.conta, m.valor.abs(), m.data, m.descricao.clone())
}

impl Origens {
    /// `ja_ditas`: as que têm um lançamento que diz a origem. `calados`: os que não dizem.
    fn novas<'a>(pagos: Vec<Pago>, ja_ditas: &[Id], calados: impl Iterator<Item = &'a Movimento>) -> Self {
        let mut o = Origens { por_id: HashMap::new(), pelo_escrito: HashMap::new(), lancados: HashMap::new() };
        for m in calados {
            *o.lancados.entry(escrito(m)).or_default() += 1;
        }
        for p in pagos {
            if !ja_ditas.contains(&p.id) {
                o.pelo_escrito.entry((p.conta, p.valor, p.data, p.descricao)).or_default().push(p.id);
            }
            o.por_id.insert(p.id, p.nome);
        }
        o
    }
    fn achar(&self, tela: &'static str, dita: Option<Id>, m: &Movimento) -> Option<DeOnde> {
        let id = match dita {
            Some(id) => id,
            None => match self.pelo_escrito.get(&escrito(m))?[..] {
                [uma] if self.lancados.get(&escrito(m)) == Some(&1) => uma,
                _ => return None,
            },
        };
        self.por_id.get(&id).map(|nome| DeOnde { tela, id, nome: nome.clone() })
    }
}

impl Banco {
    pub async fn marca_do_caixa(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('-', CURRENT_DATE,
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, tipo, banco_codigo, agencia, numero_conta, saldo, ativo))), 0) FROM contas_financeiras),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, conta_financeira_id, tipo, descricao, valor, saldo_resultante, data))), 0)) FROM movimentacoes_financeiras),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, valor, data_vencimento, status, conta_financeira_id))), 0) FROM contas_pagar),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, valor, data_vencimento, status, conta_financeira_id))), 0) FROM cobrancas))",
        )
        .fetch_one(self.pool())
        .await
    }

    async fn pagos(&self, sql: &'static str, p: Periodo) -> sqlx::Result<Vec<Pago>> {
        sqlx::query(sql)
            .bind(p.de)
            .bind(p.de)
            .bind(p.ate)
            .bind(p.ate)
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|l| {
                Ok(Pago {
                    id: l.try_get("id")?,
                    conta: l.try_get("conta_financeira_id")?,
                    descricao: l.try_get("descricao")?,
                    valor: l.try_get("valor")?,
                    data: l.try_get("data_pagamento")?,
                    nome: texto(l, "nome")?,
                })
            })
            .collect()
    }

    pub async fn caixa(&self, periodo: Periodo) -> sqlx::Result<Caixa> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_do_caixa().await?;
        let hoje = registro::agora().date();
        let contas = sqlx::query(sqlx::AssertSqlSafe(format!("SELECT {COLUNAS} FROM contas_financeiras c ORDER BY c.ativo DESC, c.nome, c.id")))
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(conta)
            .collect::<sqlx::Result<_>>()?;

        let linhas = sqlx::query(
            "SELECT id, conta_financeira_id, CAST(tipo AS CHAR) AS tipo, descricao, CAST(IF(tipo = 'saida', -valor, valor) * 100 AS SIGNED) AS valor,
                    CAST(saldo_resultante * 100 AS SIGNED) AS saldo, data, origem_type, origem_id
               FROM movimentacoes_financeiras WHERE (? IS NULL OR data >= ?) AND (? IS NULL OR data <= ?) ORDER BY data DESC, id DESC LIMIT ?",
        )
        .bind(periodo.de)
        .bind(periodo.de)
        .bind(periodo.ate)
        .bind(periodo.ate)
        .bind(TETO as u32 + 1)
        .fetch_all(self.pool())
        .await?;
        let mut itens = vec![];
        for l in linhas.iter().take(TETO) {
            let m = Movimento {
                id: l.try_get("id")?,
                conta: l.try_get("conta_financeira_id")?,
                tipo: l.try_get("tipo")?,
                descricao: l.try_get("descricao")?,
                valor: l.try_get("valor")?,
                saldo: l.try_get("saldo")?,
                data: l.try_get("data")?,
                origem: None,
            };
            itens.push((m, l.try_get::<Option<Id>, _>("origem_id")?.zip(l.try_get::<Option<String>, _>("origem_type")?)));
        }
        let ditas = |classe: &str| -> Vec<Id> { itens.iter().filter_map(|(_, o)| o.as_ref().filter(|o| o.1 == classe).map(|o| o.0)).collect() };
        let calados = |tipo: &'static str| itens.iter().filter(move |(m, o)| o.is_none() && m.tipo == tipo).map(|(m, _)| m);
        let recebidas = Origens::novas(
            self.pagos(
                "SELECT b.id, b.conta_financeira_id, b.descricao, CAST(COALESCE(b.valor_pago, b.valor) * 100 AS SIGNED) AS valor, b.data_pagamento, COALESCE(c.nome, r.nome) AS nome
                   FROM cobrancas b LEFT JOIN clientes c ON c.id = b.cliente_id LEFT JOIN revendas r ON r.id = b.revenda_id
                  WHERE b.status = 'pago' AND b.conta_financeira_id IS NOT NULL AND b.data_pagamento IS NOT NULL
                    AND (? IS NULL OR b.data_pagamento >= ?) AND (? IS NULL OR b.data_pagamento <= ?)",
                periodo,
            )
            .await?,
            &ditas(DA_COBRANCA),
            calados("entrada"),
        );
        let pagas = Origens::novas(
            self.pagos(
                "SELECT p.id, p.conta_financeira_id, p.descricao, CAST(COALESCE(p.valor_pago, p.valor) * 100 AS SIGNED) AS valor, p.data_pagamento,
                        COALESCE(NULLIF(f.nome_fantasia, ''), f.razao_social) AS nome
                   FROM contas_pagar p LEFT JOIN fornecedores f ON f.id = p.fornecedor_id
                  WHERE p.status = 'pago' AND p.conta_financeira_id IS NOT NULL AND p.data_pagamento IS NOT NULL
                    AND (? IS NULL OR p.data_pagamento >= ?) AND (? IS NULL OR p.data_pagamento <= ?)",
                periodo,
            )
            .await?,
            &ditas(DA_DESPESA),
            calados("saida"),
        );
        let itens = itens
            .into_iter()
            .map(|(mut m, origem)| {
                let dita = |classe: &str| origem.as_ref().filter(|o| o.1 == classe).map(|o| o.0);
                m.origem = match m.tipo.as_str() {
                    "entrada" => recebidas.achar("receitas", dita(DA_COBRANCA), &m),
                    "saida" => pagas.achar("despesas", dita(DA_DESPESA), &m),
                    _ => None,
                };
                m
            })
            .collect();

        let dias = sqlx::query(
            "SELECT data, conta_financeira_id, CAST(SUM(IF(tipo = 'saida', -valor, valor)) * 100 AS SIGNED) AS valor
               FROM movimentacoes_financeiras GROUP BY data, conta_financeira_id ORDER BY data, conta_financeira_id",
        )
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| Ok(NoDia { dia: l.try_get("data")?, conta: l.try_get("conta_financeira_id")?, valor: l.try_get("valor")? }))
        .collect::<sqlx::Result<_>>()?;
        Ok(Caixa { marca, hoje, periodo, contas, itens, cortada: linhas.len() > TETO, dias, adiante: self.adiante(hoje).await? })
    }

    async fn adiante(&self, hoje: NaiveDate) -> sqlx::Result<Adiante> {
        let ate = Mes::de(hoje).fim();
        // A janela é fechada, e sem canceladas: as que se repetem já nascem para a frente, e inflavam a média (`folgaDeCaixa`, no Centro de Controle).
        let l = sqlx::query(
            "SELECT (SELECT CAST(COALESCE(SUM(valor), 0) * 100 AS SIGNED) FROM cobrancas WHERE status = 'pendente' AND data_vencimento <= ?) AS a_receber,
                    (SELECT CAST(COALESCE(SUM(valor), 0) * 100 AS SIGNED) FROM contas_pagar WHERE status = 'em_aberto' AND data_vencimento <= ?) AS a_pagar,
                    (SELECT CAST(COALESCE(SUM(valor), 0) / 3 * 100 AS SIGNED) FROM contas_pagar WHERE status <> 'cancelado' AND data_vencimento BETWEEN ? - INTERVAL 3 MONTH AND ?) AS gasto",
        )
        .bind(ate)
        .bind(ate)
        .bind(hoje)
        .bind(hoje)
        .fetch_one(self.pool())
        .await?;
        Ok(Adiante { ate, a_receber: l.try_get("a_receber")?, a_pagar: l.try_get("a_pagar")?, gasto_por_mes: l.try_get("gasto")? })
    }

    pub async fn ficha_da_conta(&self, id: Id, quem: &Quem) -> sqlx::Result<Option<Ficha>> {
        let sql = format!(
            "SELECT {COLUNAS}, CAST(c.created_at AS DATETIME) AS created_at,
                    (SELECT COUNT(*) FROM cobrancas WHERE conta_financeira_id = c.id AND status = 'pendente') AS receitas,
                    (SELECT COUNT(*) FROM contas_pagar WHERE conta_financeira_id = c.id AND status = 'em_aberto') AS despesas,
                    (SELECT COUNT(*) FROM contas_fixas_pagar WHERE conta_financeira_id = c.id AND ativo = 1) AS recorrentes,
                    (SELECT COUNT(*) FROM revendas WHERE conta_financeira_id = c.id) AS revendas
               FROM contas_financeiras c WHERE c.id = ?"
        );
        let Some(l) = sqlx::query(sqlx::AssertSqlSafe(sql)).bind(id).fetch_optional(self.pool()).await? else { return Ok(None) };
        let (historico, mais_historico) = if quem.caixa.historico {
            let mut h = historia::ler(self, DA_CONTA, id, EVENTOS, CAMPOS).await?;
            let mais = h.len() > EVENTOS;
            h.truncate(EVENTOS);
            (Some(h), mais)
        } else {
            (None, false)
        };
        Ok(Some(Ficha {
            conta: conta(&l)?,
            criada_em: l.try_get::<Option<NaiveDateTime>, _>("created_at")?.map(instante),
            usos: Usos {
                receitas: l.try_get("receitas")?,
                despesas: l.try_get("despesas")?,
                recorrentes: l.try_get("recorrentes")?,
                revendas: l.try_get("revendas")?,
            },
            historico,
            mais_historico,
        }))
    }
}

const CAMPOS: &[Campo] = &[
    ("nome", "Nome", Como::Texto),
    ("tipo", "Tipo", Como::Nomes(&TIPOS)),
    ("banco_codigo", "Banco", Como::Texto),
    ("agencia", "Agência", Como::Texto),
    ("numero_conta", "Número", Como::Texto),
    ("ativo", "Situação", Como::Nomes(&[("1", "Ativa"), ("0", "Desativada")])),
];

// ---- o que se grava -------------------------------------------------------------------------

/// Os campos do formulário. Ao mudar, o que falta fica como está.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Dados {
    pub nome: Option<String>,
    pub tipo: Option<String>,
    #[serde(deserialize_with = "presente")]
    pub banco: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub agencia: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub numero: Option<Option<String>>,
    pub ativa: Option<bool>,
    /// Só ao criar: quanto já havia, e em que dia.
    pub saldo: Option<i64>,
    pub dia: Option<String>,
}

/// Quanto o banco mostra no fim de um dia.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Acerto {
    pub saldo: Option<i64>,
    /// Sem dizer, hoje.
    pub dia: Option<String>,
}

const SUMIU: Erro = Erro::NaoAchou("Esta conta não existe mais.");

fn colunas(d: Dados) -> Feito<Campos> {
    let mut campos: Campos = vec![];
    if let Some(n) = d.nome {
        let Some(n) = ate(Some(n), 255, "Nome")? else { return regra("Diga o nome da conta.") };
        campos.push(("nome", n.into()));
    }
    if let Some(t) = d.tipo {
        if !TIPOS.iter().any(|x| x.0 == t) {
            return regra("Escolha o tipo da conta.");
        }
        campos.push(("tipo", t.into()));
    }
    for (campo, valor, limite, nome) in
        [("banco_codigo", d.banco, 10, "Código do banco"), ("agencia", d.agencia, 20, "Agência"), ("numero_conta", d.numero, 30, "Número da conta")]
    {
        if let Some(v) = valor {
            campos.push((campo, ate(v, limite, nome)?.into()));
        }
    }
    if let Some(a) = d.ativa {
        campos.push(("ativo", a.into()));
    }
    Ok(campos)
}

/// Com o sinal na frente: "−R$ 5,00".
fn falado(centavos: i64) -> String {
    format!("{}{}", if centavos < 0 { "−" } else { "" }, em_reais(centavos.abs()))
}

impl Acao {
    async fn trancar_conta(&mut self, id: Id) -> Feito<()> {
        let achou: Option<Id> = sqlx::query_scalar("SELECT id FROM contas_financeiras WHERE id = ? FOR UPDATE").bind(id).fetch_optional(self.conexao()).await?;
        achou.map(|_| ()).ok_or(SUMIU)
    }

    pub async fn criar_conta(&mut self, mut d: Dados) -> Feito<Id> {
        d.nome.get_or_insert_default();
        d.tipo.get_or_insert_default();
        d.ativa.get_or_insert(true);
        let acerto = Acerto { saldo: d.saldo.take(), dia: d.dia.take() };
        let mut campos = colunas(d)?;
        campos.push(("saldo", "0".into()));
        let quem = self.quem.clone();
        let id = registro::inserir(self.conexao(), &quem, &CONTA, campos).await?;
        if acerto.saldo.is_some() {
            self.acertar_saldo(id, acerto).await?;
        }
        Ok(id)
    }

    pub async fn mudar_conta(&mut self, id: Id, d: Dados) -> Feito<()> {
        self.trancar_conta(id).await?;
        let campos = colunas(d)?;
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &CONTA, id, campos).await?;
        Ok(())
    }

    /// Com lançamento não: o banco apagaria o extrato junto, e a receita ou a despesa paga não acharia mais o dela.
    pub async fn excluir_conta(&mut self, id: Id) -> Feito<()> {
        self.trancar_conta(id).await?;
        let lancamentos: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM movimentacoes_financeiras WHERE conta_financeira_id = ?").bind(id).fetch_one(self.conexao()).await?;
        if lancamentos > 0 {
            return regra("Esta conta tem lançamentos, e o extrato sumiria com ela. Desative em vez de remover.");
        }
        let quem = self.quem.clone();
        Ok(registro::excluir(self.conexao(), &quem, &CONTA, id).await?)
    }

    /// Lança a diferença entre o que o banco mostra e o que está aqui no fim do dia. Devolve o quanto.
    pub async fn acertar_saldo(&mut self, id: Id, a: Acerto) -> Feito<i64> {
        let hoje = registro::agora().date();
        let data = dia(a.dia, "Dia do saldo")?.unwrap_or(hoje);
        if data > hoje {
            return regra("O dia do saldo não pode ser depois de hoje.");
        }
        if data < hoje - Days::new(365 * 20) {
            return regra("Dia do saldo: data inválida.");
        }
        let Some(saldo) = a.saldo else { return regra("Diga quanto o banco mostra.") };
        if saldo.unsigned_abs() > MAIOR {
            return regra("O valor é grande demais.");
        }
        self.trancar_conta(id).await?;
        let l = sqlx::query(
            "SELECT CAST(COALESCE(SUM(IF(tipo = 'saida', -valor, valor)), 0) * 100 AS SIGNED) AS saldo, COUNT(*) AS quantos,
                    EXISTS (SELECT 1 FROM movimentacoes_financeiras WHERE conta_financeira_id = ? AND tipo = 'ajuste') AS acertada
               FROM movimentacoes_financeiras WHERE conta_financeira_id = ? AND data <= ?",
        )
        .bind(id)
        .bind(id)
        .bind(data)
        .fetch_one(self.conexao())
        .await?;
        let (tinha, quantos): (i64, i64) = (l.try_get("saldo")?, l.try_get("quantos")?);
        let diferenca = saldo - tinha;
        // Na primeira vez, o zero também se anota: é a pessoa dizendo que o saldo está certo.
        if diferenca == 0 && l.try_get::<i64, _>("acertada")? != 0 {
            return regra(format!("O saldo desse dia já é {}. Não há o que acertar.", falado(saldo)));
        }
        if diferenca.unsigned_abs() > MAIOR {
            return regra("O valor é grande demais.");
        }
        let quem = self.quem.clone();
        let campos: Campos = vec![
            ("conta_financeira_id", id.into()),
            ("tipo", "ajuste".into()),
            ("descricao", if quantos == 0 { "Saldo inicial" } else { "Acerto de saldo" }.into()),
            ("valor", com_sinal(diferenca)),
            ("saldo_resultante", com_sinal(saldo)),
            ("data", data.into()),
        ];
        registro::inserir(self.conexao(), &quem, &MOVIMENTACAO, campos).await?;
        self.refazer_saldo(id).await?;
        Ok(diferenca)
    }

    /// Só o acerto sai por aqui: entrada e saída se desfazem na receita ou na despesa.
    pub async fn desfazer_acerto(&mut self, id: Id) -> Feito<()> {
        const NAO_HA: Erro = Erro::NaoAchou("Este acerto não existe mais.");
        let conta: Option<Id> =
            sqlx::query_scalar("SELECT conta_financeira_id FROM movimentacoes_financeiras WHERE id = ?").bind(id).fetch_optional(self.conexao()).await?;
        // A conta primeiro, como em todo o resto; o lançamento se lê de novo com ela trancada.
        let conta = conta.ok_or(NAO_HA)?;
        self.trancar_conta(conta).await?;
        let tipo: Option<String> = sqlx::query_scalar("SELECT CAST(tipo AS CHAR) FROM movimentacoes_financeiras WHERE id = ? AND conta_financeira_id = ? FOR UPDATE")
            .bind(id)
            .bind(conta)
            .fetch_optional(self.conexao())
            .await?;
        if tipo.ok_or(NAO_HA)? != "ajuste" {
            return regra("Só o acerto de saldo se desfaz aqui. A entrada e a saída se desfazem em Receitas e em Despesas.");
        }
        self.tirar_do_caixa(id, conta).await
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn a_origem_de_quem_nao_a_guardou() {
        let data: NaiveDate = "2026-10-20".parse().unwrap();
        let pago = |id, descricao: &str| Pago { id, conta: 1, descricao: descricao.into(), valor: 1000, data, nome: Some(format!("F{id}")) };
        let mov = |descricao: &str| Movimento { id: 9, conta: 1, tipo: "saida".into(), descricao: descricao.into(), valor: -1000, saldo: 0, data, origem: None };
        let calados = ["Luz", "Café", "Café", "Gás", "Água", "Água"].map(mov);
        let pagos = vec![pago(1, "Luz"), pago(2, "Café"), pago(3, "Café"), pago(4, "Dita"), pago(5, "Gás"), pago(6, "Gás"), pago(7, "Água")];
        let o = Origens::novas(pagos, &[4, 5], calados.iter());
        let id = |dita, m: &Movimento| o.achar("despesas", dita, m).map(|x| x.id);
        assert_eq!(id(None, &mov("Luz")), Some(1));
        assert_eq!(id(None, &mov("Café")), None, "duas iguais");
        assert_eq!(id(None, &mov("Dita")), None, "já é de outro lançamento");
        assert_eq!(id(None, &mov("Gás")), Some(6), "a outra já tem o dela");
        assert_eq!(id(None, &mov("Água")), None, "dois lançamentos, e só uma despesa sobrou");
        assert_eq!(id(Some(4), &mov("Outro nome")), Some(4));
        assert_eq!(id(Some(99), &mov("Luz")), None, "a despesa saiu");
        assert_eq!(id(None, &Movimento { conta: 2, ..mov("Luz") }), None);
    }

    #[test]
    fn o_saldo_falado() {
        assert_eq!((falado(-515_444), falado(5)), ("−R$ 5.154,44".into(), "R$ 0,05".into()));
    }
}
