//! O que as pessoas fazem no quadro. Cada ação roda inteira ou não roda: tranca a tarefa,
//! confere as regras com ela trancada e só então grava. Espelha `TarefaService`,
//! `FluxoTarefaService`, `ArquivoDeTarefas` e `DuplicidadeDeTarefas`.

use std::sync::Arc;

use chrono::{NaiveDate, NaiveDateTime, TimeDelta};
use serde::{Deserialize, Deserializer};
use sqlx::{MySql, MySqlConnection, QueryBuilder, Row, Transaction};

use crate::banco::Banco;
use crate::dominio::*;
use crate::registro::{self, ANEXO, COMENTARIO, Campos, ITEM, TAREFA, Valor, encurtar};
use crate::regras;
use crate::sessao::Quem;

/// Por que uma ação não aconteceu.
#[derive(Debug)]
pub enum Erro {
    /// Uma regra do quadro recusou; a frase vai para a tela.
    Regra(String),
    Proibido(String),
    NaoAchou(&'static str),
    Banco(sqlx::Error),
    Arquivo(std::io::Error),
}

impl From<sqlx::Error> for Erro {
    fn from(e: sqlx::Error) -> Self {
        Erro::Banco(e)
    }
}
impl From<std::io::Error> for Erro {
    fn from(e: std::io::Error) -> Self {
        Erro::Arquivo(e)
    }
}

pub type Feito<T> = Result<T, Erro>;

pub fn regra<T>(frase: impl Into<String>) -> Feito<T> {
    Err(Erro::Regra(frase.into()))
}

/// O que o programa precisa saber do AlfaMatriz em volta.
#[derive(Debug, Clone, Default)]
pub struct Casa {
    /// Endereço do AlfaMatriz, sem barra no fim. As notificações apontam para ele.
    pub url: String,
    /// A pasta pública do Laravel, onde moram anexos e ícones.
    pub pasta: std::path::PathBuf,
}

impl Casa {
    pub fn rota(&self) -> String {
        format!("{}/tarefas", self.url)
    }
}

/// A tarefa como as regras precisam dela.
#[derive(Debug, Clone)]
pub struct Ficha {
    pub id: Id,
    pub titulo: String,
    pub tipo: Tipo,
    pub prioridade: Prioridade,
    pub etapa: Etapa,
    pub responsavel: Option<Id>,
    pub criada_por: Id,
    pub mae: Option<Id>,
    pub duplicada_de: Option<Id>,
    pub bloqueada: bool,
    pub bloqueio_motivo: Option<String>,
    pub arquivada: bool,
    pub retorno_de: Option<String>,
    pub rodadas: u32,
    pub interlocutor: Option<Id>,
    pub pergunta: bool,
    pub pergunta_de: Option<Id>,
    pub pergunta_para: Option<Id>,
    pub versao: Option<String>,
    pub prazo: Option<NaiveDate>,
    pub combinado_para: Option<NaiveDate>,
    pub defeito_quem: Option<String>,
    pub defeito_quando: Option<NaiveDateTime>,
}

impl Ficha {
    pub fn codigo(&self) -> String {
        format!("#{}", self.id)
    }

    pub fn espera_resposta_de(&self, quem: Id) -> bool {
        self.pergunta && self.pergunta_para == Some(quem)
    }

    /// Com quem a conversa continua se ninguém for escolhido.
    pub fn outro_lado_de(&self, quem: Id) -> Option<Id> {
        self.responsavel.filter(|&r| r != quem).or(self.interlocutor.filter(|&i| i != quem))
    }

    pub fn aceita_subtarefa(&self) -> bool {
        self.mae.is_none() && !self.etapa.encerrada()
    }
}

/// Campo que pode faltar (não mexe) ou vir vazio (apaga).
pub(crate) fn presente<'de, D: Deserializer<'de>, T: Deserialize<'de>>(d: D) -> Result<Option<Option<T>>, D::Error> {
    Option::<T>::deserialize(d).map(Some)
}

/// Os campos do formulário. Na criação, faltar e vir vazio dão no mesmo.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Campo {
    pub titulo: Option<String>,
    #[serde(deserialize_with = "presente")]
    pub resumo: Option<Option<String>>,
    pub tipo: Option<String>,
    pub prioridade: Option<String>,
    #[serde(deserialize_with = "presente")]
    pub sistema: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub responsavel: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub prazo: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub pedido_por: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub combinado_para: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub conversa_t3: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub defeito_quem: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub defeito_quando: Option<Option<String>>,
}

impl Campo {
    /// Ligar a conversa do T3 não é editar a tarefa: não cobra o relato do bug nem troca o card de coluna.
    fn so_o_link(&self) -> bool {
        let Campo { titulo, resumo, tipo, prioridade, sistema, responsavel, prazo, pedido_por, combinado_para, conversa_t3, defeito_quem, defeito_quando } = self;
        conversa_t3.is_some()
            && titulo.is_none() && resumo.is_none() && tipo.is_none() && prioridade.is_none() && sistema.is_none()
            && responsavel.is_none() && prazo.is_none() && pedido_por.is_none() && combinado_para.is_none()
            && defeito_quem.is_none() && defeito_quando.is_none()
    }
}

#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Nova {
    #[serde(flatten)]
    pub campo: Campo,
    /// "sim" ou "nao": a pergunta "há prazo combinado com o cliente?".
    pub combinado: Option<String>,
    pub itens: Vec<String>,
    pub mae: Option<Id>,
    pub compromisso: Option<Id>,
    /// A fila em que a criação rápida foi aberta. Só vale para quem faz triagem.
    pub etapa: Option<String>,
}

#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Movimento {
    pub para: String,
    /// A etapa que a pessoa via. Se mudou nesse meio-tempo, recusa em vez de sobrescrever.
    pub de: String,
    pub motivo: Option<String>,
    pub interlocutor: Option<Id>,
    pub versao: Option<String>,
    pub o_que_foi_feito: Option<String>,
    pub como_testar: Option<String>,
    pub pr_commits: Option<String>,
    /// Aprovar o staging no mesmo gesto de subir para produção.
    pub aprovado: Option<bool>,
    pub notas: Option<String>,
    pub ordem: Vec<Id>,
}

/// Um arquivo já gravado na pasta, à espera de entrar no banco.
#[derive(Debug, Clone)]
pub struct ArquivoPronto {
    pub nome_original: String,
    pub nome_arquivo: String,
    pub mime: String,
    pub caminho: String,
    pub miniatura: Option<String>,
    pub tamanho: u64,
}

pub(crate) struct Aviso {
    tipo: &'static str,
    nivel: &'static str,
    icone: &'static str,
    titulo: String,
    meta: Option<String>,
    sonora: Option<bool>,
    esperando: bool,
    /// Leva a este dia da Agenda, e não ao quadro.
    dia: Option<NaiveDate>,
    /// Leva a esta tela do AlfaMatriz, e não ao quadro.
    caminho: Option<String>,
    tarefa: Option<Id>,
}

impl Aviso {
    fn novo(tipo: &'static str, nivel: &'static str, icone: &'static str, tarefa: Id, titulo: String) -> Self {
        Aviso { tipo, nivel, icone, titulo, meta: None, sonora: None, esperando: false, dia: None, caminho: None, tarefa: Some(tarefa) }
    }
    pub(crate) fn da_agenda(titulo: String, dia: NaiveDate, tarefa: Option<Id>) -> Self {
        let aviso = Aviso::novo("compromisso", "neutro", "calendar", 0, titulo);
        Aviso { dia: Some(dia), tarefa, ..aviso }
    }
    /// O lead que virou cliente: o aviso leva aos clientes.
    pub(crate) fn do_funil(titulo: String, meta: String) -> Self {
        let aviso = Aviso::novo("lead_convertido", "marca", "trending-up", 0, titulo).meta(meta);
        Aviso { caminho: Some("/clientes".into()), tarefa: None, ..aviso }
    }
    /// Um aviso sobre um cliente: leva à lista deles.
    pub(crate) fn dos_clientes(tipo: &'static str, nivel: &'static str, icone: &'static str, titulo: String, meta: String) -> Self {
        let aviso = Aviso::novo(tipo, nivel, icone, 0, titulo).meta(meta);
        Aviso { caminho: Some("/clientes".into()), tarefa: None, ..aviso }
    }
    /// O fechamento do mês: leva ao Faturamento daquele mês.
    pub(crate) fn do_faturamento(competencia: &str, cobrancas: usize, total: &str) -> Self {
        let titulo = format!("Faturamento de {competencia} gerado: {cobrancas} cobrança(s)");
        let aviso = Aviso::novo("faturamento", "marca", "banknotes", 0, titulo).meta(format!("{total} em licenciamento"));
        Aviso { caminho: Some(format!("/faturamento?competencia={competencia}")), tarefa: None, ..aviso }
    }
    /// O boleto da revenda: leva à Cobrança de revendas.
    pub(crate) fn do_boleto(revenda: Option<Id>, grave: bool, icone: &'static str, titulo: String, meta: String) -> Self {
        let aviso = Aviso::novo("cobranca_revendas", if grave { "critico" } else { "marca" }, icone, 0, titulo).meta(meta);
        let qual = revenda.map(|r| format!("?revenda={r}")).unwrap_or_default();
        Aviso { caminho: Some(format!("/financeiro/cobranca-revendas{qual}")), tarefa: None, ..aviso }
    }
    pub(crate) fn meta(mut self, meta: impl Into<String>) -> Self {
        self.meta = Some(meta.into());
        self
    }
}

/// Texto sem espaço nas pontas; vazio vira nada, como nos formulários do Laravel.
pub fn limpo(texto: Option<String>) -> Option<String> {
    texto.map(|t| t.trim().to_owned()).filter(|t| !t.is_empty())
}

/// Só o endereço do T3: ele vira o destino de um botão.
fn link_do_t3(link: &str) -> bool {
    // A conversa aberta por outra tem o id `mcp:…`, que o T3 escreve no link como `mcp%3A…`.
    let parte = |p: &str, mais: &[u8]| !p.is_empty() && p.bytes().all(|b| b.is_ascii_alphanumeric() || b"-_".contains(&b) || mais.contains(&b));
    link.len() <= 255
        && link
            .strip_prefix("https://app.t3.codes/threads/")
            .and_then(|r| r.split_once('/'))
            .is_some_and(|(ambiente, conversa)| parte(ambiente, b"") && parte(conversa, b":%"))
}

pub(crate) fn ate(texto: Option<String>, limite: usize, nome: &str) -> Feito<Option<String>> {
    match limpo(texto) {
        Some(t) if t.chars().count() > limite => regra(format!("{nome}: até {limite} caracteres.")),
        outro => Ok(outro),
    }
}

pub(crate) fn dia(texto: Option<String>, nome: &str) -> Feito<Option<NaiveDate>> {
    match limpo(texto) {
        None => Ok(None),
        Some(t) => match t.get(..10).and_then(|d| d.parse().ok()) {
            Some(d) => Ok(Some(d)),
            None => regra(format!("{nome}: data inválida.")),
        },
    }
}

fn hora(texto: Option<String>, nome: &str) -> Feito<Option<NaiveDateTime>> {
    let Some(t) = limpo(texto) else { return Ok(None) };
    let t = t.replace('T', " ");
    let lida = t
        .get(..16)
        .and_then(|h| NaiveDateTime::parse_from_str(h, "%Y-%m-%d %H:%M").ok())
        .or_else(|| t.parse::<NaiveDate>().ok().and_then(|d| d.and_hms_opt(0, 0, 0)));
    lida.map_or_else(|| regra(format!("{nome}: data inválida.")), |h| Ok(Some(h)))
}

/// Uma linha só: as notificações não têm quebra.
fn em_linha(texto: &str) -> String {
    texto.split_whitespace().collect::<Vec<_>>().join(" ")
}

pub struct Acao {
    tx: Transaction<'static, MySql>,
    pub quem: Quem,
    casa: Arc<Casa>,
    pub(crate) agora: NaiveDateTime,
}

impl Acao {
    pub async fn nova(banco: &Banco, quem: Quem, casa: Arc<Casa>) -> sqlx::Result<Self> {
        Ok(Acao { tx: banco.pool().begin().await?, quem, casa, agora: registro::agora() })
    }

    pub async fn valer(self) -> sqlx::Result<()> {
        self.tx.commit().await
    }

    pub fn conexao(&mut self) -> &mut MySqlConnection {
        &mut self.tx
    }

    /// Lê a tarefa e a tranca até o fim da ação: duas pessoas mexendo nela entram em fila.
    pub async fn ficha(&mut self, id: Id) -> Feito<Ficha> {
        let l = sqlx::query(
            "SELECT id, titulo, tipo, prioridade, status, responsavel_id, criado_por_id, tarefa_pai_id, duplicada_de_id,
                    bloqueado_em IS NOT NULL AS bloqueada, bloqueio_motivo, arquivada_em IS NOT NULL AS arquivada,
                    retorno_de, rodadas, interlocutor_id, pergunta_em IS NOT NULL AS pergunta, pergunta_de_id,
                    pergunta_para_id, versao_producao, prazo, combinado_para, defeito_quem, defeito_quando
               FROM tarefas WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
        )
        .bind(id)
        .fetch_optional(&mut *self.tx)
        .await?
        .ok_or(Erro::NaoAchou("Esta tarefa não existe mais."))?;
        let etapa: String = l.try_get("status")?;
        let tipo: String = l.try_get("tipo")?;
        let prioridade: String = l.try_get("prioridade")?;
        let (Some(etapa), Some(tipo), Some(prioridade)) =
            (Etapa::da_chave(&etapa), Tipo::da_chave(&tipo), Prioridade::da_chave(&prioridade))
        else {
            return regra(format!("A tarefa #{id} está em «{etapa}», que esta tela não conhece."));
        };
        Ok(Ficha {
            id,
            titulo: l.try_get("titulo")?,
            tipo,
            prioridade,
            etapa,
            responsavel: l.try_get("responsavel_id")?,
            criada_por: l.try_get("criado_por_id")?,
            mae: l.try_get("tarefa_pai_id")?,
            duplicada_de: l.try_get("duplicada_de_id")?,
            bloqueada: l.try_get::<i64, _>("bloqueada")? != 0,
            bloqueio_motivo: l.try_get("bloqueio_motivo")?,
            arquivada: l.try_get::<i64, _>("arquivada")? != 0,
            retorno_de: l.try_get("retorno_de")?,
            rodadas: l.try_get("rodadas")?,
            interlocutor: l.try_get("interlocutor_id")?,
            pergunta: l.try_get::<i64, _>("pergunta")? != 0,
            pergunta_de: l.try_get("pergunta_de_id")?,
            pergunta_para: l.try_get("pergunta_para_id")?,
            versao: limpo(l.try_get("versao_producao")?),
            prazo: l.try_get("prazo")?,
            combinado_para: l.try_get("combinado_para")?,
            defeito_quem: limpo(l.try_get("defeito_quem")?),
            defeito_quando: l.try_get("defeito_quando")?,
        })
    }

    async fn gravar(&mut self, id: Id, campos: Campos) -> sqlx::Result<Vec<&'static str>> {
        registro::alterar(&mut self.tx, &self.quem, &TAREFA, id, campos).await
    }

    // ---- avisos ---------------------------------------------------------------------------

    /// Ninguém é avisado do que ele mesmo fez.
    pub(crate) async fn avisar(&mut self, para: Option<Id>, a: &Aviso) -> sqlx::Result<()> {
        const SONOROS: [&str; 8] = [
            "direcionamento", "apontamento", "pergunta", "resposta", "retorno", "bloqueio", "destravamento",
            "compromisso",
        ];
        let Some(para) = para.filter(|&p| p != self.quem.id) else { return Ok(()) };
        let caber = |t: &str| {
            if t.chars().count() <= 255 {
                return t.to_owned();
            }
            format!("{}…", t.chars().take(254).collect::<String>().trim_end())
        };
        let rota = match (a.dia, &a.caminho) {
            (Some(dia), _) => format!("{}/agenda?em={dia}", self.casa.url),
            (_, Some(caminho)) => format!("{}{caminho}", self.casa.url),
            _ => self.casa.rota() + if a.esperando { "?esperando=1" } else { "" },
        };
        registro::inserir_sem_auditoria(
            &mut self.tx,
            "notificacoes",
            vec![
                ("destinatario_id", para.into()),
                ("tipo", a.tipo.into()),
                ("nivel", a.nivel.into()),
                ("icone", a.icone.into()),
                ("titulo", caber(&a.titulo).into()),
                ("meta", a.meta.as_deref().map(caber).into()),
                ("rota", rota.into()),
                ("tarefa_id", a.tarefa.into()),
                ("sonora", a.sonora.unwrap_or(SONOROS.contains(&a.tipo)).into()),
            ],
        )
        .await?;
        Ok(())
    }

    async fn avisar_todos(&mut self, para: Vec<Option<Id>>, a: &Aviso) -> sqlx::Result<()> {
        let mut vistos = vec![];
        for p in para.into_iter().flatten() {
            if !vistos.contains(&p) {
                vistos.push(p);
                self.avisar(Some(p), a).await?;
            }
        }
        Ok(())
    }

    async fn quem_tria(&mut self) -> sqlx::Result<Vec<Option<Id>>> {
        let ids: Vec<Id> = sqlx::query_scalar(
            "SELECT DISTINCT u.id FROM users u
               JOIN perfil_user pu ON pu.user_id = u.id
               JOIN perfil_permissao pp ON pp.perfil_id = pu.perfil_id AND pp.incluir = 1
               JOIN permissoes p ON p.id = pp.permissao_id AND p.recurso = 'tarefas_triagem'
              WHERE u.ativo = 1 AND u.deleted_at IS NULL ORDER BY u.id",
        )
        .fetch_all(&mut *self.tx)
        .await?;
        Ok(ids.into_iter().map(Some).collect())
    }

    pub(crate) async fn existe(&mut self, tabela: &'static str, id: Option<Id>, recusa: &str) -> Feito<()> {
        let Some(id) = id else { return Ok(()) };
        let mut q = QueryBuilder::<MySql>::new("SELECT COUNT(*) FROM ");
        q.push(tabela).push(" WHERE id = ").push_bind(id);
        let n: i64 = q.build_query_scalar().fetch_one(&mut *self.tx).await?;
        if n == 0 { regra(recusa) } else { Ok(()) }
    }

    async fn passagem_aberta(&mut self, id: Id) -> sqlx::Result<Option<(Id, NaiveDateTime, Option<Id>)>> {
        let l = sqlx::query(
            "SELECT id, entrou_em, apontado_id FROM tarefa_eventos
              WHERE tarefa_id = ? AND saiu_em IS NULL ORDER BY entrou_em DESC, id DESC LIMIT 1",
        )
        .bind(id)
        .fetch_optional(&mut *self.tx)
        .await?;
        l.map(|l| {
            Ok((l.try_get("id")?, l.try_get_unchecked::<NaiveDateTime, _>("entrou_em")?, l.try_get("apontado_id")?))
        })
        .transpose()
    }

    async fn aprovada_nesta_passagem(&mut self, id: Id) -> sqlx::Result<bool> {
        let passagem = self.passagem_aberta(id).await?.map(|p| p.0);
        let ultimo: Option<bool> = sqlx::query_scalar(
            "SELECT aprovado FROM tarefa_relatorios_teste
              WHERE tarefa_id = ? AND tarefa_evento_id <=> ? ORDER BY id DESC LIMIT 1",
        )
        .bind(id)
        .bind(passagem)
        .fetch_optional(&mut *self.tx)
        .await?;
        Ok(ultimo.unwrap_or(false))
    }

    // ---- quem pode ------------------------------------------------------------------------

    async fn pode_mover(&mut self, t: &Ficha) -> Feito<()> {
        if t.arquivada {
            return regra("Esta tarefa está arquivada. Desarquive antes de mover.");
        }
        if self.quem.triar || t.responsavel == Some(self.quem.id) {
            return Ok(());
        }
        let Some(responsavel) = t.responsavel else {
            return regra("Esta tarefa ainda não tem responsável. Só quem faz triagem move o que está na fila.");
        };
        let nome: Option<String> = sqlx::query_scalar("SELECT name FROM users WHERE id = ? AND deleted_at IS NULL")
            .bind(responsavel)
            .fetch_optional(&mut *self.tx)
            .await?;
        regra(format!(
            "Esta tarefa está com {}. Só quem faz triagem move o trabalho de outra pessoa.",
            nome.as_deref().unwrap_or("outra pessoa")
        ))
    }

    async fn pode_encerrar(&mut self, id: Id) -> Feito<()> {
        let abertas: i64 = sqlx::query_scalar(
            "SELECT COUNT(*) FROM tarefas WHERE tarefa_pai_id = ? AND deleted_at IS NULL
                AND status NOT IN ('concluida','cancelada')",
        )
        .bind(id)
        .fetch_one(&mut *self.tx)
        .await?;
        match abertas {
            0 => Ok(()),
            1 => regra("Esta tarefa tem 1 subtarefa em aberto. Encerre ou cancele ela antes."),
            n => regra(format!("Esta tarefa tem {n} subtarefas em aberto. Encerre ou cancele cada uma antes.")),
        }
    }

    /// O nome de quem foi apontado, se a validação é de outra pessoa.
    async fn validacao_de_outro(&mut self, t: &Ficha) -> sqlx::Result<Option<String>> {
        if !t.etapa.tem_veredito() || self.quem.admin {
            return Ok(None);
        }
        let Some(apontado) = self.passagem_aberta(t.id).await?.and_then(|p| p.2).filter(|&a| a != self.quem.id)
        else {
            return Ok(None);
        };
        sqlx::query_scalar("SELECT name FROM users WHERE id = ? AND deleted_at IS NULL")
            .bind(apontado)
            .fetch_optional(&mut *self.tx)
            .await
    }

    // ---- criar e editar -------------------------------------------------------------------

    /// Confere e traduz os campos do formulário para colunas. Só os que vieram.
    async fn colunas(&mut self, c: Campo, atual: Option<&Ficha>) -> Feito<Campos> {
        let so_o_link = c.so_o_link();
        let mut campos: Campos = vec![];
        if let Some(titulo) = c.titulo {
            match ate(Some(titulo), 255, "Título")? {
                Some(t) => campos.push(("titulo", t.into())),
                None => return regra("Dê um título à tarefa."),
            }
        }
        if let Some(r) = c.resumo {
            campos.push(("resumo", ate(r, 500, "Descrição")?.into()));
        }
        let tipo = match limpo(c.tipo) {
            Some(t) => match Tipo::da_chave(&t) {
                Some(t) => Some(t),
                None => return regra("Escolha o tipo da tarefa: Desenvolvimento, Bug ou Operacional."),
            },
            None => atual.map(|a| a.tipo),
        };
        let Some(tipo) = tipo else {
            return regra("Escolha o tipo da tarefa: Desenvolvimento, Bug ou Operacional.");
        };
        campos.push(("tipo", tipo.chave().into()));

        // Quem não faz triagem não escolhe prioridade, responsável nem prazo do trabalho alheio.
        let triar = self.quem.triar;
        let prioridade = match (triar, atual, limpo(c.prioridade)) {
            (false, None, _) => Prioridade::NaoDefinida,
            (false, Some(a), _) | (true, Some(a), None) => a.prioridade,
            (true, None, None) => Prioridade::Media,
            (true, _, Some(p)) => match Prioridade::da_chave(&p) {
                Some(p) => p,
                None => return regra("Prioridade desconhecida."),
            },
        };
        campos.push(("prioridade", prioridade.chave().into()));

        if let Some(s) = c.sistema {
            self.existe("sistemas", s, "Este sistema não existe mais.").await?;
            campos.push(("sistema_id", s.into()));
        }
        if triar && let Some(r) = c.responsavel {
            self.existe("users", r, "Esta pessoa não existe mais.").await?;
            campos.push(("responsavel_id", r.into()));
        }
        let mexe_no_prazo = triar || atual.is_some_and(|a| a.responsavel == Some(self.quem.id));
        if mexe_no_prazo && let Some(p) = c.prazo {
            campos.push(("prazo", dia(p, "Prazo")?.into()));
        }
        if let Some(p) = c.pedido_por {
            campos.push(("pedido_por", ate(p, 255, "Quem pediu")?.into()));
        }
        if let Some(d) = c.combinado_para {
            campos.push(("combinado_para", dia(d, "Combinado com o cliente")?.into()));
        }

        if self.quem.ve_conversas_do_t3()
            && let Some(l) = c.conversa_t3
        {
            let link = limpo(l);
            if link.as_deref().is_some_and(|l| !link_do_t3(l)) {
                return regra("Use o link do T3, no formato https://app.t3.codes/threads/<ambiente>/<conversa>.");
            }
            campos.push(("conversa_t3", link.into()));
        }

        // Só o bug tem relato, e nele quem e quando são obrigatórios.
        if tipo == Tipo::Bug && !so_o_link {
            let quem = c.defeito_quem.map(|q| ate(q, 255, "Quem foi afetado")).transpose()?;
            let quando = c.defeito_quando.map(|q| hora(q, "Quando aconteceu")).transpose()?;
            if quem.clone().unwrap_or_else(|| atual.and_then(|a| a.defeito_quem.clone())).is_none() {
                return regra("Bug precisa dizer quem foi afetado: o cliente, o aluno ou a academia.");
            }
            if quando.unwrap_or_else(|| atual.and_then(|a| a.defeito_quando)).is_none() {
                return regra("Bug precisa dizer quando aconteceu: o dia e a hora.");
            }
            if let Some(q) = quem {
                campos.push(("defeito_quem", q.into()));
            }
            if let Some(q) = quando {
                campos.push(("defeito_quando", q.into()));
            }
        }
        Ok(campos)
    }

    /// `None`: a mesma tarefa acabou de ser criada (clique dobrado).
    pub async fn criar(&mut self, mut n: Nova) -> Feito<Option<Id>> {
        let tipo = limpo(n.campo.tipo.clone()).and_then(|t| Tipo::da_chave(&t));
        let c = &mut n.campo;
        c.titulo.get_or_insert_default();
        let Some(tipo) = tipo else {
            return regra("Escolha o tipo da tarefa: Desenvolvimento, Bug ou Operacional.");
        };
        // A subtarefa herda o contexto da mãe: o formulário dela não faz estas perguntas.
        if n.mae.is_none() {
            if tipo == Tipo::Bug {
                // No bug, quem foi afetado é quem pediu.
                c.pedido_por = Some(c.defeito_quem.clone().flatten());
            } else if limpo(c.pedido_por.clone().flatten()).is_none() {
                return regra("Diga quem pediu a tarefa.");
            }
            match n.combinado.as_deref() {
                Some("sim") if limpo(c.combinado_para.clone().flatten()).is_none() => {
                    return regra("Informe a data combinada com o cliente.");
                }
                Some("sim") => {}
                Some("nao") => c.combinado_para = None,
                _ => return regra("Diga se há prazo combinado com o cliente."),
            }
            if limpo(c.resumo.clone().flatten()).is_none() {
                return regra("Explique o que precisa ser feito.");
            }
            if tipo.passa_pelos_portoes() && c.sistema.flatten().is_none() {
                return regra("Escolha o sistema.");
            }
        }
        let itens: Vec<String> = std::mem::take(&mut n.itens).into_iter().filter_map(|i| limpo(Some(i))).collect();
        if itens.iter().any(|i| i.chars().count() > 255) {
            return regra("Cada item do checklist tem até 255 caracteres.");
        }

        let pedida = match limpo(n.etapa).as_deref() {
            None => None,
            Some("aberta") => Some(Etapa::Aberta),
            Some("backlog") => Some(Etapa::Backlog),
            Some(_) => return regra("Tarefa nova nasce em Aberta ou no Backlog."),
        };
        let responsavel = c.responsavel.flatten().filter(|_| self.quem.triar);
        // A mãe que não serve mais (encerrada, ou já filha) deixa a tarefa nascer solta; a que
        // não existe é endereço errado.
        let mae = match n.mae {
            None => None,
            Some(id) => match self.ficha(id).await {
                Err(Erro::NaoAchou(_)) => return regra("A tarefa principal não existe mais."),
                outra => Some(outra?).filter(Ficha::aceita_subtarefa).map(|m| m.id),
            },
        };
        let mut campos = self.colunas(n.campo, None).await?;
        campos.push(("criado_por_id", self.quem.id.into()));
        let titulo = match &campos[0] {
            ("titulo", Valor::Texto(t)) => t.clone(),
            _ => return regra("Dê um título à tarefa."),
        };

        if self.acabou_de_nascer(&campos).await? {
            return Ok(None);
        }
        let etapa = pedida
            .filter(|_| self.quem.triar)
            .unwrap_or(if responsavel.is_some() { Etapa::Backlog } else { Etapa::Aberta });
        campos.push(("status", etapa.chave().into()));
        let id = registro::inserir(&mut self.tx, &self.quem, &TAREFA, campos).await?;

        if let Some(mae) = mae {
            self.gravar(id, vec![("tarefa_pai_id", mae.into())]).await?;
        }
        for texto in itens {
            self.novo_item(id, texto).await?;
        }
        if responsavel.is_some() {
            self.avisar_direcionamento(id, &titulo, etapa, responsavel).await?;
        } else {
            let aviso = Aviso::novo("triagem", "marca", "clipboard", id, format!("«{titulo}» aguarda triagem"))
                .meta(format!("Aberta por {} · sem responsável", self.quem.nome));
            let quem = self.quem_tria().await?;
            self.avisar_todos(quem, &aviso).await?;
        }
        if let Some(compromisso) = n.compromisso.filter(|_| self.quem.vira_compromisso()) {
            sqlx::query("UPDATE compromissos SET tarefa_id = ?, updated_at = ? WHERE id = ? AND tarefa_id IS NULL")
                .bind(id)
                .bind(self.agora)
                .bind(compromisso)
                .execute(&mut *self.tx)
                .await?;
        }
        Ok(Some(id))
    }

    async fn acabou_de_nascer(&mut self, campos: &Campos) -> sqlx::Result<bool> {
        let mut q = QueryBuilder::<MySql>::new("SELECT COUNT(*) FROM tarefas WHERE deleted_at IS NULL AND created_at >= ");
        q.push_bind(self.agora - TimeDelta::minutes(1));
        for (campo, valor) in campos {
            q.push(" AND ").push(*campo);
            match valor {
                Valor::Nulo => q.push(" IS NULL"),
                Valor::Int(n) => q.push(" = ").push_bind(*n),
                Valor::Texto(t) | Valor::Segredo(t) => q.push(" = ").push_bind(t.clone()),
                Valor::Hora(h) => q.push(" = ").push_bind(*h),
                Valor::Dia(d) => q.push(" = ").push_bind(*d),
                Valor::Bool(b) => q.push(" = ").push_bind(*b),
            };
        }
        let n: i64 = q.build_query_scalar().fetch_one(&mut *self.tx).await?;
        Ok(n > 0)
    }

    async fn avisar_direcionamento(&mut self, id: Id, titulo: &str, etapa: Etapa, para: Option<Id>) -> sqlx::Result<()> {
        let aviso =
            Aviso::novo("direcionamento", "atencao", "user-plus", id, format!("«{titulo}» foi direcionada a você"))
                .meta(format!("Em {} · por {}", etapa.rotulo(), self.quem.nome));
        self.avisar(para, &aviso).await
    }

    /// O prazo novo passou do que foi combinado com o cliente: quem abriu a tarefa precisa saber.
    async fn avisar_prazo_tarde(&mut self, t: &Ficha, mudou: &[&'static str]) -> sqlx::Result<()> {
        let (Some(prazo), Some(combinado)) = (t.prazo, t.combinado_para) else { return Ok(()) };
        if prazo <= combinado || !(mudou.contains(&"prazo") || mudou.contains(&"combinado_para")) {
            return Ok(());
        }
        let titulo = format!("«{}» ficou para {}", t.titulo, prazo.format("%d/%m"));
        let aviso = Aviso::novo("prazo", "atencao", "calendar", t.id, titulo)
            .meta(format!("Com o cliente foi combinado {}. Avise o cliente.", combinado.format("%d/%m")));
        self.avisar(Some(t.criada_por), &aviso).await
    }

    /// Arrastar o prazo na Agenda. `de` é o que a pessoa via: se já mudou, ninguém passa por cima.
    pub async fn remarcar_prazo(&mut self, id: Id, prazo: Option<String>, de: Option<String>) -> Feito<NaiveDate> {
        let t = self.ficha(id).await?;
        if !self.quem.triar && t.responsavel != Some(self.quem.id) {
            return Err(Erro::Proibido("Só o responsável pela tarefa — ou quem faz triagem — remarca o prazo dela.".into()));
        }
        let Some(prazo) = dia(prazo, "Prazo")? else { return regra("Escolha o dia do prazo.") };
        if dia(de, "Prazo")? != t.prazo {
            return regra("Alguém já remarcou esta tarefa. Confira a agenda antes de mover de novo.");
        }
        let mudou = self.gravar(id, vec![("prazo", prazo.into())]).await?;
        self.avisar_prazo_tarde(&Ficha { prazo: Some(prazo), ..t }, &mudou).await?;
        Ok(prazo)
    }

    /// Devolve a etapa nova, se dar ou tirar o responsável levou a tarefa de coluna.
    pub async fn atualizar(&mut self, id: Id, c: Campo) -> Feito<Option<Etapa>> {
        let antes = self.ficha(id).await?;
        let so_o_link = c.so_o_link();
        let campos = self.colunas(c, Some(&antes)).await?;
        let mudou = self.gravar(id, campos).await?;
        let t = self.ficha(id).await?;
        if so_o_link {
            return Ok(None);
        }

        self.avisar_prazo_tarde(&t, &mudou).await?;

        let destino = match (t.etapa, t.responsavel) {
            (Etapa::Aberta, Some(_)) => Some(Etapa::Backlog),
            (Etapa::Backlog, None) => Some(Etapa::Aberta),
            _ => None,
        };
        if let Some(para) = destino {
            self.passar(&t, para, &Movimento::default(), false).await?;
        }
        if t.responsavel.is_some() && t.responsavel != antes.responsavel {
            self.avisar_direcionamento(id, &t.titulo, destino.unwrap_or(t.etapa), t.responsavel).await?;
        }
        Ok(destino)
    }

    // ---- mover ----------------------------------------------------------------------------

    pub async fn mover(&mut self, id: Id, m: Movimento) -> Feito<()> {
        let t = self.ficha(id).await?;
        self.pode_mover(&t).await?;
        if !m.de.is_empty() && m.de != t.etapa.chave() {
            return regra(format!(
                "Alguém já moveu esta tarefa para {}. Confira o quadro antes de mover de novo.",
                t.etapa.rotulo()
            ));
        }
        let Some(para) = Etapa::da_chave(&m.para) else { return regra("Esta etapa não existe.") };
        for (texto, limite, nome) in [
            (&m.versao, 60, "Versão"),
            (&m.o_que_foi_feito, 5000, "O que foi feito"),
            (&m.como_testar, 5000, "Como testar"),
            (&m.pr_commits, 2000, "PR e commits"),
        ] {
            ate(texto.clone(), limite, nome)?;
        }
        self.existe("users", m.interlocutor, "Esta pessoa não existe mais.").await?;
        if para == Etapa::Concluida
            && t.tipo.passa_pelos_portoes()
            && !self.quem.triar
            && regras::fluxo(t.tipo, t.etapa).contains(&para)
        {
            return regra(
                "Só quem faz triagem encerra uma tarefa de desenvolvimento. Registre o veredito da validação em \
                 produção — é ele que libera o encerramento.",
            );
        }
        if para == Etapa::EmProducao
            && let Some(aprovado) = m.aprovado
        {
            match self.validacao_de_outro(&t).await? {
                Some(nome) if !self.aprovada_nesta_passagem(id).await? => {
                    return regra(recusa_de_validar(&nome));
                }
                Some(_) => {}
                None => self.registrar_teste(&t, aprovado, limpo(m.notas.clone())).await?,
            }
        }
        self.passar(&t, para, &m, self.quem.triar).await?;
        if self.quem.triar && !m.ordem.is_empty() {
            self.regravar_ordem(para, &m.ordem).await?;
        }
        Ok(())
    }

    /// O miolo da passagem. `livre`: quem faz triagem não segue o caminho da esteira.
    async fn passar(&mut self, t: &Ficha, para: Etapa, m: &Movimento, livre: bool) -> Feito<()> {
        let de = t.etapa;
        let portoes = t.tipo.passa_pelos_portoes();
        if t.arquivada {
            return regra(format!("A tarefa {} está arquivada. Desarquive antes de mover.", t.codigo()));
        }
        let permitido =
            if livre { regras::livres(t.tipo, de).contains(&para) } else { regras::fluxo(t.tipo, de).contains(&para) };
        if !permitido {
            return regra(format!(
                "Transição inválida: não é possível mover de {} para {}.",
                de.rotulo(),
                para.rotulo()
            ));
        }

        let motivo = limpo(m.motivo.clone());
        let retorno = regras::e_retorno(de, para);
        let entrega = regras::pede_entrega(t.tipo, de, para);
        if para == Etapa::Backlog && t.responsavel.is_none() {
            return regra("É preciso direcionar a tarefa para alguém antes de mover para o Backlog.");
        }
        if para.encerrada() {
            self.pode_encerrar(t.id).await?;
        }
        if retorno && motivo.is_none() {
            return regra("É preciso dizer o que precisa ser corrigido.");
        }
        if para == Etapa::Cancelada && motivo.is_none() {
            return regra("O motivo do cancelamento é obrigatório.");
        }
        if para == Etapa::Concluida {
            let sem_numero: i64 = sqlx::query_scalar(
                "SELECT COUNT(*) FROM suporte_atendimentos
                  WHERE tarefa_id = ? AND destino = 'gestor' AND gestor_numero IS NULL",
            )
            .bind(t.id)
            .fetch_one(&mut *self.tx)
            .await?;
            if sem_numero > 0 {
                return regra(
                    "Atendimento do suporte: lance no Gestor e informe o número na conversa (Suporte WhatsApp) antes \
                     de concluir.",
                );
            }
        }
        let (feito, testar) = (limpo(m.o_que_foi_feito.clone()), limpo(m.como_testar.clone()));
        if entrega && (feito.is_none() || testar.is_none()) {
            return regra("Para mandar para revisão, diga o que foi feito e como testar.");
        }
        let versao = limpo(m.versao.clone());
        if portoes && matches!(para, Etapa::EmProducao | Etapa::Concluida) {
            if !self.aprovada_nesta_passagem(t.id).await? {
                return regra(if para == Etapa::EmProducao {
                    "Só é possível subir para produção depois de validar o staging."
                } else {
                    "Só é possível concluir depois de validar em produção."
                });
            }
            if versao.is_none() && t.versao.is_none() {
                return regra("É preciso registrar a versão que subiu para produção.");
            }
        }

        if let Some((evento, entrou, _)) = self.passagem_aberta(t.id).await? {
            sqlx::query("UPDATE tarefa_eventos SET saiu_em = ?, duracao_segundos = ?, updated_at = ? WHERE id = ?")
                .bind(self.agora)
                .bind((self.agora - entrou).num_seconds().max(0))
                .bind(self.agora)
                .bind(evento)
                .execute(&mut *self.tx)
                .await?;
        }

        // Em gravações separadas, como no PHP: cada uma é uma linha da auditoria.
        let mut campos: Campos = vec![("status", para.chave().into()), ("ordem", Valor::Nulo)];
        if para == Etapa::Aberta {
            campos.push(("responsavel_id", Valor::Nulo));
        }
        self.gravar(t.id, campos).await?;
        if de == Etapa::Cancelada {
            self.gravar(t.id, vec![("duplicada_de_id", Valor::Nulo)]).await?;
        }
        self.gravar(t.id, vec![("bloqueado_em", Valor::Nulo), ("bloqueio_motivo", Valor::Nulo)]).await?;

        let exame = regras::entra_em_exame(t.tipo, de, para);
        let mut marcas: Campos = if retorno {
            let mut c: Campos = vec![
                ("retorno_de", de.chave().into()),
                ("retorno_motivo", motivo.clone().into()),
                ("retorno_anexo_ids", Valor::Nulo),
            ];
            if !exame {
                c.push(("rodadas", Valor::Int(0)));
            }
            // Voltou do ar: a versão que estava lá não é mais a desta tarefa.
            if matches!(de, Etapa::Concluida | Etapa::EmProducao) && versao.is_none() {
                c.push(("versao_producao", Valor::Nulo));
            }
            c
        } else {
            vec![("retorno_de", Valor::Nulo), ("retorno_motivo", Valor::Nulo), ("retorno_anexo_ids", Valor::Nulo)]
        };
        marcas.extend([
            ("pergunta_de_id", Valor::Nulo),
            ("pergunta_para_id", Valor::Nulo),
            ("pergunta_em", Valor::Nulo),
        ]);
        if exame {
            marcas.push(("interlocutor_id", m.interlocutor.into()));
            marcas.push(("rodadas", Valor::Int(0)));
        }
        if let Some(v) = &versao {
            marcas.push(("versao_producao", v.clone().into()));
        }
        self.gravar(t.id, marcas).await?;

        let responsavel = t.responsavel.filter(|_| para != Etapa::Aberta);
        if exame {
            let aviso =
                Aviso::novo("apontamento", "atencao", "eye", t.id, format!("«{}» está com você", t.titulo))
                    .meta(format!("Entrou em {} · apontada para você", para.rotulo()));
            self.avisar(m.interlocutor, &aviso).await?;
        }
        if retorno {
            let volta = match para {
                Etapa::EmAndamento => "voltou para correção",
                Etapa::EmStaging => "voltou para o staging",
                _ => "voltou para revisão",
            };
            let aviso =
                Aviso::novo("retorno", "atencao", "arrow-uturn-left", t.id, format!("\"{}\" {volta}", t.titulo))
                    .meta(rotulo_do_retorno(de.chave(), t.tipo));
            self.avisar(responsavel, &aviso).await?;
        }
        if para.encerrada() {
            let concluiu = para == Etapa::Concluida;
            let mut aviso = Aviso::novo(
                if concluiu { "conclusao" } else { "cancelamento" },
                if concluiu { "marca" } else { "atencao" },
                if concluiu { "check-circle" } else { "x-mark" },
                t.id,
                format!("«{}» foi {}", t.titulo, if concluiu { "concluída" } else { "cancelada" }),
            );
            aviso.meta = if concluiu {
                versao.clone().or_else(|| t.versao.clone()).map(|v| format!("Em produção · {v}"))
            } else {
                Some(encurtar(motivo.as_deref().unwrap_or_default(), 120))
            };
            self.avisar_todos(vec![Some(t.criada_por), responsavel], &aviso).await?;
        }

        let evento = registro::inserir_sem_auditoria(
            &mut self.tx,
            "tarefa_eventos",
            vec![
                ("tarefa_id", t.id.into()),
                ("user_id", self.quem.id.into()),
                ("apontado_id", m.interlocutor.filter(|_| exame).into()),
                ("de_status", de.chave().into()),
                ("para_status", para.chave().into()),
                ("motivo", motivo.into()),
                ("entrou_em", self.agora.into()),
            ],
        )
        .await?;
        if entrega {
            let numero: i64 = sqlx::query_scalar(
                "SELECT CAST(COALESCE(MAX(numero), 0) + 1 AS SIGNED) FROM tarefa_entregas WHERE tarefa_id = ?",
            )
            .bind(t.id)
            .fetch_one(&mut *self.tx)
            .await?;
            registro::inserir_sem_auditoria(
                &mut self.tx,
                "tarefa_entregas",
                vec![
                    ("tarefa_id", t.id.into()),
                    ("user_id", self.quem.id.into()),
                    ("tarefa_evento_id", evento.into()),
                    ("numero", numero.into()),
                    ("o_que_foi_feito", feito.into()),
                    ("como_testar", testar.into()),
                    ("pr_commits", limpo(m.pr_commits.clone()).into()),
                ],
            )
            .await?;
        }
        Ok(())
    }

    pub async fn posicionar(&mut self, etapa: &str, ids: &[Id]) -> Feito<()> {
        if !self.quem.triar {
            return regra("Só quem faz triagem posiciona os cards da coluna.");
        }
        let Some(etapa) = Etapa::da_chave(etapa) else { return regra("Esta etapa não existe.") };
        Ok(self.regravar_ordem(etapa, ids).await?)
    }

    /// Posição não é conteúdo: grava direto, sem auditoria. Card que saiu da coluna é ignorado.
    async fn regravar_ordem(&mut self, etapa: Etapa, ids: &[Id]) -> sqlx::Result<()> {
        for (i, id) in ids.iter().enumerate() {
            sqlx::query("UPDATE tarefas SET ordem = ?, updated_at = ? WHERE id = ? AND status = ? AND deleted_at IS NULL")
                .bind(i as u32 + 1)
                .bind(self.agora)
                .bind(id)
                .bind(etapa.chave())
                .execute(&mut *self.tx)
                .await?;
        }
        Ok(())
    }

    // ---- veredito, bloqueio, conversa -----------------------------------------------------

    pub async fn veredito(&mut self, id: Id, aprovado: bool, notas: Option<String>) -> Feito<Etapa> {
        let t = self.ficha(id).await?;
        if !t.tipo.passa_pelos_portoes() || !t.etapa.tem_veredito() {
            return regra("Só a tarefa em Em staging ou Em produção tem veredito para registrar.");
        }
        if let Some(nome) = self.validacao_de_outro(&t).await? {
            return regra(recusa_de_validar(&nome));
        }
        let notas = ate(notas, 2000, "Notas")?;
        if !aprovado && notas.is_none() {
            return regra("É preciso dizer o que reprovou no teste.");
        }
        self.registrar_teste(&t, aprovado, notas).await?;
        Ok(t.etapa)
    }

    async fn registrar_teste(&mut self, t: &Ficha, aprovado: bool, notas: Option<String>) -> Feito<()> {
        let passagem = self.passagem_aberta(t.id).await?.map(|p| p.0);
        registro::inserir_sem_auditoria(
            &mut self.tx,
            "tarefa_relatorios_teste",
            vec![
                ("tarefa_id", t.id.into()),
                ("user_id", self.quem.id.into()),
                ("tarefa_evento_id", passagem.into()),
                ("aprovado", aprovado.into()),
                ("notas", notas.into()),
            ],
        )
        .await?;
        let no_ar = t.etapa == Etapa::EmProducao;
        let mut aviso = Aviso::novo(
            "teste_staging",
            if aprovado { "marca" } else { "atencao" },
            if aprovado { "check-circle" } else { "alert-triangle" },
            t.id,
            format!(
                "{} {} {} de «{}»",
                self.quem.nome,
                if aprovado { "aprovou" } else { "reprovou" },
                if no_ar { "a produção" } else { "o staging" },
                t.titulo
            ),
        )
        .meta(match (no_ar, aprovado) {
            (true, true) => "Validada no ar · pronta para encerrar",
            (true, false) => "Reprovada na conferência em produção",
            (false, true) => "Staging validado · pronta para seguir",
            (false, false) => "Reprovada no teste do staging",
        });
        aviso.sonora = Some(!aprovado);
        self.avisar(t.responsavel, &aviso).await?;
        Ok(())
    }

    /// Trava ou destrava, conforme estiver. Devolve se ficou travada.
    pub async fn bloquear(&mut self, id: Id, motivo: Option<String>) -> Feito<bool> {
        let t = self.ficha(id).await?;
        if t.bloqueada {
            self.gravar(id, vec![("bloqueado_em", Valor::Nulo), ("bloqueio_motivo", Valor::Nulo)]).await?;
            let era = format!("Resolvido: {}", t.bloqueio_motivo.unwrap_or_default());
            let titulo = format!("«{}» foi destravada", t.titulo);
            let aviso =
                Aviso::novo("destravamento", "marca", "cadeado-aberto", id, titulo).meta(encurtar(&era, 120));
            self.avisar(t.responsavel, &aviso).await?;
            return Ok(false);
        }
        let Some(motivo) = ate(motivo, 2000, "Motivo")? else {
            return regra("É preciso dizer o que está travando a tarefa.");
        };
        if t.etapa.encerrada() {
            return regra("Tarefa encerrada não tem trabalho para travar.");
        }
        self.gravar(id, vec![("bloqueado_em", self.agora.into()), ("bloqueio_motivo", motivo.clone().into())]).await?;
        let aviso =
            Aviso::novo("bloqueio", "atencao", "cadeado-fechado", id, format!("«{}» foi bloqueada", t.titulo))
                .meta(encurtar(&motivo, 120));
        let mut quem = self.quem_tria().await?;
        quem.push(t.responsavel);
        self.avisar_todos(quem, &aviso).await?;
        Ok(true)
    }

    /// Responde, se a pergunta aberta é para esta pessoa; senão, pergunta.
    pub async fn conversar(&mut self, id: Id, corpo: Option<String>, para: Option<Id>) -> Feito<()> {
        let t = self.ficha(id).await?;
        let corpo = ate(corpo, 4000, "Mensagem")?;
        if t.espera_resposta_de(self.quem.id) {
            self.responder(&t, corpo).await
        } else {
            self.perguntar(&t, corpo, para).await
        }
    }

    async fn perguntar(&mut self, t: &Ficha, corpo: Option<String>, escolhido: Option<Id>) -> Feito<()> {
        let eu = self.quem.id;
        let Some(corpo) = corpo else { return regra("É preciso escrever a pergunta.") };
        if t.etapa.encerrada() {
            return regra("Tarefa encerrada não tem conversa em aberto.");
        }
        let outro_lado = t.outro_lado_de(eu);
        let Some(para) = escolhido.or(outro_lado) else { return regra("Escolha para quem vai a pergunta.") };
        if para == eu {
            return regra("A pergunta precisa ir para outra pessoa.");
        }
        if Some(para) != outro_lado && !self.conta_ativa(para).await? {
            return regra("Essa pessoa não está ativa no sistema; escolha outra.");
        }
        self.gravar_comentario(t.id, corpo, true).await?;
        self.manter_na_conversa(t, vec![t.interlocutor, t.pergunta_para, Some(eu), Some(para)]).await?;
        // Complementar a própria pergunta não abre rodada nova.
        let rodadas = t.rodadas + u32::from(!t.pergunta || t.pergunta_para == Some(eu));
        self.gravar(
            t.id,
            vec![
                ("rodadas", rodadas.into()),
                ("interlocutor_id", para.into()),
                ("pergunta_de_id", eu.into()),
                ("pergunta_para_id", para.into()),
                ("pergunta_em", self.agora.into()),
            ],
        )
        .await?;
        let mut aviso = Aviso::novo(
            "pergunta",
            if rodadas >= 3 { "critico" } else { "atencao" },
            "duvida",
            t.id,
            format!("{} perguntou em «{}»", self.quem.nome, t.titulo),
        )
        .meta(format!("{}ª rodada · aguardando sua resposta", rodadas.max(1)));
        aviso.esperando = true;
        self.avisar(Some(para), &aviso).await?;
        Ok(())
    }

    async fn responder(&mut self, t: &Ficha, corpo: Option<String>) -> Feito<()> {
        let eu = self.quem.id;
        let Some(corpo) = corpo else { return regra("É preciso escrever a resposta.") };
        self.gravar_comentario(t.id, corpo, false).await?;
        self.manter_na_conversa(t, vec![t.interlocutor, Some(eu)]).await?;
        self.gravar(
            t.id,
            vec![
                ("interlocutor_id", t.pergunta_de.into()),
                ("pergunta_de_id", Valor::Nulo),
                ("pergunta_para_id", Valor::Nulo),
                ("pergunta_em", Valor::Nulo),
            ],
        )
        .await?;
        let titulo = format!("{} respondeu em «{}»", self.quem.nome, t.titulo);
        let aviso = Aviso::novo("resposta", "marca", "duvida", t.id, titulo).meta("A bola voltou para você");
        self.avisar(t.pergunta_de, &aviso).await?;
        Ok(())
    }

    pub async fn conta_ativa(&mut self, id: Id) -> sqlx::Result<bool> {
        let n: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM users WHERE id = ? AND ativo = 1 AND deleted_at IS NULL")
            .bind(id)
            .fetch_one(&mut *self.tx)
            .await?;
        Ok(n > 0)
    }

    /// A pergunta troca de mãos, mas quem já conversou continua vendo a conversa.
    async fn manter_na_conversa(&mut self, t: &Ficha, ids: Vec<Option<Id>>) -> sqlx::Result<()> {
        for id in ids.into_iter().flatten() {
            if id != t.criada_por && Some(id) != t.responsavel {
                self.por_na_conversa(t.id, id).await?;
            }
        }
        Ok(())
    }

    pub async fn por_na_conversa(&mut self, tarefa: Id, pessoa: Id) -> sqlx::Result<()> {
        let ja: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM chat_participantes WHERE tarefa_id = ? AND user_id = ?")
            .bind(tarefa)
            .bind(pessoa)
            .fetch_one(&mut *self.tx)
            .await?;
        if ja == 0 {
            registro::inserir_sem_auditoria(
                &mut self.tx,
                "chat_participantes",
                vec![
                    ("tarefa_id", tarefa.into()),
                    ("user_id", pessoa.into()),
                    ("adicionado_por_id", self.quem.id.into()),
                ],
            )
            .await?;
        }
        Ok(())
    }

    /// Chamar alguém para a conversa pelo chat.
    pub async fn chamar(&mut self, t: &Ficha, pessoa: Id, ja_estao: &[Id]) -> Feito<()> {
        if t.etapa.encerrada() {
            return regra("Esta tarefa está encerrada. Reabra a tarefa para chamar alguém.");
        }
        if !self.conta_ativa(pessoa).await? {
            return regra("Essa conta não está ativa.");
        }
        if ja_estao.contains(&pessoa) {
            let nome: String = sqlx::query_scalar("SELECT name FROM users WHERE id = ?")
                .bind(pessoa)
                .fetch_one(&mut *self.tx)
                .await?;
            return regra(format!("{nome} já está nesta conversa."));
        }
        self.por_na_conversa(t.id, pessoa).await?;
        let titulo = format!("{} chamou você para a conversa de «{}»", self.quem.nome, t.titulo);
        let aviso = Aviso::novo("comentario", "marca", "chat", t.id, titulo).meta("Dá para ler tudo o que já foi dito.");
        self.avisar(Some(pessoa), &aviso).await?;
        Ok(())
    }

    // ---- comentários ----------------------------------------------------------------------

    pub async fn publicar_comentario(&mut self, t: &Ficha, corpo: String) -> Feito<()> {
        self.gravar_comentario(t.id, corpo.clone(), false).await?;
        let validador = self.passagem_aberta(t.id).await?.and_then(|p| p.2);
        let na_conversa: Vec<Id> =
            sqlx::query_scalar("SELECT user_id FROM chat_participantes WHERE tarefa_id = ? ORDER BY id")
                .bind(t.id)
                .fetch_all(&mut *self.tx)
                .await?;
        let mut envolvidos: Vec<Id> = vec![];
        for p in [t.responsavel, validador, Some(t.criada_por)].into_iter().flatten().chain(na_conversa) {
            if p != self.quem.id && !envolvidos.contains(&p) {
                envolvidos.push(p);
            }
        }
        let meta = encurtar(&em_linha(&corpo), 90);
        let inicio = format!("{} escreveu", self.quem.nome);
        for para in envolvidos {
            // Várias mensagens seguidas viram um aviso só, com a contagem.
            let aberta = sqlx::query(
                "SELECT id, titulo FROM notificacoes WHERE destinatario_id = ? AND tipo = 'comentario' AND tarefa_id = ?
                    AND lida_em IS NULL AND LEFT(titulo, CHAR_LENGTH(?)) = ? ORDER BY id DESC LIMIT 1",
            )
            .bind(para)
            .bind(t.id)
            .bind(&inicio)
            .bind(&inicio)
            .fetch_optional(&mut *self.tx)
            .await?;
            if let Some(l) = aberta {
                let antes: String = l.try_get("titulo")?;
                let quantas = antes[inicio.len().min(antes.len())..]
                    .trim_start()
                    .split_once(" mensagens em ")
                    .and_then(|(n, _)| n.parse::<u32>().ok())
                    .map_or(2, |n| n + 1);
                let titulo: String =
                    format!("{inicio} {quantas} mensagens em «{}»", t.titulo).chars().take(255).collect();
                sqlx::query("UPDATE notificacoes SET titulo = ?, meta = ?, updated_at = ? WHERE id = ?")
                    .bind(titulo)
                    .bind(&meta)
                    .bind(self.agora)
                    .bind(l.try_get::<Id, _>("id")?)
                    .execute(&mut *self.tx)
                    .await?;
                continue;
            }
            let titulo = format!("{inicio} em «{}»", t.titulo);
            let mut aviso = Aviso::novo("comentario", "marca", "chat", t.id, titulo).meta(meta.clone());
            aviso.sonora = Some(Some(para) == t.responsavel || Some(para) == validador);
            self.avisar(Some(para), &aviso).await?;
        }
        Ok(())
    }

    /// Grava e cuida do que todo comentário provoca: a arquivada que volta quando quem a
    /// abriu responde, e a conversa lida até ali por quem escreveu.
    async fn gravar_comentario(&mut self, tarefa: Id, corpo: String, pergunta: bool) -> Feito<Id> {
        let mut campos: Campos =
            vec![("tarefa_id", tarefa.into()), ("autor_id", self.quem.id.into()), ("corpo", corpo.clone().into())];
        if pergunta {
            campos.push(("pergunta", true.into()));
        }
        let id = registro::inserir(&mut self.tx, &self.quem, &COMENTARIO, campos).await?;
        let t = self.ficha(tarefa).await?;
        if t.arquivada && t.criada_por == self.quem.id {
            self.tirar_do_arquivo(tarefa).await?;
            let meta = format!("{} respondeu: {}", self.quem.nome, encurtar(&corpo, 80));
            self.avisar_volta(&t, &meta).await?;
        }
        self.leu_ate(tarefa, id).await?;
        Ok(id)
    }

    pub async fn leu_ate(&mut self, tarefa: Id, comentario: Id) -> sqlx::Result<()> {
        marcar_lido(&mut self.tx, self.quem.id, tarefa, comentario, true).await
    }

    async fn comentario_meu(&mut self, id: Id, verbo: &str) -> Feito<Id> {
        let l = sqlx::query("SELECT tarefa_id, autor_id FROM tarefa_comentarios WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(&mut *self.tx)
            .await?
            .ok_or(Erro::NaoAchou("Esta mensagem não existe mais."))?;
        if l.try_get::<Option<Id>, _>("autor_id")? != Some(self.quem.id) {
            return Err(Erro::Proibido(format!("Só o autor {verbo} a própria mensagem.")));
        }
        Ok(l.try_get("tarefa_id")?)
    }

    /// Devolve a tarefa do comentário.
    pub async fn corrigir_comentario(&mut self, id: Id, corpo: Option<String>) -> Feito<Id> {
        let tarefa = self.comentario_meu(id, "corrige").await?;
        let Some(corpo) = ate(corpo, 4000, "Comentário")? else { return regra("Escreva alguma coisa.") };
        let campos = vec![("corpo", corpo.into()), ("editado_em", self.agora.into())];
        registro::alterar(&mut self.tx, &self.quem, &COMENTARIO, id, campos).await?;
        Ok(tarefa)
    }

    pub async fn apagar_comentario(&mut self, id: Id) -> Feito<Id> {
        let tarefa = self.comentario_meu(id, "apaga").await?;
        registro::excluir(&mut self.tx, &self.quem, &COMENTARIO, id).await?;
        Ok(tarefa)
    }

    // ---- checklist ------------------------------------------------------------------------

    async fn novo_item(&mut self, tarefa: Id, texto: String) -> sqlx::Result<Id> {
        let ordem: i64 = sqlx::query_scalar(
            "SELECT CAST(COALESCE(MAX(ordem), 0) + 1 AS SIGNED) FROM tarefa_itens WHERE tarefa_id = ?",
        )
        .bind(tarefa)
        .fetch_one(&mut *self.tx)
        .await?;
        let campos = vec![
            ("feito", false.into()),
            ("texto", texto.into()),
            ("tarefa_id", tarefa.into()),
            ("ordem", ordem.into()),
        ];
        registro::inserir(&mut self.tx, &self.quem, &ITEM, campos).await
    }

    pub async fn criar_item(&mut self, tarefa: Id, texto: Option<String>) -> Feito<Id> {
        self.ficha(tarefa).await?;
        let Some(texto) = ate(texto, 255, "Item")? else { return regra("Escreva o item.") };
        Ok(self.novo_item(tarefa, texto).await?)
    }

    pub async fn mudar_item(&mut self, id: Id, texto: Option<String>, feito: Option<bool>) -> Feito<()> {
        self.existe_item(id).await?;
        let mut campos: Campos = vec![];
        if let Some(t) = ate(texto, 255, "Item")? {
            campos.push(("texto", t.into()));
        }
        if let Some(f) = feito {
            campos.push(("feito", f.into()));
        }
        registro::alterar(&mut self.tx, &self.quem, &ITEM, id, campos).await?;
        Ok(())
    }

    pub async fn excluir_item(&mut self, id: Id) -> Feito<()> {
        self.existe_item(id).await?;
        Ok(registro::excluir(&mut self.tx, &self.quem, &ITEM, id).await?)
    }

    async fn existe_item(&mut self, id: Id) -> Feito<()> {
        let achou: Option<Id> = sqlx::query_scalar("SELECT id FROM tarefa_itens WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(&mut *self.tx)
            .await?;
        achou.map(|_| ()).ok_or(Erro::NaoAchou("Este item não existe mais."))
    }

    pub async fn ordenar_itens(&mut self, tarefa: Id, ids: &[Id]) -> Feito<()> {
        self.ficha(tarefa).await?;
        for (i, id) in ids.iter().enumerate() {
            sqlx::query("UPDATE tarefa_itens SET ordem = ?, updated_at = ? WHERE id = ? AND tarefa_id = ?")
                .bind(i as u32 + 1)
                .bind(self.agora)
                .bind(id)
                .bind(tarefa)
                .execute(&mut *self.tx)
                .await?;
        }
        Ok(())
    }

    // ---- anexos ---------------------------------------------------------------------------

    pub async fn anexar(&mut self, tarefa: Id, arquivos: &[ArquivoPronto]) -> Feito<Vec<Id>> {
        self.ficha(tarefa).await?;
        let mut ids = vec![];
        for a in arquivos {
            let campos = vec![
                ("autor_id", self.quem.id.into()),
                ("nome_original", a.nome_original.clone().into()),
                ("nome_arquivo", a.nome_arquivo.clone().into()),
                ("mime", a.mime.clone().into()),
                ("caminho", a.caminho.clone().into()),
                ("caminho_miniatura", a.miniatura.clone().into()),
                ("tamanho", (a.tamanho as i64).into()),
                ("tarefa_id", tarefa.into()),
            ];
            ids.push(registro::inserir(&mut self.tx, &self.quem, &ANEXO, campos).await?);
        }
        Ok(ids)
    }

    /// As imagens que foram junto com a devolução aparecem ao lado do motivo.
    pub async fn ligar_ao_retorno(&mut self, tarefa: Id, anexos: &[Id]) -> Feito<()> {
        if self.ficha(tarefa).await?.retorno_de.is_some() && !anexos.is_empty() {
            let lista = anexos.iter().map(Id::to_string).collect::<Vec<_>>().join(",");
            self.gravar(tarefa, vec![("retorno_anexo_ids", format!("[{lista}]").into())]).await?;
        }
        Ok(())
    }

    /// Devolve os arquivos a apagar da pasta depois que a ação valer.
    pub async fn excluir_anexo(&mut self, id: Id) -> Feito<Vec<String>> {
        let l = sqlx::query("SELECT autor_id, caminho, caminho_miniatura FROM tarefa_anexos WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(&mut *self.tx)
            .await?
            .ok_or(Erro::NaoAchou("Este anexo não existe mais."))?;
        if l.try_get::<Option<Id>, _>("autor_id")? != Some(self.quem.id) {
            return Err(Erro::Proibido("Só quem anexou apaga o próprio arquivo.".into()));
        }
        registro::excluir(&mut self.tx, &self.quem, &ANEXO, id).await?;
        Ok([Some(l.try_get("caminho")?), l.try_get("caminho_miniatura")?].into_iter().flatten().collect())
    }

    // ---- excluir, duplicada, arquivo ------------------------------------------------------

    /// Apaga de vez. Devolve os arquivos a tirar da pasta depois que a ação valer.
    pub async fn excluir(&mut self, id: Id) -> Feito<Vec<String>> {
        let t = self.ficha(id).await?;
        if !self.quem.triar {
            return regra("Só quem faz triagem exclui tarefa. Para encerrar sem apagar, cancele.");
        }
        self.pode_encerrar(id).await?;
        let mut aviso =
            Aviso::novo("exclusao", "atencao", "trash", id, format!("«{}» foi excluída do quadro", t.titulo))
                .meta(format!("Por {} · sem desfazer", self.quem.nome));
        aviso.tarefa = None;
        self.avisar_todos(vec![Some(t.criada_por), t.responsavel], &aviso).await?;
        let caminhos: Vec<String> = sqlx::query("SELECT caminho, caminho_miniatura FROM tarefa_anexos WHERE tarefa_id = ?")
            .bind(id)
            .fetch_all(&mut *self.tx)
            .await?
            .iter()
            .map(|l| Ok([l.try_get::<Option<String>, _>(0)?, l.try_get(1)?]))
            .collect::<sqlx::Result<Vec<_>>>()?
            .into_iter()
            .flatten()
            .flatten()
            .collect();
        registro::excluir(&mut self.tx, &self.quem, &TAREFA, id).await?;
        Ok(caminhos)
    }

    /// Cancela apontando para a original. Devolve o código dela.
    pub async fn duplicada(&mut self, id: Id, original: &str) -> Feito<String> {
        let numero = original.trim().trim_start_matches('#').parse::<Id>().unwrap_or(0);
        let t = self.ficha(id).await?;
        let o = match self.ficha(numero).await {
            Err(Erro::NaoAchou(_)) => return regra(format!("Não há tarefa {}.", original.trim())),
            outro => outro?,
        };
        self.pode_mover(&t).await?;
        if t.id == o.id {
            return regra("Uma tarefa não é duplicada de si mesma.");
        }
        if t.etapa.encerrada() {
            return regra(format!(
                "A tarefa {} já está encerrada. Só tarefa em curso é marcada como duplicada.",
                t.codigo()
            ));
        }
        if let Some(outra) = o.duplicada_de {
            return regra(format!("A tarefa {} já é duplicada da #{outra}. Aponte para a #{outra}.", o.codigo()));
        }
        if o.etapa == Etapa::Cancelada {
            return regra(format!(
                "A tarefa {} está cancelada e não pode ser a original. Reabra-a ou mantenha esta.",
                o.codigo()
            ));
        }
        let motivo = format!("Duplicada de {} · {}", o.codigo(), encurtar(&o.titulo, 120));
        let m = Movimento { motivo: Some(motivo), ..Movimento::default() };
        self.passar(&t, Etapa::Cancelada, &m, false).await?;
        self.gravar(id, vec![("duplicada_de_id", o.id.into())]).await?;
        Ok(o.codigo())
    }

    pub async fn arquivar(&mut self, id: Id, motivo: Option<String>, nota: Option<String>) -> Feito<()> {
        if !self.quem.triar {
            return regra("Só quem faz triagem arquiva tarefa.");
        }
        let t = self.ficha(id).await?;
        if t.arquivada {
            return regra(format!("A tarefa {} já está arquivada.", t.codigo()));
        }
        if t.etapa.encerrada() {
            return regra(format!("A tarefa {} já está encerrada. Só tarefa em curso é arquivada.", t.codigo()));
        }
        let motivo = limpo(motivo).unwrap_or_default();
        let Some((chave, rotulo)) = MOTIVOS_DO_ARQUIVO.into_iter().find(|(c, _)| *c == motivo) else {
            let opcoes: Vec<String> = MOTIVOS_DO_ARQUIVO.iter().map(|(c, r)| format!("{c} ({r})")).collect();
            return regra(format!("Diga por que está arquivando: {}.", opcoes.join(", ")));
        };
        let nota = ate(nota, 2000, "Nota")?;
        let filhas: Vec<Id> = sqlx::query_scalar(
            "SELECT id FROM tarefas WHERE tarefa_pai_id = ? AND deleted_at IS NULL AND arquivada_em IS NULL
                AND status NOT IN ('concluida','cancelada') ORDER BY id",
        )
        .bind(id)
        .fetch_all(&mut *self.tx)
        .await?;
        if !filhas.is_empty() {
            let lista: Vec<String> = filhas.iter().map(|f| format!("#{f}")).collect();
            return regra(format!(
                "A tarefa {} tem subtarefas em curso ({}). Arquive ou encerre as subtarefas antes.",
                t.codigo(),
                lista.join(", ")
            ));
        }

        let quem_abriu: Option<String> =
            sqlx::query_scalar("SELECT name FROM users WHERE id = ? AND id <> ? AND deleted_at IS NULL")
                .bind(t.criada_por)
                .bind(self.quem.id)
                .fetch_optional(&mut *self.tx)
                .await?;
        let ponto = nota.as_ref().map_or(".".into(), |n| format!(": {}.", n.trim_end_matches('.')));
        let convite = quem_abriu.map_or(
            "Saiu do quadro, mas guarda o histórico. Um comentário de quem abriu a traz de volta.".into(),
            |n| format!("{n}, se ainda precisar disto, responda aqui que ela volta para o quadro."),
        );
        // O comentário vem antes da marca: depois dela, traria a tarefa de volta.
        self.gravar_comentario(id, format!("Arquivada · {rotulo}{ponto}\n{convite}"), false).await?;
        self.gravar(
            id,
            vec![
                ("arquivada_em", self.agora.into()),
                ("arquivada_por_id", self.quem.id.into()),
                ("arquivamento_motivo", chave.into()),
                ("arquivamento_nota", nota.clone().into()),
            ],
        )
        .await?;
        let meta = nota.map_or(rotulo.to_owned(), |n| format!("{rotulo}: {n}"));
        let aviso = Aviso::novo("arquivamento", "marca", "arquivo", id, format!("«{}» foi arquivada", t.titulo))
            .meta(encurtar(&meta, 120));
        self.avisar_todos(vec![Some(t.criada_por), t.responsavel], &aviso).await?;
        Ok(())
    }

    pub async fn desarquivar(&mut self, id: Id) -> Feito<Etapa> {
        if !self.quem.triar {
            return regra("Só quem faz triagem desarquiva tarefa.");
        }
        let t = self.ficha(id).await?;
        if !t.arquivada {
            return regra(format!("A tarefa {} não está arquivada.", t.codigo()));
        }
        self.tirar_do_arquivo(id).await?;
        self.gravar_comentario(id, format!("Desarquivada. Voltou para {}.", t.etapa.rotulo()), false).await?;
        let meta = format!("Desarquivada por {}", self.quem.nome);
        self.avisar_volta(&t, &meta).await?;
        Ok(t.etapa)
    }

    async fn tirar_do_arquivo(&mut self, id: Id) -> sqlx::Result<()> {
        let campos = ["arquivada_em", "arquivada_por_id", "arquivamento_motivo", "arquivamento_nota"];
        self.gravar(id, campos.map(|c| (c, Valor::Nulo)).into()).await?;
        Ok(())
    }

    async fn avisar_volta(&mut self, t: &Ficha, meta: &str) -> sqlx::Result<()> {
        let titulo = format!("«{}» voltou do arquivo", t.titulo);
        let aviso = Aviso::novo("desarquivamento", "marca", "arquivo", t.id, titulo).meta(encurtar(meta, 120));
        let mut quem = self.quem_tria().await?;
        quem.push(t.responsavel);
        self.avisar_todos(quem, &aviso).await
    }
}

fn recusa_de_validar(nome: &str) -> String {
    format!("Esta validação foi apontada para {nome} — só quem foi apontado registra o veredito.")
}

/// Anda para a frente, nunca para trás. `lido` falso marca só a entrega.
pub async fn marcar_lido(c: &mut MySqlConnection, quem: Id, tarefa: Id, ate: Id, lido: bool) -> sqlx::Result<()> {
    let agora = registro::agora();
    sqlx::query(
        "INSERT INTO chat_leituras (user_id, tarefa_id, entregue_ate_id, lido_ate_id, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           updated_at = IF(? > entregue_ate_id OR ? > lido_ate_id, ?, updated_at),
           entregue_ate_id = GREATEST(entregue_ate_id, ?), lido_ate_id = GREATEST(lido_ate_id, ?)",
    )
    .bind(quem)
    .bind(tarefa)
    .bind(ate)
    .bind(if lido { ate } else { 0 })
    .bind(agora)
    .bind(agora)
    .bind(ate)
    .bind(if lido { ate } else { 0 })
    .bind(agora)
    .bind(ate)
    .bind(if lido { ate } else { 0 })
    .execute(c)
    .await?;
    Ok(())
}
