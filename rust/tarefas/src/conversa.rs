//! A conversa de cada tarefa e a lista de conversas. Espelha `ChatDaTarefa`.

use std::collections::HashMap;

use chrono::Utc;
use serde::Serialize;
use sqlx::{MySqlConnection, Row};

use crate::acoes::{Acao, Erro, Feito, ate, marcar_lido, regra};
use crate::banco::{Banco, quando};
use crate::detalhe::Comentario;
use crate::dominio::*;
use crate::registro;
use crate::sessao::Quem;

/// Antes desta data não havia leitura marcada: nada dali conta como novo.
const CORTE: &str = "2026-12-02 00:00:00";
const SEGUNDOS_LIGADO: i64 = 75;

/// Participa quem abriu, faz, valida, pergunta ou foi chamado. Oito vezes o mesmo número.
macro_rules! participa {
    () => {
        "t.arquivada_em IS NULL AND (t.criado_por_id = ? OR t.responsavel_id = ? OR t.pergunta_para_id = ?
           OR t.interlocutor_id = ?
           OR EXISTS (SELECT 1 FROM chat_participantes p WHERE p.tarefa_id = t.id AND p.user_id = ?)
           OR EXISTS (SELECT 1 FROM tarefa_eventos e WHERE e.tarefa_id = t.id AND e.saiu_em IS NULL AND e.apontado_id = ?))"
    };
}

#[derive(Debug, Clone, Copy, Default)]
pub struct Acesso {
    pub participa: bool,
    pub ler: bool,
    pub escrever: bool,
}

pub async fn acesso(c: &mut MySqlConnection, tarefa: Id, quem: &Quem) -> sqlx::Result<Acesso> {
    let n: i64 = sqlx::query_scalar(concat!("SELECT COUNT(*) FROM tarefas t WHERE t.id = ? AND ", participa!()))
        .bind(tarefa)
        .bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id)
        .fetch_one(&mut *c)
        .await?;
    let participa = n > 0;
    let escrever = participa || quem.triar;
    // Encerrada, a conversa vira histórico, que todo mundo do quadro lê.
    let ler = escrever || {
        let n: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM tarefas t WHERE t.id = ? AND (t.status IN ('concluida','cancelada')
                OR EXISTS (SELECT 1 FROM tarefa_comentarios c WHERE c.tarefa_id = t.id AND c.autor_id = ?))",
        )
            .bind(tarefa)
            .bind(quem.id)
            .fetch_one(&mut *c)
            .await?;
        n > 0
    };
    Ok(Acesso { participa, ler, escrever })
}

pub async fn comentarios(c: &mut MySqlConnection, tarefa: Id) -> sqlx::Result<Vec<Comentario>> {
    sqlx::query(
        "SELECT id, autor_id, corpo, created_at, pergunta, editado_em FROM tarefa_comentarios
          WHERE tarefa_id = ? ORDER BY created_at, id",
    )
    .bind(tarefa)
    .fetch_all(c)
    .await?
    .iter()
    .map(|l| {
        Ok(Comentario {
            id: l.try_get("id")?,
            autor: l.try_get("autor_id")?,
            texto: l.try_get("corpo")?,
            em: quando(l, "created_at")?.unwrap_or_default(),
            pergunta: l.try_get("pergunta")?,
            editado: quando(l, "editado_em")?.is_some(),
        })
    })
    .collect()
}

pub async fn novas(c: &mut MySqlConnection, tarefa: Id, eu: Id) -> sqlx::Result<u32> {
    let n: i64 = sqlx::query_scalar(
        "SELECT COUNT(*) FROM tarefa_comentarios c
           LEFT JOIN chat_leituras l ON l.tarefa_id = c.tarefa_id AND l.user_id = ?
          WHERE c.tarefa_id = ? AND c.autor_id <> ? AND c.id > COALESCE(l.lido_ate_id, 0) AND c.created_at >= ?",
    )
    .bind(eu)
    .bind(tarefa)
    .bind(eu)
    .bind(CORTE)
    .fetch_one(c)
    .await?;
    Ok(n as u32)
}

#[derive(Debug, Serialize)]
pub struct NaLista {
    pub tarefa: Id,
    pub titulo: String,
    pub etapa: Etapa,
    /// Encerrada há mais de uma semana.
    pub velha: bool,
    pub novas: u32,
    pub pergunta_para_voce: bool,
    pub autor: Option<Id>,
    pub previa: String,
    pub em: Instante,
}

/// A última mensagem, como aparece no card.
#[derive(Debug, Serialize)]
pub struct Previa {
    pub autor: Option<Id>,
    pub texto: String,
    pub em: Instante,
}

#[derive(Debug, Serialize)]
pub struct Lista {
    pub conversas: Vec<NaLista>,
    /// De toda tarefa em curso cuja conversa a pessoa pode ler, e não só daquelas em que ela está.
    /// Vem por aqui, e não no quadro, porque o quadro é o mesmo para todo mundo.
    pub previas: HashMap<Id, Previa>,
    /// Só para quem vê as conversas do T3 (T-942). Vem por aqui, e não no card, porque o card é o
    /// mesmo para todas as telas abertas.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub t3: Option<T3>,
    pub som: bool,
}

/// O que o botão do T3 precisa: voltar à conversa da tarefa ou começar uma.
#[derive(Debug, Serialize)]
pub struct T3 {
    pub links: HashMap<Id, String>,
    /// O repositório de cada sistema: é por ele que o T3 acha o projeto da conversa nova.
    pub repositorios: HashMap<Id, &'static str>,
    /// Fora da produção os números são de outras tarefas: a conversa nova nasce avisada de que é teste.
    pub ensaio: bool,
}

/// Sistema que não está aqui começa sem projeto, e a pessoa escolhe no T3.
fn repositorio(slug: &str) -> Option<&'static str> {
    Some(match slug {
        "alfacontrol" => "FelipeGat/AlfaControl",
        "alfadeploy" => "rossini06/alfa-deploy",
        "alfagym" => "FelipeGat/AlfaGym",
        "alfahome" => "FelipeGat/AlfaHome",
        "alfajornada" => "FelipeGat/AlfaJornada",
        "alfamatriz" => "FelipeGat/AlfaMatriz",
        "alfamed" => "FelipeGat/AlfaHealth",
        "alfamobi" => "FelipeGat/alfa-mobile",
        "alfaschool" => "rossini06/AlfaSchool",
        "gestor" => "FelipeGat/Gestor.Alfa",
        _ => return None,
    })
}

#[derive(Debug, Serialize)]
pub struct Presenca {
    pub id: Id,
    pub ligado: bool,
    pub visto_em: Option<Instante>,
}

#[derive(Debug, Serialize)]
pub struct Mensagem {
    #[serde(flatten)]
    pub comentario: Comentario,
    pub nova: bool,
    /// `enviada`, `entregue` ou `lida`; só nas minhas.
    pub tique: Option<&'static str>,
}

#[derive(Debug, Serialize)]
pub struct Conversa {
    pub tarefa: Id,
    pub titulo: String,
    pub etapa: Etapa,
    pub espera_voce: bool,
    pub espera_de: Option<Id>,
    pub rodadas: u32,
    pub somente_leitura: bool,
    pub pode_perguntar: bool,
    /// Para quem a pergunta iria sem escolher ninguém.
    pub outro_lado: Option<Id>,
    pub participantes: Vec<Id>,
    pub presenca: Vec<Presenca>,
    pub mensagens: Vec<Mensagem>,
}

async fn participantes(c: &mut MySqlConnection, tarefa: Id) -> sqlx::Result<Vec<Id>> {
    let mut ids: Vec<Id> = vec![];
    let l = sqlx::query(
        "SELECT t.criado_por_id, t.responsavel_id,
                (SELECT e.apontado_id FROM tarefa_eventos e WHERE e.tarefa_id = t.id AND e.saiu_em IS NULL
                  ORDER BY e.entrou_em DESC, e.id DESC LIMIT 1),
                t.pergunta_para_id, t.interlocutor_id
           FROM tarefas t WHERE t.id = ?",
    )
    .bind(tarefa)
    .fetch_one(&mut *c)
    .await?;
    for i in 0..5 {
        ids.extend(l.try_get::<Option<Id>, _>(i)?);
    }
    ids.extend(
        sqlx::query_scalar::<_, Id>("SELECT user_id FROM chat_participantes WHERE tarefa_id = ? ORDER BY id")
            .bind(tarefa)
            .fetch_all(c)
            .await?,
    );
    let mut vistos = std::collections::HashSet::new();
    ids.retain(|i| vistos.insert(*i));
    Ok(ids)
}

/// Marca presença, no máximo a cada meio minuto. Não vai para a auditoria.
async fn estou_aqui(c: &mut MySqlConnection, eu: Id) -> sqlx::Result<()> {
    let agora = registro::agora();
    sqlx::query("UPDATE users SET visto_em = ?, updated_at = ? WHERE id = ? AND (visto_em IS NULL OR visto_em < ?)")
        .bind(agora)
        .bind(agora)
        .bind(eu)
        .bind(agora - chrono::TimeDelta::seconds(30))
        .execute(c)
        .await?;
    Ok(())
}

fn em_uma_linha(corpo: &str, limite: usize) -> String {
    registro::encurtar(&corpo.split_whitespace().collect::<Vec<_>>().join(" "), limite)
}

/// A mesma porta de `acesso`, para o quadro inteiro de uma vez.
async fn previas(c: &mut MySqlConnection, quem: &Quem) -> sqlx::Result<HashMap<Id, Previa>> {
    let linhas = sqlx::query(concat!(
        "SELECT t.id, u.autor_id, LEFT(u.corpo, 400) AS corpo, u.created_at
           FROM tarefas t
           JOIN tarefa_comentarios u ON u.id = (SELECT MAX(x.id) FROM tarefa_comentarios x WHERE x.tarefa_id = t.id)
          WHERE t.deleted_at IS NULL AND t.status NOT IN ('concluida','cancelada')
            AND (? OR EXISTS (SELECT 1 FROM tarefa_comentarios c WHERE c.tarefa_id = t.id AND c.autor_id = ?) OR (",
        participa!(),
        "))"
    ))
    .bind(quem.triar)
    .bind(quem.id)
    .bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id)
    .fetch_all(c)
    .await?;
    linhas
        .iter()
        .map(|l| {
            Ok((l.try_get("id")?, Previa {
                autor: l.try_get("autor_id")?,
                texto: em_uma_linha(&l.try_get::<String, _>("corpo")?, 140),
                em: quando(l, "created_at")?.unwrap_or_default(),
            }))
        })
        .collect()
}

impl Banco {
    /// As conversas da pessoa. Pedir a lista também diz aos outros que as mensagens chegaram.
    pub async fn conversas(&self, quem: &Quem) -> sqlx::Result<Lista> {
        let mut c = self.pool().acquire().await?;
        estou_aqui(&mut c, quem.id).await?;
        let linhas = sqlx::query(concat!(
            "SELECT t.id, t.titulo, t.status, t.updated_at, t.pergunta_em IS NOT NULL AND t.pergunta_para_id = ? AS para_mim,
                    u.id AS ultimo, u.autor_id, LEFT(u.corpo, 400) AS corpo, u.created_at,
                    l.entregue_ate_id AS entregue,
                    (SELECT COUNT(*) FROM tarefa_comentarios c WHERE c.tarefa_id = t.id AND c.autor_id <> ?
                        AND c.id > COALESCE(l.lido_ate_id, 0) AND c.created_at >= ?) AS novas
               FROM tarefas t
               JOIN tarefa_comentarios u ON u.id = (SELECT MAX(x.id) FROM tarefa_comentarios x WHERE x.tarefa_id = t.id)
               LEFT JOIN chat_leituras l ON l.tarefa_id = t.id AND l.user_id = ?
              WHERE t.deleted_at IS NULL AND ",
            participa!(),
            " ORDER BY u.id DESC"
        ))
        .bind(quem.id).bind(quem.id).bind(CORTE).bind(quem.id)
        .bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id).bind(quem.id)
        .fetch_all(&mut *c)
        .await?;

        let agora = Utc::now().timestamp();
        let mut conversas = vec![];
        for (i, l) in linhas.iter().enumerate() {
            let (tarefa, ultimo): (Id, Id) = (l.try_get("id")?, l.try_get("ultimo")?);
            if ultimo > l.try_get::<Option<Id>, _>("entregue")?.unwrap_or(0) {
                marcar_lido(&mut c, quem.id, tarefa, ultimo, false).await?;
            }
            let novas = l.try_get::<i64, _>("novas")? as u32;
            let Some(etapa) = Etapa::da_chave(&l.try_get::<String, _>("status")?) else { continue };
            if i >= 30 && novas == 0 {
                continue;
            }
            let corpo: String = l.try_get("corpo")?;
            conversas.push(NaLista {
                tarefa,
                titulo: l.try_get("titulo")?,
                etapa,
                velha: etapa.encerrada() && quando(l, "updated_at")?.unwrap_or(agora) < agora - 7 * 86_400,
                novas,
                pergunta_para_voce: l.try_get::<i64, _>("para_mim")? != 0,
                autor: l.try_get("autor_id")?,
                previa: em_uma_linha(&corpo, 140),
                em: quando(l, "created_at")?.unwrap_or_default(),
            });
        }
        let som: bool = sqlx::query_scalar("SELECT aviso_sonoro FROM users WHERE id = ?")
            .bind(quem.id)
            .fetch_one(&mut *c)
            .await?;
        let previas = previas(&mut c, quem).await?;
        let t3 = if quem.ve_conversas_do_t3() {
            let links = sqlx::query_as("SELECT id, conversa_t3 FROM tarefas WHERE conversa_t3 IS NOT NULL AND deleted_at IS NULL AND status NOT IN ('concluida','cancelada')")
                .fetch_all(&mut *c)
                .await?
                .into_iter()
                .collect();
            let repositorios = sqlx::query_as::<_, (Id, String)>("SELECT id, slug FROM sistemas")
                .fetch_all(&mut *c)
                .await?
                .into_iter()
                .filter_map(|(id, slug)| Some((id, repositorio(&slug)?)))
                .collect();
            Some(T3 { links, repositorios, ensaio: std::env::var("APP_ENV").as_deref() != Ok("production") })
        } else {
            None
        };
        Ok(Lista { conversas, previas, t3, som })
    }

    pub async fn marcar_tudo_lido(&self, eu: Id) -> sqlx::Result<()> {
        sqlx::query(
            "UPDATE chat_leituras SET lido_ate_id = entregue_ate_id, updated_at = ?
              WHERE user_id = ? AND lido_ate_id < entregue_ate_id",
        )
        .bind(registro::agora())
        .bind(eu)
        .execute(self.pool())
        .await?;
        Ok(())
    }

    /// Abrir a conversa marca tudo como lido.
    pub async fn conversa(&self, id: Id, quem: &Quem) -> Feito<Conversa> {
        let mut c = self.pool().acquire().await?;
        let t = sqlx::query(
            "SELECT titulo, status, pergunta_em IS NOT NULL AS pergunta, pergunta_para_id, rodadas, responsavel_id,
                    interlocutor_id
               FROM tarefas WHERE id = ? AND deleted_at IS NULL",
        )
        .bind(id)
        .fetch_optional(&mut *c)
        .await?
        .ok_or(Erro::NaoAchou("Esta tarefa não existe mais."))?;
        let acesso = acesso(&mut c, id, quem).await?;
        if !acesso.ler {
            return Err(Erro::Proibido("Esta conversa não é sua.".into()));
        }
        estou_aqui(&mut c, quem.id).await?;

        let gente = participantes(&mut c, id).await?;
        let outros: Vec<Id> = gente.iter().copied().filter(|&p| p != quem.id).collect();
        let mut leituras: HashMap<Id, (Id, Id)> = HashMap::new();
        for l in sqlx::query("SELECT user_id, entregue_ate_id, lido_ate_id FROM chat_leituras WHERE tarefa_id = ?")
            .bind(id)
            .fetch_all(&mut *c)
            .await?
        {
            leituras.insert(l.try_get(0)?, (l.try_get(1)?, l.try_get(2)?));
        }
        let li_ate = leituras.get(&quem.id).map_or(0, |l| l.1);
        let corte = chrono::NaiveDateTime::parse_from_str(CORTE, "%Y-%m-%d %H:%M:%S")
            .map_or(0, crate::banco::instante);
        let mensagens: Vec<Mensagem> = comentarios(&mut c, id)
            .await?
            .into_iter()
            .map(|m| {
                let minha = m.autor == Some(quem.id);
                let todos = |f: fn(&(Id, Id)) -> Id| {
                    !outros.is_empty() && outros.iter().all(|o| leituras.get(o).map_or(0, f) >= m.id)
                };
                let tique = match (minha, todos(|l| l.1), todos(|l| l.0)) {
                    (false, ..) => None,
                    (_, true, _) => Some("lida"),
                    (_, _, true) => Some("entregue"),
                    _ => Some("enviada"),
                };
                Mensagem { nova: !minha && m.id > li_ate && m.em >= corte, tique, comentario: m }
            })
            .collect();
        if let Some(ultima) = mensagens.iter().map(|m| m.comentario.id).max()
            && ultima > li_ate
        {
            marcar_lido(&mut c, quem.id, id, ultima, true).await?;
        }

        let agora = Utc::now().timestamp();
        let mut presenca = vec![];
        for &p in &outros {
            let l = sqlx::query("SELECT visto_em FROM users WHERE id = ? AND deleted_at IS NULL")
                .bind(p)
                .fetch_optional(&mut *c)
                .await?;
            if let Some(l) = l {
                let visto_em = quando(&l, "visto_em")?;
                presenca.push(Presenca { id: p, ligado: visto_em.is_some_and(|v| v > agora - SEGUNDOS_LIGADO), visto_em });
            }
        }

        let etapa: String = t.try_get("status")?;
        let Some(etapa) = Etapa::da_chave(&etapa) else { return regra("Esta tela não conhece a etapa da tarefa.") };
        let pergunta = t.try_get::<i64, _>("pergunta")? != 0;
        let para: Option<Id> = t.try_get::<Option<Id>, _>("pergunta_para_id")?.filter(|_| pergunta);
        let outro = |coluna: &str| -> sqlx::Result<Option<Id>> {
            Ok(t.try_get::<Option<Id>, _>(coluna)?.filter(|&p| p != quem.id))
        };
        Ok(Conversa {
            tarefa: id,
            titulo: t.try_get("titulo")?,
            etapa,
            espera_voce: para == Some(quem.id),
            espera_de: para,
            rodadas: t.try_get("rodadas")?,
            somente_leitura: etapa.encerrada() || !acesso.escrever,
            pode_perguntar: quem.editar,
            outro_lado: outro("responsavel_id")?.or(outro("interlocutor_id")?),
            participantes: gente,
            presenca,
            mensagens,
        })
    }
}

const SAIU: &str = "Você saiu desta tarefa: só pode ler a conversa.";

impl Acao {
    async fn pode_escrever(&mut self, tarefa: Id) -> Feito<()> {
        let quem = self.quem.clone();
        if acesso(self.conexao(), tarefa, &quem).await?.escrever { Ok(()) } else { Err(Erro::Proibido(SAIU.into())) }
    }

    /// Uma mensagem pela conversa: responde a pergunta aberta para você, pergunta a alguém
    /// (`para`) ou só comenta.
    pub async fn enviar_mensagem(&mut self, id: Id, corpo: Option<String>, para: Option<Id>) -> Feito<()> {
        let t = self.ficha(id).await?;
        self.pode_escrever(id).await?;
        let Some(corpo) = ate(corpo, 4000, "Mensagem")? else { return regra("Escreva alguma coisa.") };
        if t.etapa.encerrada() {
            return regra("Esta tarefa está encerrada. Reabra a tarefa para escrever.");
        }
        let passa_a_vez = t.espera_resposta_de(self.quem.id) || para.is_some();
        if (passa_a_vez && !self.quem.editar) || (!passa_a_vez && !self.quem.incluir) {
            return Err(Erro::Proibido("Você não tem permissão para executar esta ação.".into()));
        }
        if passa_a_vez {
            self.conversar(id, Some(corpo), para).await?;
        } else {
            self.publicar_comentario(&t, corpo).await?;
        }
        let quem = self.quem.clone();
        if !acesso(self.conexao(), id, &quem).await?.participa {
            self.por_na_conversa(id, quem.id).await?;
        }
        Ok(())
    }

    pub async fn chamar_para_a_conversa(&mut self, id: Id, pessoa: Id) -> Feito<()> {
        let t = self.ficha(id).await?;
        self.pode_escrever(id).await?;
        let ja = participantes(self.conexao(), id).await?;
        self.chamar(&t, pessoa, &ja).await
    }

    /// Corrigir e apagar mensagem só valem com a conversa aberta.
    pub async fn conversa_aberta(&mut self, tarefa: Id) -> Feito<()> {
        let t = self.ficha(tarefa).await?;
        self.pode_escrever(tarefa).await?;
        if t.etapa.encerrada() {
            return regra("Esta tarefa está encerrada. Reabra a tarefa para mexer na conversa.");
        }
        Ok(())
    }
}
