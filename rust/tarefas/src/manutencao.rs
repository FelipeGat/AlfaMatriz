//! Manutenção e atualizações: os erros que o vigia de logs agrupou, os changelogs publicados e as
//! próximas janelas marcadas na Agenda. Espelha `ManutencaoController`.

use std::collections::{BTreeMap, HashMap};

use chrono::{NaiveDate, NaiveDateTime, TimeDelta, Timelike};
use serde::{Deserialize, Serialize};
use sqlx::mysql::MySqlRow;
use sqlx::{MySql, MySqlConnection, QueryBuilder, Row};

use crate::acoes::{Acao, Erro as Recusa, Feito, ate, regra};
use crate::banco::{Banco, instante, quando, texto};
use crate::dominio::{Id, Instante, rotulo_da_etapa};
use crate::registro::{self, IGNORADO};
use crate::vigia::{self, Alvo, Regra, eh_regex};

/// Quantos erros a tela lista de uma vez. Passou disso, ela diz que cortou.
pub const LIMITE: usize = 200;
pub const POR_PAGINA: i64 = 15;
/// Hoje e os seis dias anteriores.
pub const DIAS: usize = 7;

/// Os filtros, com os nomes que os links antigos usam. Valor desconhecido vale como nenhum.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Recorte {
    pub sistema: String,
    pub ambiente: String,
    pub situacao: String,
    pub pagina: String,
}

impl Recorte {
    pub fn sistema(&self) -> Option<Id> {
        self.sistema.parse().ok().filter(|s| *s > 0)
    }
    pub fn ambiente(&self) -> Option<&str> {
        Some(self.ambiente.as_str()).filter(|a| ["producao", "staging"].contains(a))
    }
    /// `None`: vigiados e ignorados.
    pub fn ignorados(&self) -> Option<bool> {
        match self.situacao.as_str() {
            "todos" => None,
            outra => Some(outra == "ignorados"),
        }
    }
}

#[derive(Debug, Default, Serialize)]
pub struct Erros {
    /// Da base inteira, e não do recorte.
    pub numeros: Numeros,
    /// Quem tem o vigia ligado, mesmo sem erro nenhum: "nada a mostrar" e "nem ligado" são coisas diferentes.
    pub sistemas: Vec<NoSistema>,
    pub erros: Vec<Erro>,
    pub cortou: bool,
    pub regras: Vec<RegraNaTela>,
}

#[derive(Debug, Default, Serialize)]
pub struct Numeros {
    pub vigiados: i64,
    pub vezes_24h: i64,
    pub picos: i64,
    pub ignorados: i64,
}

#[derive(Debug, Serialize)]
pub struct NoSistema {
    pub id: Id,
    /// Quantos há neste recorte, contando os que o limite deixou de fora.
    pub quantos: i64,
}

#[derive(Debug, Default, Serialize)]
pub struct Erro {
    pub id: Id,
    pub sistema: Id,
    pub ambiente: String,
    pub mensagem: String,
    pub excecao: Option<String>,
    pub total: i64,
    pub primeira_vez: Option<Instante>,
    pub ultima_vez: Option<Instante>,
    pub ignorado: bool,
    /// A regra que o cala, para poder desfazer.
    pub regra: Option<Id>,
    /// Quando o vigia avisou do pico, se foi nesta semana.
    pub pico_em: Option<Instante>,
    pub dias: [i64; DIAS],
    pub hora_mais_cheia: Option<HoraCheia>,
    pub tarefa: Option<DaTarefa>,
}

#[derive(Debug, Clone, Serialize)]
pub struct HoraCheia {
    pub total: i64,
    pub em: Instante,
}

#[derive(Debug, Clone, Serialize)]
pub struct DaTarefa {
    pub id: Id,
    pub titulo: String,
    pub etapa: String,
    /// A cor do selo da etapa.
    pub tom: Option<&'static str>,
    pub excluida: bool,
}

#[derive(Debug, Serialize)]
pub struct RegraNaTela {
    pub id: Id,
    pub sistema: Option<Id>,
    pub padrao: String,
    pub regex: bool,
    /// Quantos erros da base ela cala: é o tamanho do estrago de tirá-la.
    pub calados: usize,
}

#[derive(Debug, Default, Serialize)]
pub struct Atualizacoes {
    pub sistemas: Vec<NoSistema>,
    pub total: i64,
    pub pagina: i64,
    pub por: i64,
    pub lista: Vec<Atualizacao>,
}

#[derive(Debug, Default, Serialize)]
pub struct Atualizacao {
    pub id: Id,
    pub sistema: Id,
    pub data: NaiveDate,
    /// A hora do envio, quando se sabe: a do importado seria a da importação.
    pub hora: Option<String>,
    pub versao: Option<String>,
    pub titulo: Option<String>,
    pub importado: bool,
    pub arquivo: Option<String>,
    pub por: Option<String>,
    pub registrada_em: Option<Instante>,
    /// O texto como foi ao Telegram, com as marcas dele. Quem as interpreta é a tela.
    pub partes: Vec<String>,
    pub tarefas: Vec<DaTarefa>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Programada {
    pub id: Id,
    pub titulo: String,
    pub descricao: Option<String>,
    pub inicio: Instante,
    pub fim: Instante,
    pub sistema: Option<Id>,
    pub tarefa: Option<DaTarefa>,
    pub pessoas: Vec<String>,
}

/// As colunas são sempre `t_id`, `t_titulo`, `t_status` e `t_excluida`.
fn da_tarefa(l: &MySqlRow) -> sqlx::Result<Option<DaTarefa>> {
    let Some(id) = l.try_get::<Option<Id>, _>("t_id")? else { return Ok(None) };
    let etapa: String = l.try_get("t_status")?;
    Ok(Some(DaTarefa {
        id,
        titulo: l.try_get("t_titulo")?,
        tom: match etapa.as_str() {
            "concluida" => Some("good"),
            "cancelada" => None,
            _ => Some("brand"),
        },
        etapa: rotulo_da_etapa(&etapa).to_owned(),
        excluida: l.try_get::<i64, _>("t_excluida")? != 0,
    }))
}

const TAREFA: &str = "t.id AS t_id, t.titulo AS t_titulo, t.status AS t_status, t.deleted_at IS NOT NULL AS t_excluida";

fn filtrar(q: &mut QueryBuilder<MySql>, r: &Recorte) {
    if let Some(a) = r.ambiente() {
        q.push(" AND e.ambiente = ").push_bind(a.to_owned());
    }
    if let Some(i) = r.ignorados() {
        q.push(" AND e.ignorado = ").push_bind(i);
    }
}

async fn regras(c: &mut MySqlConnection) -> sqlx::Result<Vec<Regra>> {
    sqlx::query("SELECT id, sistema_id, padrao FROM vigia_ignorados ORDER BY sistema_id, padrao, id")
        .fetch_all(c)
        .await?
        .iter()
        .map(|l| Ok(Regra::nova(l.try_get("id")?, l.try_get("sistema_id")?, l.try_get("padrao")?)))
        .collect()
}

/// Todos os erros da base, como as regras os veem: o número, se está calado e o alvo.
async fn alvos(c: &mut MySqlConnection) -> sqlx::Result<Vec<(Id, bool, Alvo)>> {
    sqlx::query("SELECT id, sistema_id, padrao, excecao, mensagem, trecho, ignorado FROM vigia_erros ORDER BY id")
        .fetch_all(c)
        .await?
        .iter()
        .map(|l| {
            let opcional = |coluna: &str| l.try_get::<Option<String>, _>(coluna);
            let alvo = Alvo::novo(
                l.try_get("sistema_id")?,
                &l.try_get::<String, _>("padrao")?,
                opcional("excecao")?.as_deref(),
                &l.try_get::<String, _>("mensagem")?,
                opcional("trecho")?.as_deref(),
            );
            Ok((l.try_get("id")?, l.try_get("ignorado")?, alvo))
        })
        .collect()
}

/// As partes do changelog, separadas por uma linha só com `---`.
pub fn partes(texto: &str) -> Vec<String> {
    texto
        .split('\n')
        .collect::<Vec<_>>()
        .split(|linha| *linha == "---")
        .map(|p| p.join("\n").trim().to_owned())
        .filter(|p| !p.is_empty())
        .collect()
}

impl Banco {
    /// Muda quando o vigia grava, quando alguém mexe nas regras ou quando sai um changelog.
    pub async fn marca_da_manutencao(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('-',
               (SELECT CONCAT_WS('.', COUNT(*), COALESCE(SUM(total), 0), COALESCE(SUM(ignorado), 0),
                                 COUNT(tarefa_id), COALESCE(MAX(updated_at), 0)) FROM vigia_erros),
               (SELECT CONCAT_WS('.', COUNT(*), COALESCE(SUM(id), 0)) FROM vigia_ignorados),
               (SELECT CONCAT_WS('.', COUNT(*), COALESCE(MAX(id), 0)) FROM atualizacoes))",
        )
        .fetch_one(self.pool())
        .await
    }

    pub async fn erros_do_vigia(&self, r: &Recorte) -> sqlx::Result<Erros> {
        let agora = registro::agora();
        let uma_semana = agora - TimeDelta::days(DIAS as i64);
        // Uma transação só: a lista e os números falam do mesmo instante.
        let mut tx = self.pool().begin().await?;

        let ha_um_dia = agora - TimeDelta::days(1);
        let ha_um_dia = ha_um_dia.date().and_hms_opt(ha_um_dia.hour(), 0, 0).unwrap_or(ha_um_dia);
        let n = sqlx::query(
            "SELECT COUNT(*) AS todos, CAST(COALESCE(SUM(ignorado), 0) AS SIGNED) AS ignorados,
                    CAST(COALESCE(SUM(pico_avisado_em >= ?), 0) AS SIGNED) AS picos,
                    (SELECT CAST(COALESCE(SUM(total), 0) AS SIGNED) FROM vigia_erros_horas WHERE hora >= ?) AS vezes
               FROM vigia_erros",
        )
        .bind(uma_semana)
        .bind(ha_um_dia)
        .fetch_one(&mut *tx)
        .await?;
        let ignorados: i64 = n.try_get("ignorados")?;
        let numeros = Numeros {
            vigiados: n.try_get::<i64, _>("todos")? - ignorados,
            vezes_24h: n.try_get("vezes")?,
            picos: n.try_get("picos")?,
            ignorados,
        };

        let mut q = QueryBuilder::new("SELECT s.id, COUNT(e.id) AS quantos FROM sistemas s LEFT JOIN vigia_erros e ON e.sistema_id = s.id");
        filtrar(&mut q, r);
        q.push(
            " WHERE s.vigia_token_hash IS NOT NULL OR s.id IN (SELECT sistema_id FROM vigia_erros)
              GROUP BY s.id, s.nome ORDER BY s.nome, s.id",
        );
        let sistemas = q.build().fetch_all(&mut *tx).await?.iter().map(no_sistema).collect::<sqlx::Result<_>>()?;

        let regras = regras(&mut tx).await?;
        let alvos = alvos(&mut tx).await?;
        let de_cada: HashMap<Id, Option<Id>> = alvos
            .iter()
            .map(|(id, calado, a)| (*id, vigia::quem_cala(&regras, a).filter(|_| *calado).map(|r| r.id)))
            .collect();

        let mut q = QueryBuilder::new("SELECT e.id, e.sistema_id, e.ambiente, e.mensagem, e.excecao, CAST(e.total AS SIGNED) AS total,
                    e.primeira_vez, e.ultima_vez, e.ignorado, IF(e.pico_avisado_em >= ");
        q.push_bind(uma_semana).push(", e.pico_avisado_em, NULL) AS pico_em, ").push(TAREFA);
        q.push(" FROM vigia_erros e LEFT JOIN tarefas t ON t.id = e.tarefa_id WHERE TRUE");
        filtrar(&mut q, r);
        if let Some(s) = r.sistema() {
            q.push(" AND e.sistema_id = ").push_bind(s);
        }
        q.push(" ORDER BY e.ultima_vez DESC, e.id DESC LIMIT ").push_bind(LIMITE as i64 + 1);
        let linhas = q.build().fetch_all(&mut *tx).await?;
        let cortou = linhas.len() > LIMITE;
        let mut erros = linhas
            .iter()
            .take(LIMITE)
            .map(|l| {
                let id = l.try_get("id")?;
                Ok(Erro {
                    id,
                    sistema: l.try_get("sistema_id")?,
                    ambiente: l.try_get("ambiente")?,
                    mensagem: l.try_get("mensagem")?,
                    excecao: texto(l, "excecao")?,
                    total: l.try_get("total")?,
                    primeira_vez: quando(l, "primeira_vez")?,
                    ultima_vez: quando(l, "ultima_vez")?,
                    ignorado: l.try_get("ignorado")?,
                    regra: de_cada.get(&id).copied().flatten(),
                    pico_em: quando(l, "pico_em")?,
                    tarefa: da_tarefa(l)?,
                    ..Erro::default()
                })
            })
            .collect::<sqlx::Result<Vec<_>>>()?;
        semana(&mut tx, &mut erros, agora).await?;

        Ok(Erros {
            numeros,
            sistemas,
            erros,
            cortou,
            regras: regras
                .iter()
                .map(|r| RegraNaTela {
                    id: r.id,
                    sistema: r.sistema,
                    padrao: r.padrao.clone(),
                    regex: eh_regex(&r.padrao),
                    calados: alvos.iter().filter(|(_, _, a)| r.cala(a)).count(),
                })
                .collect(),
        })
    }

    pub async fn atualizacoes(&self, r: &Recorte) -> sqlx::Result<Atualizacoes> {
        let mut tx = self.pool().begin().await?;
        let sistemas: Vec<NoSistema> = sqlx::query(
            "SELECT s.id, COUNT(*) AS quantos FROM atualizacoes a JOIN sistemas s ON s.id = a.sistema_id
              GROUP BY s.id, s.nome ORDER BY s.nome, s.id",
        )
        .fetch_all(&mut *tx)
        .await?
        .iter()
        .map(no_sistema)
        .collect::<sqlx::Result<_>>()?;
        let total: i64 = sistemas.iter().filter(|s| r.sistema().is_none_or(|x| x == s.id)).map(|s| s.quantos).sum();
        let ultima = (total + POR_PAGINA - 1) / POR_PAGINA;
        let pagina = r.pagina.parse().unwrap_or(1).clamp(1, ultima.max(1));

        let mut q = QueryBuilder::<MySql>::new(
            "SELECT a.id, a.sistema_id, a.data, a.versao, a.titulo, a.texto, a.origem, a.arquivo, a.created_at, u.name AS por
               FROM atualizacoes a LEFT JOIN users u ON u.id = a.registrado_por_id AND u.deleted_at IS NULL",
        );
        if let Some(s) = r.sistema() {
            q.push(" WHERE a.sistema_id = ").push_bind(s);
        }
        q.push(" ORDER BY a.data DESC, a.id DESC LIMIT ").push_bind(POR_PAGINA).push(" OFFSET ").push_bind((pagina - 1) * POR_PAGINA);
        let mut lista = q
            .build()
            .fetch_all(&mut *tx)
            .await?
            .iter()
            .map(|l| {
                let data: NaiveDate = l.try_get("data")?;
                let gravada: Option<NaiveDateTime> = l.try_get_unchecked("created_at")?;
                let origem: String = l.try_get("origem")?;
                Ok(Atualizacao {
                    id: l.try_get("id")?,
                    sistema: l.try_get("sistema_id")?,
                    data,
                    hora: gravada.filter(|g| origem == "script" && g.date() == data).map(|g| g.format("%H:%M").to_string()),
                    versao: texto(l, "versao")?,
                    titulo: texto(l, "titulo")?,
                    importado: origem == "importado",
                    arquivo: texto(l, "arquivo")?,
                    por: l.try_get("por")?,
                    registrada_em: gravada.map(instante),
                    partes: partes(&l.try_get::<String, _>("texto")?),
                    tarefas: vec![],
                })
            })
            .collect::<sqlx::Result<Vec<_>>>()?;

        // As dos commits, e as que o quadro registrou na mesma versão: cada fonte enxerga um pedaço.
        if !lista.is_empty() {
            let ids: Vec<Id> = lista.iter().map(|a| a.id).collect();
            let mut q = QueryBuilder::<MySql>::new("SELECT p.atualizacao_id, ");
            q.push(TAREFA).push(" FROM atualizacao_tarefa p JOIN tarefas t ON t.id = p.tarefa_id WHERE p.atualizacao_id IN (");
            em_lista(&mut q, &ids);
            q.push(") UNION SELECT a.id, ").push(TAREFA).push(
                " FROM atualizacoes a JOIN tarefas t ON t.versao_producao = a.versao AND t.sistema_id = a.sistema_id
                   WHERE t.deleted_at IS NULL AND a.versao <> '' AND a.id IN (",
            );
            em_lista(&mut q, &ids);
            let mut por: HashMap<Id, BTreeMap<Id, DaTarefa>> = HashMap::new();
            for l in q.push(")").build().fetch_all(&mut *tx).await? {
                if let Some(t) = da_tarefa(&l)? {
                    por.entry(l.try_get("atualizacao_id")?).or_default().insert(t.id, t);
                }
            }
            for a in &mut lista {
                a.tarefas = por.remove(&a.id).unwrap_or_default().into_values().collect();
            }
        }
        Ok(Atualizacoes { sistemas, total, pagina, por: POR_PAGINA, lista })
    }

    /// Os compromissos da Agenda na categoria Deploy / manutenção que ainda não terminaram.
    pub async fn programadas(&self) -> sqlx::Result<Vec<Programada>> {
        let mut q = QueryBuilder::<MySql>::new(
            "SELECT c.id, c.titulo, c.descricao, TIMESTAMP(c.data, c.hora) AS inicio, TIMESTAMP(c.data_fim, c.hora_fim) AS fim,
                    COALESCE(c.sistema_id, t.sistema_id) AS sistema, ",
        );
        q.push(TAREFA);
        q.push(
            " FROM compromissos c LEFT JOIN tarefas t ON t.id = c.tarefa_id AND t.deleted_at IS NULL
              WHERE c.categoria = 'deploy' AND TIMESTAMP(c.data_fim, c.hora_fim) >= ",
        );
        q.push_bind(registro::agora()).push(" ORDER BY c.data, c.hora, c.id");
        let mut tx = self.pool().begin().await?;
        let mut lista = q
            .build()
            .fetch_all(&mut *tx)
            .await?
            .iter()
            .map(|l| {
                Ok(Programada {
                    id: l.try_get("id")?,
                    titulo: l.try_get("titulo")?,
                    descricao: texto(l, "descricao")?,
                    inicio: quando(l, "inicio")?.unwrap_or_default(),
                    fim: quando(l, "fim")?.unwrap_or_default(),
                    sistema: l.try_get("sistema")?,
                    tarefa: da_tarefa(l)?,
                    pessoas: vec![],
                })
            })
            .collect::<sqlx::Result<Vec<Programada>>>()?;
        for p in &mut lista {
            p.pessoas = sqlx::query_scalar(
                "SELECT u.name FROM compromisso_participantes p JOIN users u ON u.id = p.user_id AND u.deleted_at IS NULL
                  WHERE p.compromisso_id = ? ORDER BY u.name, u.id",
            )
            .bind(p.id)
            .fetch_all(&mut *tx)
            .await?;
        }
        Ok(lista)
    }
}

fn no_sistema(l: &MySqlRow) -> sqlx::Result<NoSistema> {
    Ok(NoSistema { id: l.try_get("id")?, quantos: l.try_get("quantos")? })
}

fn em_lista(q: &mut QueryBuilder<MySql>, ids: &[Id]) {
    let mut s = q.separated(", ");
    for id in ids {
        s.push_bind(*id);
    }
}

/// O total de cada dia e a hora em que o erro mais se concentrou.
async fn semana(c: &mut MySqlConnection, erros: &mut [Erro], agora: NaiveDateTime) -> sqlx::Result<()> {
    if erros.is_empty() {
        return Ok(());
    }
    let primeiro = agora.date() - TimeDelta::days(DIAS as i64 - 1);
    let mut q = QueryBuilder::<MySql>::new(
        "SELECT vigia_erro_id, CAST(hora AS DATETIME) AS hora, CAST(total AS SIGNED) AS total FROM vigia_erros_horas WHERE hora >= ",
    );
    q.push_bind(primeiro.and_time(Default::default())).push(" AND vigia_erro_id IN (");
    em_lista(&mut q, &erros.iter().map(|e| e.id).collect::<Vec<_>>());
    q.push(") ORDER BY hora");
    let onde: HashMap<Id, usize> = erros.iter().enumerate().map(|(i, e)| (e.id, i)).collect();
    for l in q.build().fetch_all(c).await? {
        let Some(e) = onde.get(&l.try_get("vigia_erro_id")?).map(|i| &mut erros[*i]) else { continue };
        let hora: NaiveDateTime = l.try_get("hora")?;
        let total: i64 = l.try_get("total")?;
        if let Some(dia) = usize::try_from((hora.date() - primeiro).num_days()).ok().and_then(|d| e.dias.get_mut(d)) {
            *dia += total;
        }
        if e.hora_mais_cheia.as_ref().is_none_or(|h| total > h.total) {
            e.hora_mais_cheia = Some(HoraCheia { total, em: instante(hora) });
        }
    }
    Ok(())
}

impl Acao {
    /// Acrescenta um padrão à lista. Repetido não duplica: vale o que já estava lá.
    async fn acrescentar(&mut self, padrao: &str, sistema: Option<Id>) -> Feito<String> {
        if eh_regex(padrao) && vigia::compilar(padrao).is_none() {
            return regra(format!("Expressão regular inválida: {padrao}"));
        }
        let ja: Option<String> =
            sqlx::query_scalar("SELECT padrao FROM vigia_ignorados WHERE padrao = ? AND sistema_id <=> ? ORDER BY id LIMIT 1")
                .bind(padrao)
                .bind(sistema)
                .fetch_optional(self.conexao())
                .await?;
        let padrao = match ja {
            Some(p) => p,
            None => {
                let quem = self.quem.clone();
                let campos = vec![("padrao", padrao.into()), ("sistema_id", sistema.into())];
                registro::inserir(self.conexao(), &quem, &IGNORADO, campos).await?;
                padrao.to_owned()
            }
        };
        self.recalcular(None).await?;
        Ok(padrao)
    }

    /// O formulário da lista. Devolve a frase para a tela.
    pub async fn ignorar(&mut self, padrao: Option<String>, sistema: Option<Id>) -> Feito<String> {
        let Some(padrao) = ate(padrao, 500, "Padrão")? else { return regra("Diga o texto ou a /regex/ a ignorar.") };
        self.existe("sistemas", sistema, "Este sistema não existe mais.").await?;
        let padrao = self.acrescentar(&padrao, sistema).await?;
        let onde = match sistema {
            Some(s) => format!("no {}", self.nome_do_sistema(s).await?),
            None => "em todos os sistemas".into(),
        };
        Ok(format!("Ignorando {} «{padrao}» {onde}.", if eh_regex(&padrao) { "a regex" } else { "o texto" }))
    }

    /// O botão da linha: o padrão do erro, só no sistema dele.
    pub async fn ignorar_erro(&mut self, id: Id) -> Feito<String> {
        let l = sqlx::query("SELECT sistema_id, padrao FROM vigia_erros WHERE id = ?")
            .bind(id)
            .fetch_optional(self.conexao())
            .await?
            .ok_or(Recusa::NaoAchou("Este erro não existe mais."))?;
        let (sistema, padrao): (Id, String) = (l.try_get("sistema_id")?, l.try_get("padrao")?);
        let padrao = vigia::literal(&padrao);
        if padrao.trim().is_empty() {
            return regra("Diga o que ignorar.");
        }
        let padrao = self.acrescentar(padrao.trim(), Some(sistema)).await?;
        let nome = self.nome_do_sistema(sistema).await?;
        Ok(format!("Ignorando «{padrao}» no {nome}. O erro continua contado, mas não abre tarefa nem avisa."))
    }

    pub async fn deixar_de_ignorar(&mut self, id: Id) -> Feito<String> {
        let l = sqlx::query("SELECT sistema_id, padrao FROM vigia_ignorados WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(self.conexao())
            .await?
            .ok_or(Recusa::NaoAchou("Esta regra não existe mais."))?;
        let tirada = Regra::nova(id, l.try_get("sistema_id")?, l.try_get("padrao")?);
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &IGNORADO, id).await?;
        self.recalcular(Some(&tirada)).await?;
        Ok(format!(
            "O vigia voltou a acompanhar «{}». Se o erro aparecer de novo, ele abre tarefa — a não ser que já exista uma em curso.",
            tirada.padrao
        ))
    }

    async fn nome_do_sistema(&mut self, id: Id) -> sqlx::Result<String> {
        sqlx::query_scalar("SELECT nome FROM sistemas WHERE id = ?").bind(id).fetch_one(self.conexao()).await
    }

    /// Acerta na hora a marca de todos os erros: sem isso, o ignorado continuaria na lista até o próximo lote.
    async fn recalcular(&mut self, tirada: Option<&Regra>) -> sqlx::Result<()> {
        let agora = self.agora;
        let c = self.conexao();
        let regras = regras(c).await?;
        for (id, calado, alvo) in alvos(c).await? {
            let deve = vigia::quem_cala(&regras, &alvo).is_some() || (calado && !tirada.is_some_and(|t| t.cala(&alvo)) && regras.iter().any(|r| r.na_duvida(&alvo)));
            if deve != calado {
                sqlx::query("UPDATE vigia_erros SET ignorado = ?, updated_at = ? WHERE id = ?")
                    .bind(deve)
                    .bind(agora)
                    .bind(id)
                    .execute(&mut *c)
                    .await?;
            }
        }
        Ok(())
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn as_partes_se_separam_so_na_linha_de_tracos() {
        assert_eq!(partes("um\n---\n\ndois --- três\n----\n---\n  \n"), ["um", "dois --- três\n----"]);
        assert_eq!(partes("só uma"), ["só uma"]);
        assert!(partes("\n---\n").is_empty());
    }

    #[test]
    fn filtro_desconhecido_vale_como_nenhum() {
        let r = |s: &str, a: &str, t: &str| Recorte { sistema: s.into(), ambiente: a.into(), situacao: t.into(), ..Default::default() };
        assert_eq!((r("0", "x", "").sistema(), r("abc", "", "").sistema(), r("7", "", "").sistema()), (None, None, Some(7)));
        assert_eq!((r("", "x", "").ambiente(), r("", "staging", "").ambiente()), (None, Some("staging")));
        assert_eq!((r("", "", "").ignorados(), r("", "", "ignorados").ignorados(), r("", "", "todos").ignorados()), (Some(false), Some(true), None));
    }
}
