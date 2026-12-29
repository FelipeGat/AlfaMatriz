//! A leitura do quadro: os cards, a busca, o arquivo e o histórico.

use std::collections::HashMap;
use std::path::{Path, PathBuf};

use chrono::{NaiveDate, NaiveDateTime, TimeZone, Utc};
use chrono_tz::America::Sao_Paulo;
use sqlx::mysql::{MySqlConnectOptions, MySqlPoolOptions, MySqlRow};
use serde::{Deserialize, Serialize};
use sqlx::{AssertSqlSafe, MySql, MySqlConnection, MySqlPool, QueryBuilder, Row};

use crate::dominio::*;
use crate::produtos::versao_do_icone;

/// Quais tarefas ler.
#[derive(Debug, Clone)]
pub enum Recorte {
    /// Em curso e fora do arquivo.
    Quadro,
    /// Em curso, guardadas no arquivo.
    Arquivadas,
    /// Estas, em qualquer situação.
    Estas(Vec<Id>),
}

impl Recorte {
    /// A condição sobre `tarefas t`. Os números vêm de `Id`, nunca de texto digitado.
    fn sql(&self) -> String {
        let em_curso = "t.status NOT IN ('concluida','cancelada')";
        match self {
            Recorte::Quadro => format!("t.deleted_at IS NULL AND t.arquivada_em IS NULL AND {em_curso}"),
            Recorte::Arquivadas => format!("t.deleted_at IS NULL AND t.arquivada_em IS NOT NULL AND {em_curso}"),
            Recorte::Estas(ids) => {
                let lista: Vec<String> = ids.iter().map(Id::to_string).collect();
                format!("t.deleted_at IS NULL AND t.id IN ({})", if lista.is_empty() { "0".into() } else { lista.join(",") })
            }
        }
    }
}

#[derive(Clone)]
pub struct Banco {
    pool: MySqlPool,
    /// Onde o Laravel guarda os ícones enviados.
    pasta: PathBuf,
}

/// O Laravel grava a hora de São Paulo, sem fuso. É aqui que ela vira um instante.
pub fn instante(hora: NaiveDateTime) -> Instante {
    Sao_Paulo
        .from_local_datetime(&hora)
        .earliest()
        .map_or_else(|| hora.and_utc().timestamp(), |h| h.timestamp())
}

pub fn quando(linha: &MySqlRow, coluna: &str) -> sqlx::Result<Option<Instante>> {
    // Sem a checagem de tipo: a biblioteca só aceita TIMESTAMP como hora UTC, e aqui ela é de São Paulo.
    Ok(linha.try_get_unchecked::<Option<NaiveDateTime>, _>(coluna)?.map(instante))
}

/// Texto só com espaço é texto vazio, como o `filled()` das telas.
pub fn texto(linha: &MySqlRow, coluna: &str) -> sqlx::Result<Option<String>> {
    Ok(linha.try_get::<Option<String>, _>(coluna)?.filter(|t| !t.trim().is_empty()))
}

fn progresso(linha: &MySqlRow) -> sqlx::Result<Progresso> {
    Ok(Progresso {
        feitos: linha.try_get::<i64, _>("feitos")? as u32,
        total: linha.try_get::<i64, _>("total")? as u32,
    })
}

/// 1 se a tarefa `t` foi aberta pela conta do vigia de logs (`User::EMAIL_DO_VIGIA`, no PHP).
const DO_VIGIA: &str = "CAST(EXISTS (SELECT 1 FROM users v WHERE v.id = t.criado_por_id
    AND v.email = 'vigia-de-logs@alfamatriz.interno') AS SIGNED)";

/// Quando a tarefa `t` foi encerrada pela última vez. A que não tem linha do tempo vale pela última mexida.
pub(crate) const FIM: &str = "COALESCE((SELECT MAX(e.entrou_em) FROM tarefa_eventos e
    WHERE e.tarefa_id = t.id AND e.para_status IN ('concluida','cancelada')), t.updated_at)";

impl Banco {
    pub async fn ligar(opcoes: MySqlConnectOptions) -> sqlx::Result<Self> {
        // Sem fuso na conexão, como o PHP: o sqlx pediria UTC, e as colunas `timestamp`
        // voltariam convertidas, com horas diferentes das que a tela atual mostra.
        let opcoes = opcoes.timezone(None);
        let pool = MySqlPoolOptions::new().max_connections(12).connect_with(opcoes).await?;
        Ok(Banco { pool, pasta: PathBuf::new() })
    }

    pub fn com_pasta(mut self, pasta: &Path) -> Self {
        self.pasta = pasta.to_owned();
        self
    }

    pub fn pool(&self) -> &MySqlPool {
        &self.pool
    }

    /// Quando o ícone enviado deste sistema mudou, se há um.
    pub(crate) fn icone(&self, slug: &str) -> Option<i64> {
        versao_do_icone(&self.pasta, slug)
    }

    /// Uma marca que muda quando algo do quadro muda. Barata: só contagens e máximos.
    pub async fn assinatura(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('|',
               (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), ''), ':', COUNT(deleted_at)) FROM tarefas),
               (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(MAX(id), 0)) FROM tarefa_eventos),
               (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(MAX(id), 0)) FROM tarefa_comentarios),
               (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(MAX(id), 0)) FROM tarefa_itens),
               (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(MAX(id), 0)) FROM tarefa_anexos),
               (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(MAX(id), 0)) FROM tarefa_relatorios_teste),
               (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(MAX(id), 0)) FROM tarefa_referencias_git))",
        )
        .fetch_one(&self.pool)
        .await
    }

    /// Os cards de um recorte. A ordem fica para `Quadro::montar`.
    pub async fn cartoes(c: &mut MySqlConnection, recorte: &Recorte) -> sqlx::Result<Vec<Tarefa>> {
        let recorte = recorte.sql();
        let linhas = sqlx::query(AssertSqlSafe(format!("SELECT t.id, t.titulo, t.resumo, t.tipo, t.prioridade, t.status, t.ordem, t.sistema_id,
                    t.responsavel_id, t.criado_por_id, {DO_VIGIA} AS do_vigia, t.created_at, t.updated_at, t.prazo, t.combinado_para,
                    t.pedido_por, t.bloqueado_em, t.bloqueio_motivo, t.retorno_de, t.retorno_motivo,
                    t.pergunta_em, t.pergunta_para_id, t.rodadas, t.versao_producao,
                    t.tarefa_pai_id, pai.titulo AS pai_titulo, t.interlocutor_id, t.pergunta_de_id,
                    t.arquivada_em, t.arquivada_por_id, t.arquivamento_motivo, t.arquivamento_nota,
                    CAST(CRC32(CONCAT_WS(CHAR(31), t.updated_at, t.detalhes, t.pedido_por, t.defeito_quem, t.defeito_quando,
                         t.retorno_anexo_ids, t.duplicada_de_id)) AS UNSIGNED) AS marca
               FROM tarefas t LEFT JOIN tarefas pai ON pai.id = t.tarefa_pai_id AND pai.deleted_at IS NULL
              WHERE {recorte}")))
        .fetch_all(&mut *c)
        .await?;

        let mut tarefas: HashMap<Id, Tarefa> = HashMap::with_capacity(linhas.len());
        for l in &linhas {
            let id: Id = l.try_get("id")?;
            let status: String = l.try_get("status")?;
            let tipo: String = l.try_get("tipo")?;
            let prioridade: String = l.try_get("prioridade")?;
            let (Some(etapa), Some(tipo), Some(prioridade)) =
                (Etapa::da_chave(&status), Tipo::da_chave(&tipo), Prioridade::da_chave(&prioridade))
            else {
                eprintln!("quadro: #{id} ficou de fora: {status}/{tipo}/{prioridade} não é conhecido aqui");
                continue;
            };

            let criada_em = quando(l, "created_at")?.unwrap_or_default();
            let mut t = Tarefa::nova(id, l.try_get::<String, _>("titulo")?, etapa, criada_em);
            t.resumo = texto(l, "resumo")?;
            t.tipo = tipo;
            t.prioridade = prioridade;
            t.ordem = l.try_get::<Option<u32>, _>("ordem")?.map(i64::from);
            t.sistema = l.try_get("sistema_id")?;
            t.responsavel = l.try_get("responsavel_id")?;
            t.criada_por = l.try_get("criado_por_id")?;
            t.do_vigia = l.try_get::<i64, _>("do_vigia")? == 1;
            t.prazo = l.try_get::<Option<NaiveDate>, _>("prazo")?;
            t.combinado_para = l.try_get::<Option<NaiveDate>, _>("combinado_para")?;
            t.tem_cliente = texto(l, "pedido_por")?.is_some();
            t.versao = texto(l, "versao_producao")?;
            t.ultima_atividade = quando(l, "updated_at")?.unwrap_or(criada_em);
            t.interlocutor = l.try_get("interlocutor_id")?;
            t.mexida_em = t.ultima_atividade;
            t.marca = l.try_get("marca")?;
            if let Some(em) = quando(l, "arquivada_em")? {
                let motivo = texto(l, "arquivamento_motivo")?;
                let rotulo = MOTIVOS_DO_ARQUIVO
                    .iter()
                    .find(|(c, _)| Some(*c) == motivo.as_deref())
                    .map_or("Arquivada", |(_, r)| r);
                t.arquivada = Some(Arquivo {
                    em,
                    por: l.try_get("arquivada_por_id")?,
                    motivo,
                    rotulo: rotulo.into(),
                    nota: texto(l, "arquivamento_nota")?,
                });
            }
            if let Some(em) = quando(l, "bloqueado_em")? {
                t.bloqueio = Some(Bloqueio { em, motivo: texto(l, "bloqueio_motivo")?.unwrap_or_default() });
            }
            if let Some(origem) = l.try_get::<Option<String>, _>("retorno_de")? {
                t.retorno = Some(Retorno {
                    rotulo: rotulo_do_retorno(&origem, tipo),
                    motivo: texto(l, "retorno_motivo")?,
                });
            }
            if let Some(em) = quando(l, "pergunta_em")? {
                t.pergunta = Some(Pergunta {
                    em,
                    para: l.try_get("pergunta_para_id")?,
                    rodada: l.try_get::<u32, _>("rodadas")?.max(1),
                    texto: None,
                    de: l.try_get("pergunta_de_id")?,
                });
            }
            if let Some(pai) = l.try_get::<Option<Id>, _>("tarefa_pai_id")? {
                t.mae = Some(Mae { id: pai, titulo: texto(l, "pai_titulo")?.unwrap_or_default() });
            }
            tarefas.insert(id, t);
        }

        // Da passagem aberta saem há quanto tempo está ali, quem examina e o veredito.
        let mut passagem_de: HashMap<Id, Id> = HashMap::new();
        for l in sqlx::query(AssertSqlSafe(format!("SELECT e.id, e.tarefa_id, e.entrou_em, e.saiu_em, e.apontado_id
               FROM tarefa_eventos e JOIN tarefas t ON t.id = e.tarefa_id
              WHERE {recorte} ORDER BY e.entrou_em, e.id")))
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("tarefa_id")?) else { continue };
            let entrou = quando(&l, "entrou_em")?.unwrap_or(t.criada_em);
            t.ultima_atividade = t.ultima_atividade.max(entrou);
            t.juntar_marca(5, l.try_get("id")?);
            if quando(&l, "saiu_em")?.is_none() {
                t.entrou_em = entrou;
                t.apontado = if t.etapa.e_portao() { l.try_get("apontado_id")? } else { None };
                passagem_de.insert(t.id, l.try_get("id")?);
            }
        }

        for l in sqlx::query(AssertSqlSafe(format!("SELECT r.id, r.tarefa_id, r.tarefa_evento_id, r.aprovado, r.user_id
               FROM tarefa_relatorios_teste r JOIN tarefas t ON t.id = r.tarefa_id
              WHERE {recorte} ORDER BY r.id")))
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("tarefa_id")?) else { continue };
            t.juntar_marca(4, l.try_get("id")?);
            let desta_passagem =
                l.try_get::<Option<Id>, _>("tarefa_evento_id")? == passagem_de.get(&t.id).copied();
            if desta_passagem && t.etapa.tem_veredito() && t.tipo.passa_pelos_portoes() {
                t.veredito = Some(Veredito { aprovado: l.try_get("aprovado")?, por: l.try_get("user_id")? });
            }
        }

        for l in sqlx::query(AssertSqlSafe(format!("SELECT c.tarefa_id, COUNT(*) AS quantos, MAX(c.created_at) AS ultimo,
                    BIT_XOR(CRC32(CONCAT_WS(CHAR(31), c.id, c.corpo, c.editado_em))) AS marca
               FROM tarefa_comentarios c JOIN tarefas t ON t.id = c.tarefa_id
              WHERE {recorte} GROUP BY c.tarefa_id")))
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("tarefa_id")?) else { continue };
            t.comentarios = l.try_get::<i64, _>("quantos")? as u32;
            t.juntar_marca(1, l.try_get("marca")?);
            t.ultima_atividade = t.ultima_atividade.max(quando(&l, "ultimo")?.unwrap_or_default());
        }

        for l in sqlx::query(AssertSqlSafe(format!("SELECT c.tarefa_id, c.corpo
               FROM tarefa_comentarios c JOIN tarefas t ON t.id = c.tarefa_id
              WHERE t.pergunta_em IS NOT NULL AND c.pergunta = 1 AND {recorte} ORDER BY c.created_at, c.id")))
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("tarefa_id")?) else { continue };
            if let Some(p) = &mut t.pergunta {
                p.texto = texto(&l, "corpo")?;
            }
        }

        for l in sqlx::query(AssertSqlSafe(format!("SELECT i.tarefa_id, COUNT(*) AS total, COUNT(CASE WHEN i.feito THEN 1 END) AS feitos,
                    BIT_XOR(CRC32(CONCAT_WS(CHAR(31), i.id, i.texto, i.feito, i.ordem))) AS marca
               FROM tarefa_itens i JOIN tarefas t ON t.id = i.tarefa_id
              WHERE {recorte} GROUP BY i.tarefa_id")))
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("tarefa_id")?) else { continue };
            t.itens = Some(progresso(&l)?);
            t.juntar_marca(2, l.try_get("marca")?);
        }

        for l in sqlx::query(AssertSqlSafe(format!("SELECT a.tarefa_id, COUNT(*) AS quantos, BIT_XOR(CRC32(a.id)) AS marca
               FROM tarefa_anexos a JOIN tarefas t ON t.id = a.tarefa_id
              WHERE {recorte} GROUP BY a.tarefa_id")))
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("tarefa_id")?) else { continue };
            t.anexos = l.try_get::<i64, _>("quantos")? as u32;
            t.juntar_marca(3, l.try_get("marca")?);
        }

        for l in sqlx::query(AssertSqlSafe(format!(
            "SELECT g.tarefa_id, BIT_XOR(CRC32(CONCAT_WS(CHAR(31), g.id, g.titulo, g.estado))) AS marca
               FROM tarefa_referencias_git g JOIN tarefas t ON t.id = g.tarefa_id
              WHERE {recorte} GROUP BY g.tarefa_id"
        )))
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("tarefa_id")?) else { continue };
            t.juntar_marca(6, l.try_get("marca")?);
        }

        for l in sqlx::query(
            "SELECT f.tarefa_pai_id AS pai, COUNT(*) AS total,
                    COUNT(CASE WHEN f.status IN ('concluida','cancelada') THEN 1 END) AS feitos,
                    BIT_XOR(CRC32(CONCAT_WS(CHAR(31), f.id, f.titulo, f.status, f.responsavel_id))) AS marca
               FROM tarefas f WHERE f.tarefa_pai_id IS NOT NULL AND f.deleted_at IS NULL
              GROUP BY f.tarefa_pai_id",
        )
        .fetch_all(&mut *c)
        .await?
        {
            let Some(t) = tarefas.get_mut(&l.try_get::<Id, _>("pai")?) else { continue };
            t.subtarefas = Some(progresso(&l)?);
            t.juntar_marca(7, l.try_get("marca")?);
        }

        Ok(tarefas.into_values().collect())
    }

    pub async fn quadro(&self) -> sqlx::Result<Quadro> {
        // Uma transação só: as leituras enxergam o mesmo instante do banco.
        let mut tx = self.pool.begin().await?;
        let tarefas = Self::cartoes(&mut tx, &Recorte::Quadro).await?;

        // As contas ativas, que podem ser chamadas para a conversa, e quem aparece em alguma
        // tarefa mesmo que já tenha saído: a tarefa antiga continua tendo nome.
        let pessoas = sqlx::query(
            "SELECT u.id, u.name, u.ativo = 1 AND u.deleted_at IS NULL AS ativa,
                    u.revenda_id IS NULL AND u.deleted_at IS NULL AND (u.ativo = 1 OR EXISTS (
                      SELECT 1 FROM tarefas t WHERE t.deleted_at IS NULL AND u.id IN (t.responsavel_id, t.interlocutor_id)
                    )) AS escolhivel
               FROM users u
              WHERE (u.deleted_at IS NULL AND u.ativo = 1) OR u.id IN (
                    SELECT responsavel_id FROM tarefas WHERE responsavel_id IS NOT NULL
                    UNION SELECT criado_por_id FROM tarefas WHERE criado_por_id IS NOT NULL
                    UNION SELECT interlocutor_id FROM tarefas WHERE interlocutor_id IS NOT NULL
                    UNION SELECT pergunta_de_id FROM tarefas WHERE pergunta_de_id IS NOT NULL
                    UNION SELECT pergunta_para_id FROM tarefas WHERE pergunta_para_id IS NOT NULL
                    UNION SELECT arquivada_por_id FROM tarefas WHERE arquivada_por_id IS NOT NULL
                    UNION SELECT user_id FROM tarefa_eventos WHERE user_id IS NOT NULL
                    UNION SELECT apontado_id FROM tarefa_eventos WHERE apontado_id IS NOT NULL
                    UNION SELECT autor_id FROM tarefa_comentarios WHERE autor_id IS NOT NULL
                    UNION SELECT user_id FROM tarefa_relatorios_teste WHERE user_id IS NOT NULL
                    UNION SELECT autor_id FROM tarefa_anexos WHERE autor_id IS NOT NULL
                    UNION SELECT user_id FROM chat_participantes)
              ORDER BY u.name",
        )
            .fetch_all(&mut *tx)
            .await?
            .iter()
            .map(|l| {
                Ok(Pessoa {
                    id: l.try_get("id")?,
                    nome: l.try_get("name")?,
                    ativa: l.try_get::<i64, _>("ativa")? != 0,
                    escolhivel: l.try_get::<i64, _>("escolhivel")? != 0,
                })
            })
            .collect::<sqlx::Result<_>>()?;

        let sistemas = sqlx::query("SELECT id, nome, slug, ativo, natureza FROM sistemas ORDER BY natureza <> 'produto', nome")
            .fetch_all(&mut *tx)
            .await?
            .iter()
            .map(|l| {
                let slug: String = l.try_get("slug")?;
                Ok(Sistema {
                    id: l.try_get("id")?,
                    nome: l.try_get("nome")?,
                    marca: self.icone(&slug),
                    slug,
                    ativo: l.try_get("ativo")?,
                    natureza: l.try_get("natureza")?,
                })
            })
            .collect::<sqlx::Result<_>>()?;

        let agora = Utc::now();
        let meia_noite = agora.with_timezone(&Sao_Paulo).date_naive().and_hms_opt(0, 0, 0);
        let hoje: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM tarefas t
              WHERE t.status = 'concluida' AND t.deleted_at IS NULL AND EXISTS (
                SELECT 1 FROM tarefa_eventos e
                 WHERE e.tarefa_id = t.id AND e.para_status = 'concluida' AND e.entrou_em >= ?)",
        )
        .bind(meia_noite)
        .fetch_one(&mut *tx)
        .await?;

        tx.commit().await?;

        Ok(Quadro::montar(tarefas, pessoas, sistemas, hoje as u32, agora.timestamp()))
    }

    /// As guardadas no arquivo, no mesmo formato do quadro.
    pub async fn arquivadas(&self) -> sqlx::Result<Vec<Tarefa>> {
        let mut c = self.pool.acquire().await?;
        let mut lista = Self::cartoes(&mut c, &Recorte::Arquivadas).await?;
        lista.sort_by_key(|t| std::cmp::Reverse((t.arquivada.as_ref().map(|a| a.em), t.id)));
        Ok(lista)
    }

    /// A busca funda, nos textos que não viajam com o quadro. Título, resumo, número,
    /// sistema e responsável a tela procura sozinha, na hora.
    pub async fn buscar(&self, termo: &str, recorte: &Recorte) -> sqlx::Result<Vec<Achado>> {
        let como = format!("%{termo}%");
        let mut q = QueryBuilder::new("SELECT t.id, CASE");
        for (onde, tabela, colunas) in TEXTOS {
            q.push(" WHEN ");
            contem(&mut q, tabela, colunas, &como);
            q.push(" THEN '").push(onde).push("'");
        }
        q.push(" END AS onde FROM tarefas t WHERE ").push(recorte.sql()).push(" AND (");
        por_nos_textos(&mut q, termo);
        q.push(")");
        let linhas = q.build().fetch_all(&self.pool).await?;
        linhas.iter().map(|l| Ok(Achado { id: l.try_get("id")?, onde: l.try_get("onde")? })).collect()
    }

    /// As encerradas, vinte por página, da mexida mais recente para a mais antiga.
    pub async fn historico(&self, f: &FiltroDoHistorico) -> sqlx::Result<Historico> {
        let mut c = self.pool.acquire().await?;
        let geral: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM tarefas WHERE deleted_at IS NULL AND status IN ('concluida','cancelada')",
        )
        .fetch_one(&mut *c)
        .await?;

        let monta = |inicio: &str| {
            let mut q = QueryBuilder::<MySql>::new(inicio);
            q.push(" FROM tarefas t WHERE t.deleted_at IS NULL AND ");
            match f.desfecho.as_str() {
                d @ ("concluida" | "cancelada") => q.push("t.status = ").push_bind(d.to_owned()),
                _ => q.push("t.status IN ('concluida','cancelada')"),
            };
            for (coluna, valor) in [("t.sistema_id", &f.sistema), ("t.responsavel_id", &f.responsavel)] {
                if valor == "sem" {
                    q.push(" AND ").push(coluna).push(" IS NULL");
                } else if let Ok(id) = valor.parse::<Id>() {
                    q.push(" AND ").push(coluna).push(" = ").push_bind(id);
                }
            }
            if Tipo::da_chave(&f.tipo).is_some() {
                q.push(" AND t.tipo = ").push_bind(f.tipo.clone());
            }
            match f.origem.as_str() {
                "vigia" => q.push(" AND ").push(DO_VIGIA).push(" = 1"),
                "pessoas" => q.push(" AND ").push(DO_VIGIA).push(" = 0"),
                _ => &mut q,
            };
            let coluna = match f.data.as_str() {
                "criada" => Some("t.created_at"),
                "encerrada" => Some(FIM),
                _ => None,
            };
            if let Some(coluna) = coluna {
                // Os dois dias entram inteiros: até a meia-noite do dia seguinte ao último.
                if let Ok(de) = f.data_de.parse::<NaiveDate>() {
                    q.push(" AND ").push(coluna).push(" >= ").push_bind(de);
                }
                if let Some(depois) = f.data_ate.parse::<NaiveDate>().ok().and_then(|d| d.succ_opt()) {
                    q.push(" AND ").push(coluna).push(" < ").push_bind(depois);
                }
            }
            let prioridades: Vec<Prioridade> = f.prioridade.split(',').filter_map(Prioridade::da_chave).collect();
            if !prioridades.is_empty() {
                q.push(" AND t.prioridade IN (");
                for (i, p) in prioridades.iter().enumerate() {
                    q.push(if i == 0 { "" } else { "," }).push_bind(p.chave());
                }
                q.push(")");
            }
            let busca: String = f.busca.trim().chars().take(200).collect();
            if !busca.is_empty() {
                let como = format!("%{busca}%");
                q.push(" AND (t.titulo LIKE ").push_bind(como.clone());
                q.push(" OR t.resumo LIKE ").push_bind(como.clone());
                q.push(" OR EXISTS (SELECT 1 FROM sistemas s WHERE s.id = t.sistema_id AND s.nome LIKE ").push_bind(como.clone());
                q.push(") OR EXISTS (SELECT 1 FROM users u WHERE u.id = t.responsavel_id AND u.name LIKE ").push_bind(como);
                q.push(") OR ");
                if let Ok(numero) = busca.trim_start_matches('#').parse::<Id>() {
                    q.push("t.id = ").push_bind(numero).push(" OR ");
                }
                por_nos_textos(&mut q, &busca);
                q.push(")");
            }
            q
        };

        let total: i64 = monta("SELECT COUNT(*)").build_query_scalar().fetch_one(&mut *c).await?;
        let paginas = (total as u64).div_ceil(POR_PAGINA).max(1);
        let pagina = f.pagina.clamp(1, paginas);
        let mut q = monta("SELECT t.id");
        q.push(" ORDER BY t.updated_at DESC, t.id DESC LIMIT ").push_bind(POR_PAGINA);
        q.push(" OFFSET ").push_bind((pagina - 1) * POR_PAGINA);
        let ids: Vec<Id> = q.build_query_scalar().fetch_all(&mut *c).await?;

        // O ciclo vai da criação à última vez que a tarefa foi encerrada.
        let mut fins: HashMap<Id, Instante> = HashMap::new();
        for id in &ids {
            let l = sqlx::query(AssertSqlSafe(format!("SELECT {FIM} AS fim FROM tarefas t WHERE t.id = ?")))
                .bind(id)
                .fetch_one(&mut *c)
                .await?;
            fins.insert(*id, quando(&l, "fim")?.unwrap_or_default());
        }
        let mut tarefas: Vec<Encerrada> = Self::cartoes(&mut c, &Recorte::Estas(ids.clone()))
            .await?
            .into_iter()
            .map(|t| Encerrada {
                ciclo: (fins.get(&t.id).copied().unwrap_or(t.criada_em) - t.criada_em).max(0),
                encerrada_em: fins.get(&t.id).copied().unwrap_or(t.mexida_em),
                tarefa: t,
            })
            .collect();
        tarefas.sort_by_key(|e| ids.iter().position(|&i| i == e.tarefa.id));
        Ok(Historico { tarefas, total: total as u64, geral: geral as u64, pagina, paginas })
    }
}

/// Uma tarefa que a busca achou, e em que parte dela. Sem o trecho: nem todos leem cada conversa.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct Achado {
    pub id: Id,
    pub onde: String,
}

/// Os textos em que a busca procura além do que o card mostra: o lugar, a tabela (vazia é a própria
/// tarefa) e as colunas. A ordem é a de preferência para dizer onde achou.
const TEXTOS: [(&str, &str, &[&str]); 11] = [
    ("descricao", "", &["detalhes"]),
    ("conversa", "tarefa_comentarios", &["corpo"]),
    ("checklist", "tarefa_itens", &["texto"]),
    ("anexo", "tarefa_anexos", &["nome_original"]),
    ("entrega", "tarefa_entregas", &["o_que_foi_feito", "como_testar", "pr_commits"]),
    ("bloqueio", "", &["bloqueio_motivo"]),
    ("retorno", "", &["retorno_motivo"]),
    ("teste", "tarefa_relatorios_teste", &["notas"]),
    ("versao", "", &["versao_producao"]),
    ("arquivo", "", &["arquivamento_nota"]),
    ("historico", "tarefa_eventos", &["motivo"]),
];

fn contem(q: &mut QueryBuilder<MySql>, tabela: &str, colunas: &[&str], como: &str) {
    let dona = if tabela.is_empty() { "t." } else { "x." };
    if !tabela.is_empty() {
        q.push("EXISTS (SELECT 1 FROM ").push(tabela).push(" x WHERE x.tarefa_id = t.id AND ");
    }
    q.push("(");
    for (i, coluna) in colunas.iter().enumerate() {
        q.push(if i == 0 { "" } else { " OR " }).push(dona).push(*coluna).push(" LIKE ").push_bind(como.to_owned());
    }
    q.push(if tabela.is_empty() { ")" } else { "))" });
}

fn por_nos_textos(q: &mut QueryBuilder<MySql>, termo: &str) {
    let como = format!("%{termo}%");
    for (i, (_, tabela, colunas)) in TEXTOS.iter().enumerate() {
        q.push(if i == 0 { "" } else { " OR " });
        contem(q, tabela, colunas, &como);
    }
}

/// O ícone que alguém enviou pela tela de Sistemas, se houver.
pub fn marca_enviada(pasta: &Path, slug: &str) -> Option<PathBuf> {
    // O nome vira caminho de arquivo: só letra, número, hífen e sublinhado.
    if pasta.as_os_str().is_empty() || !slug.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_') {
        return None;
    }
    ["png", "webp", "jpg"].iter().map(|e| pasta.join("marcas").join(format!("{slug}.{e}"))).find(|p| p.is_file())
}

const POR_PAGINA: u64 = 20;

#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct FiltroDoHistorico {
    pub busca: String,
    pub sistema: String,
    pub responsavel: String,
    pub prioridade: String,
    pub tipo: String,
    /// `vigia` ou `pessoas`: quem abriu.
    pub origem: String,
    /// `criada` ou `encerrada`, do dia `data_de` ao dia `data_ate`, os dois inclusive.
    pub data: String,
    pub data_de: String,
    pub data_ate: String,
    pub desfecho: String,
    pub pagina: u64,
}

#[derive(Debug, Serialize)]
pub struct Encerrada {
    #[serde(flatten)]
    pub tarefa: Tarefa,
    /// Segundos da criação ao encerramento.
    pub ciclo: i64,
    pub encerrada_em: Instante,
}

#[derive(Debug, Serialize)]
pub struct Historico {
    pub tarefas: Vec<Encerrada>,
    pub total: u64,
    /// Sem filtro nenhum.
    pub geral: u64,
    pub pagina: u64,
    pub paginas: u64,
}
