//! Projetos: por onde anda o trabalho de cada produto da casa. Veio de `PainelVixcard`.
//!
//! O que está em curso a tela já tem, ao vivo, no próprio quadro. Daqui sai só o que passou e o que
//! vem: o ritmo das últimas semanas, o que foi ao ar e os compromissos.

use std::collections::BTreeMap;

use chrono::NaiveDate;
use serde::Serialize;
use sqlx::Row;

use crate::agenda::{self, Compromisso};
use crate::banco::{Banco, FIM, instante, quando, texto};
use crate::dominio::{Id, Instante};
use crate::registro;
use crate::sessao::Quem;

/// Quantas semanas de ritmo. A última termina hoje.
pub const SEMANAS: usize = 8;

/// Os sistemas que são projeto da casa. Os da VixCard saíram daqui em 31/10/2026.
const DA_CASA: &str = "s.ativo = 1 AND s.natureza IN ('produto','interno')";
/// A arquivada saiu do quadro sem ser feita.
const CONCLUIDA: &str = "t.status = 'concluida' AND t.deleted_at IS NULL AND t.arquivada_em IS NULL";

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct NoAr {
    pub data: NaiveDate,
    pub versao: Option<String>,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Projeto {
    pub id: Id,
    /// Onde se entra no sistema.
    pub url: Option<String>,
    pub concluidas: i64,
    /// Quantas em cada semana, da mais antiga à que termina hoje.
    pub semanas: [i64; SEMANAS],
    /// O último changelog publicado.
    pub no_ar: Option<NoAr>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Projetos {
    pub hoje: NaiveDate,
    pub projetos: Vec<Projeto>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Concluida {
    pub id: Id,
    pub titulo: String,
    pub em: Option<Instante>,
    pub responsavel: Option<Id>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Publicada {
    pub id: Id,
    pub data: NaiveDate,
    pub versao: Option<String>,
    pub titulo: Option<String>,
}

/// Reunião que o dono dela dividiu com quem pede.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Reuniao {
    pub id: Id,
    pub titulo: String,
    pub resumo: Option<String>,
    pub em: Option<Instante>,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Historia {
    pub concluidas: Vec<Concluida>,
    pub publicadas: Vec<Publicada>,
    /// Só para quem vê a Agenda.
    pub compromissos: Vec<Compromisso>,
    pub reunioes: Vec<Reuniao>,
}

impl Banco {
    pub async fn projetos(&self) -> sqlx::Result<Projetos> {
        let hoje = registro::agora().date();
        let mut tx = self.pool().begin().await?;
        let mut por: BTreeMap<Id, Projeto> = BTreeMap::new();
        for l in sqlx::query(sqlx::AssertSqlSafe(format!("SELECT s.id, s.url_acesso FROM sistemas s WHERE {DA_CASA}"))).fetch_all(&mut *tx).await? {
            let id = l.try_get("id")?;
            por.insert(id, Projeto { id, url: texto(&l, "url_acesso")?, ..Projeto::default() });
        }
        // Semana 0 é a que termina hoje; tudo o que passou das oito vira uma linha só.
        let ritmo = sqlx::query(sqlx::AssertSqlSafe(format!(
            "SELECT t.sistema_id, CAST(LEAST(GREATEST(DATEDIFF(?, {FIM}), 0) DIV 7, {SEMANAS}) AS SIGNED) AS semana, COUNT(*) AS quantas
               FROM tarefas t WHERE {CONCLUIDA} AND t.sistema_id IS NOT NULL GROUP BY 1, 2"
        )))
        .bind(hoje)
        .fetch_all(&mut *tx)
        .await?;
        for l in ritmo {
            let Some(p) = por.get_mut(&l.try_get::<Id, _>("sistema_id")?) else { continue };
            let quantas: i64 = l.try_get("quantas")?;
            p.concluidas += quantas;
            if let Some(lugar) = (SEMANAS - 1).checked_sub(l.try_get::<i64, _>("semana")? as usize) {
                p.semanas[lugar] = quantas;
            }
        }
        let ultimas = sqlx::query(
            "SELECT a.sistema_id, a.data, a.versao FROM atualizacoes a
              WHERE NOT EXISTS (SELECT 1 FROM atualizacoes b WHERE b.sistema_id = a.sistema_id
                    AND (b.data > a.data OR (b.data = a.data AND b.id > a.id)))",
        )
        .fetch_all(&mut *tx)
        .await?;
        for l in ultimas {
            if let Some(p) = por.get_mut(&l.try_get::<Id, _>("sistema_id")?) {
                p.no_ar = Some(NoAr { data: l.try_get("data")?, versao: texto(&l, "versao")? });
            }
        }
        tx.commit().await?;
        Ok(Projetos { hoje, projetos: por.into_values().collect() })
    }

    /// Vazio se não é um projeto da casa.
    pub async fn historia_do_projeto(&self, id: Id, quem: &Quem) -> sqlx::Result<Option<Historia>> {
        let mut tx = self.pool().begin().await?;
        let existe: Option<Id> = sqlx::query_scalar(sqlx::AssertSqlSafe(format!("SELECT s.id FROM sistemas s WHERE s.id = ? AND {DA_CASA}")))
            .bind(id)
            .fetch_optional(&mut *tx)
            .await?;
        if existe.is_none() {
            return Ok(None);
        }
        let concluidas = sqlx::query(sqlx::AssertSqlSafe(format!(
            "SELECT t.id, t.titulo, t.responsavel_id, {FIM} AS fim FROM tarefas t
              WHERE {CONCLUIDA} AND t.sistema_id = ? ORDER BY fim DESC, t.id DESC LIMIT 12"
        )))
        .bind(id)
        .fetch_all(&mut *tx)
        .await?
        .iter()
        .map(|l| Ok(Concluida { id: l.try_get("id")?, titulo: l.try_get("titulo")?, em: quando(l, "fim")?, responsavel: l.try_get("responsavel_id")? }))
        .collect::<sqlx::Result<_>>()?;
        let publicadas = sqlx::query("SELECT id, data, versao, titulo FROM atualizacoes WHERE sistema_id = ? ORDER BY data DESC, id DESC LIMIT 4")
            .bind(id)
            .fetch_all(&mut *tx)
            .await?
            .iter()
            .map(|l| Ok(Publicada { id: l.try_get("id")?, data: l.try_get("data")?, versao: texto(l, "versao")?, titulo: texto(l, "titulo")? }))
            .collect::<sqlx::Result<_>>()?;
        let compromissos = if quem.agenda.ler { agenda::do_sistema(&mut tx, id, registro::agora().date()).await? } else { vec![] };
        let reunioes = sqlx::query(
            "SELECT r.id, r.titulo, r.resumo, r.created_at FROM secretario_reunioes r
              WHERE r.sistema_id = ? AND r.user_id <> ?
                AND EXISTS (SELECT 1 FROM secretario_reuniao_participantes p WHERE p.reuniao_id = r.id AND p.user_id = ?)
              ORDER BY r.id DESC LIMIT 8",
        )
        .bind(id)
        .bind(quem.id)
        .bind(quem.id)
        .fetch_all(&mut *tx)
        .await?
        .iter()
        .map(|l| {
            let em = l.try_get_unchecked::<Option<chrono::NaiveDateTime>, _>("created_at")?.map(instante);
            Ok(Reuniao { id: l.try_get("id")?, titulo: l.try_get("titulo")?, resumo: texto(l, "resumo")?, em })
        })
        .collect::<sqlx::Result<_>>()?;
        tx.commit().await?;
        Ok(Some(Historia { concluidas, publicadas, compromissos, reunioes }))
    }
}
