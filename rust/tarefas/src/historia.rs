//! Quem mexeu no quê, lido da auditoria do Laravel e escrito como gente lê.

use std::collections::HashMap;

use chrono::{NaiveDate, NaiveDateTime};
use serde::Serialize;
use serde_json::Value;
use sqlx::Row;

use crate::banco::{Banco, texto};
use crate::dominio::Id;
use crate::faturamento::{Mes, em_reais};

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Mudou {
    pub campo: String,
    pub de: Option<String>,
    pub para: Option<String>,
}
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Evento {
    pub acao: String,
    pub por: String,
    pub em: NaiveDateTime,
    /// O arquivo que alguém baixou.
    pub arquivo: Option<String>,
    pub mudou: Vec<Mudou>,
}

/// Como o que está gravado se lê.
#[derive(Clone, Copy)]
pub(crate) enum Como {
    Texto,
    Dinheiro,
    Dia,
    Mes,
    Nomes(&'static [(&'static str, &'static str)]),
    /// O número é de outra tabela, que tem uma coluna `nome`.
    De(&'static str),
}
/// A coluna, o nome dela na tela e como se lê.
pub(crate) type Campo = (&'static str, &'static str, Como);
type Nomes = HashMap<&'static str, HashMap<String, String>>;

/// As mais novas primeiro, uma a mais que `quantos`: é como se sabe que há outras.
/// A conferência do boleto grava a hora dela de hora em hora: isso não é alguém mexendo, e enterrava o resto.
pub(crate) async fn ler(banco: &Banco, classe: &str, id: Id, quantos: usize, campos: &'static [Campo]) -> sqlx::Result<Vec<Evento>> {
    let mut nomes = Nomes::new();
    for (coluna, _, como) in campos {
        if let Como::De(tabela) = como {
            let nome = if *tabela == "fornecedores" { "COALESCE(NULLIF(nome_fantasia, ''), razao_social)" } else { "nome" };
            let lidos = sqlx::query(sqlx::AssertSqlSafe(format!("SELECT id, {nome} AS nome FROM {tabela}")))
                .fetch_all(banco.pool())
                .await?
                .iter()
                .map(|l| Ok((l.try_get::<Id, _>("id")?.to_string(), l.try_get("nome")?)))
                .collect::<sqlx::Result<_>>()?;
            nomes.insert(coluna, lidos);
        }
    }
    sqlx::query(
        "SELECT acao, descricao, usuario_nome, CAST(alteracoes AS CHAR) AS alteracoes, CAST(created_at AS DATETIME) AS quando
           FROM auditorias
          WHERE auditavel_type = ? AND auditavel_id = ?
            AND NOT (COALESCE(JSON_LENGTH(alteracoes), 0) = 1 AND JSON_CONTAINS_PATH(alteracoes, 'one', '$.mp_conferido_em'))
          ORDER BY created_at DESC, id DESC LIMIT ?",
    )
    .bind(classe)
    .bind(id)
    .bind(quantos as u32 + 1)
    .fetch_all(banco.pool())
    .await?
    .iter()
    .map(|l| {
        let acao: String = l.try_get("acao")?;
        Ok(Evento {
            arquivo: if acao == "baixou" { texto(l, "descricao")? } else { None },
            acao,
            por: texto(l, "usuario_nome")?.unwrap_or_else(|| "Sistema".into()),
            em: l.try_get("quando")?,
            mudou: mudancas(texto(l, "alteracoes")?, campos, &nomes),
        })
    })
    .collect()
}

/// O antes e o depois. Campo que não está na lista não aparece.
fn mudancas(json: Option<String>, campos: &[Campo], nomes: &Nomes) -> Vec<Mudou> {
    let Some(Value::Object(tudo)) = json.and_then(|j| serde_json::from_str(&j).ok()) else { return vec![] };
    tudo.into_iter()
        .filter_map(|(campo, par)| {
            let &(coluna, nome, como) = campos.iter().find(|c| c.0 == campo)?;
            let ler = |lado: &str| legivel(como, par.get(lado)?, nomes.get(coluna));
            let (de, para) = (ler("de"), ler("para"));
            (de.is_some() || para.is_some()).then(|| Mudou { campo: nome.into(), de, para })
        })
        .collect()
}

fn legivel(como: Como, valor: &Value, nomes: Option<&HashMap<String, String>>) -> Option<String> {
    let cru = match valor {
        Value::Null => return None,
        Value::String(t) if t.trim().is_empty() => return None,
        Value::String(t) => t.clone(),
        Value::Bool(b) => u8::from(*b).to_string(),
        outro => outro.to_string(),
    };
    Some(match como {
        Como::Texto => cru,
        Como::Dinheiro => cru.parse::<f64>().map_or(cru, |v| em_reais((v * 100.0).round() as i64)),
        Como::Dia => cru.get(..10).and_then(|d| d.parse::<NaiveDate>().ok()).map_or(cru, |d| d.format("%d/%m/%Y").to_string()),
        Como::Mes => Mes::ler(&cru).map_or(cru, |m| m.comeco().format("%m/%Y").to_string()),
        Como::Nomes(lista) => lista.iter().find(|n| n.0 == cru).map_or(cru, |n| n.1.into()),
        Como::De(_) => nomes.and_then(|n| n.get(&cru).cloned()).unwrap_or_else(|| "cadastro removido".into()),
    })
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_historico_como_gente_le() {
        let nomes = HashMap::from([("conta_financeira_id", HashMap::from([("1".to_owned(), "Banco".to_owned())]))]);
        let m = mudancas(
            Some(r#"{"valor":{"de":"10.50","para":"1200.00"},"status":{"de":"pendente","para":"pago"},"conta_financeira_id":{"de":null,"para":1},"data_pagamento":{"de":null,"para":"2026-12-29 00:00:00"},"detalhamento":{"de":null,"para":"[]"},"mp_status":{"de":"pending","para":"novidade"}}"#.into()),
            crate::receitas::CAMPOS,
            &nomes,
        );
        let ver = |c: &str| m.iter().find(|x| x.campo == c).map(|x| (x.de.clone().unwrap_or_default(), x.para.clone().unwrap_or_default())).unwrap();
        assert_eq!(ver("Valor"), ("R$ 10,50".into(), "R$ 1.200,00".into()));
        assert_eq!(ver("Situação"), ("Em aberto".into(), "Recebida".into()));
        assert_eq!(ver("Conta"), ("".into(), "Banco".into()));
        assert_eq!(ver("Recebida em").1, "29/12/2026");
        assert_eq!(ver("Boleto").1, "novidade");
        assert_eq!(m.len(), 5);
        assert!(mudancas(Some("lixo".into()), crate::receitas::CAMPOS, &nomes).is_empty());
    }
}
