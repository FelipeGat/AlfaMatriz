//! A Agenda do time: compromissos e, ao lado deles, os prazos das tarefas.
//!
//! Os prazos já estão no quadro que a tela tem ao vivo; daqui saem só os compromissos. As duas
//! fontes não se misturam: prazo é "precisa estar pronto", compromisso é "as pessoas se encontram".
//! Espelha `AgendaService` e `CompromissoController`.

use chrono::{Datelike, NaiveDate, NaiveDateTime, NaiveTime, TimeDelta};
use serde::{Deserialize, Serialize};
use sqlx::mysql::MySqlRow;
use sqlx::{MySql, MySqlConnection, QueryBuilder, Row};

use crate::acoes::{Acao, Aviso, Erro, Feito, ate, dia, limpo, regra};
use crate::banco::{Banco, texto};
use crate::dominio::Id;
use crate::registro::{self, Campos, Valor};
use crate::sessao::Quem;

/// As cores e os nomes moram na tela; aqui só o que o banco aceita.
const CATEGORIAS: [&str; 6] = ["interna", "cliente", "desenvolvimento", "deploy", "externo", "foco"];

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Compromisso {
    pub id: Id,
    pub titulo: String,
    pub descricao: Option<String>,
    pub categoria: String,
    pub data: NaiveDate,
    pub hora: String,
    pub data_fim: NaiveDate,
    pub hora_fim: String,
    /// O término foi calculado pela duração, e não digitado.
    pub duracao_modo: bool,
    pub duracao_horas: Option<f64>,
    pub tarefa: Option<Id>,
    pub sistema: Option<Id>,
    /// Em ordem de nome.
    pub pessoas: Vec<Id>,
    pub criado_por: Id,
}

#[derive(Debug, Default, Serialize)]
pub struct Faixa {
    /// Muda quando qualquer compromisso muda. A tela relê quando a que ela tem não é a de agora.
    pub marca: String,
    pub compromissos: Vec<Compromisso>,
    /// As tarefas que têm alguma reunião marcada, em qualquer data.
    pub com_reuniao: Vec<Id>,
    /// Quem pode ser chamado: contas ativas que veem a Agenda.
    pub equipe: Vec<Id>,
}

const COLUNAS: &str = "SELECT c.id, c.titulo, c.descricao, c.categoria, c.data, TIME_FORMAT(c.hora, '%H:%i') AS hora,
        c.data_fim, TIME_FORMAT(c.hora_fim, '%H:%i') AS hora_fim, c.duracao_modo,
        CAST(c.duracao_horas AS CHAR) AS duracao_horas, c.tarefa_id, c.sistema_id, c.criado_por_id,
        (SELECT GROUP_CONCAT(u.id ORDER BY u.name, u.id)
           FROM compromisso_participantes p JOIN users u ON u.id = p.user_id AND u.deleted_at IS NULL
          WHERE p.compromisso_id = c.id) AS pessoas
   FROM compromissos c ";

fn da_linha(l: &MySqlRow) -> sqlx::Result<Compromisso> {
    Ok(Compromisso {
        id: l.try_get("id")?,
        titulo: l.try_get("titulo")?,
        descricao: texto(l, "descricao")?,
        categoria: l.try_get("categoria")?,
        data: l.try_get("data")?,
        hora: l.try_get("hora")?,
        data_fim: l.try_get("data_fim")?,
        hora_fim: l.try_get("hora_fim")?,
        duracao_modo: l.try_get("duracao_modo")?,
        duracao_horas: texto(l, "duracao_horas")?.and_then(|h| h.parse().ok()),
        tarefa: l.try_get("tarefa_id")?,
        sistema: l.try_get("sistema_id")?,
        pessoas: texto(l, "pessoas")?.unwrap_or_default().split(',').filter_map(|p| p.parse().ok()).collect(),
        criado_por: l.try_get("criado_por_id")?,
    })
}

impl Banco {
    /// Feita do conteúdo, e não das datas de gravação: as do Laravel param no segundo, e os
    /// participantes nem têm uma. A tabela é pequena, e só é lida com alguém olhando.
    pub async fn marca_da_agenda(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT(
               (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT_WS('|', id, titulo, COALESCE(descricao, ''), categoria,
                   data, hora, data_fim, hora_fim, duracao_modo, COALESCE(duracao_horas, 0), COALESCE(tarefa_id, 0),
                   COALESCE(sistema_id, 0), criado_por_id))), 0)) FROM compromissos), '-',
               (SELECT CONCAT(COUNT(*), '-', COALESCE(SUM(CRC32(CONCAT(compromisso_id, '|', user_id))), 0))
                  FROM compromisso_participantes))",
        )
        .fetch_one(self.pool())
        .await
    }

    /// Os compromissos que tocam a faixa, inclusive os de vários dias que só passam por ela.
    pub async fn agenda(&self, de: NaiveDate, ate: NaiveDate) -> sqlx::Result<Faixa> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_da_agenda().await?;
        let mut q = QueryBuilder::<MySql>::new(COLUNAS);
        q.push("WHERE c.data <= ").push_bind(ate).push(" AND c.data_fim >= ").push_bind(de);
        q.push(" ORDER BY c.data, c.hora, c.id");
        let compromissos =
            q.build().fetch_all(self.pool()).await?.iter().map(da_linha).collect::<sqlx::Result<_>>()?;
        let com_reuniao =
            sqlx::query_scalar("SELECT DISTINCT tarefa_id FROM compromissos WHERE tarefa_id IS NOT NULL ORDER BY tarefa_id")
                .fetch_all(self.pool())
                .await?;
        let equipe = sqlx::query_scalar(
            "SELECT u.id FROM users u
              WHERE u.ativo = 1 AND u.deleted_at IS NULL AND EXISTS (
                    SELECT 1 FROM perfil_user pu
                      JOIN perfil_permissao pp ON pp.perfil_id = pu.perfil_id AND pp.ler = 1
                      JOIN permissoes p ON p.id = pp.permissao_id AND p.recurso = 'agenda'
                     WHERE pu.user_id = u.id)
              ORDER BY u.name, u.id",
        )
        .fetch_all(self.pool())
        .await?;
        Ok(Faixa { marca, compromissos, com_reuniao, equipe })
    }
}

/// Os próximos de um sistema: os dele e os das tarefas dele.
pub async fn do_sistema(c: &mut MySqlConnection, sistema: Id, hoje: NaiveDate) -> sqlx::Result<Vec<Compromisso>> {
    let mut q = QueryBuilder::<MySql>::new(COLUNAS);
    q.push("WHERE c.data_fim >= ").push_bind(hoje).push(" AND (c.sistema_id = ").push_bind(sistema);
    q.push(" OR c.tarefa_id IN (SELECT t.id FROM tarefas t WHERE t.deleted_at IS NULL AND t.sistema_id = ").push_bind(sistema);
    q.push(")) ORDER BY c.data, c.hora, c.id LIMIT 5");
    q.build().fetch_all(c).await?.iter().map(da_linha).collect()
}

/// As reuniões ligadas a uma tarefa, de qualquer data.
pub async fn reunioes(c: &mut MySqlConnection, tarefa: Id) -> sqlx::Result<Vec<Compromisso>> {
    let mut q = QueryBuilder::<MySql>::new(COLUNAS);
    q.push("WHERE c.tarefa_id = ").push_bind(tarefa).push(" ORDER BY c.data, c.hora, c.id");
    q.build().fetch_all(c).await?.iter().map(da_linha).collect()
}

/// O que a janela do compromisso manda. A edição manda tudo, como a criação.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Marcacao {
    titulo: Option<String>,
    descricao: Option<String>,
    categoria: Option<String>,
    data: Option<String>,
    hora: Option<String>,
    duracao_modo: Option<bool>,
    duracao_horas: Option<f64>,
    data_fim: Option<String>,
    hora_fim: Option<String>,
    tarefa: Option<Id>,
    sistema: Option<Id>,
    pessoas: Vec<Id>,
}

#[derive(Debug, Clone, PartialEq)]
struct Intervalo {
    inicio: NaiveDateTime,
    fim: NaiveDateTime,
    /// Só quando o término saiu da duração.
    horas: Option<f64>,
}

impl Intervalo {
    /// "24/12 · 09:00–10:00"
    fn por_extenso(&self, junta: &str) -> String {
        format!("{}{junta}{}–{}", self.inicio.format("%d/%m"), self.inicio.format("%H:%M"), self.fim.format("%H:%M"))
    }
}

fn horario(texto: Option<String>, falta: &str) -> Feito<Option<NaiveTime>> {
    match limpo(texto) {
        None => Ok(None),
        Some(t) => match NaiveTime::parse_from_str(&t, "%H:%M") {
            Ok(h) => Ok(Some(h)),
            Err(_) => regra(falta),
        },
    }
}

impl Marcacao {
    fn intervalo(&self) -> Feito<Intervalo> {
        let Some(data) = dia(self.data.clone(), "Início")? else { return regra("Escolha o dia do compromisso.") };
        let Some(hora) = horario(self.hora.clone(), "Escolha a hora de início.")? else {
            return regra("Escolha a hora de início.");
        };
        // O campo de data aceita um ano pela metade ("0202") enquanto a pessoa digita.
        if !(2000..=2100).contains(&data.year()) {
            return regra("Confira o ano da data de início.");
        }
        let inicio = data.and_time(hora);
        if self.duracao_modo.unwrap_or(true) {
            let horas = self.duracao_horas.unwrap_or(1.0);
            if !(0.25..=24.0).contains(&horas) {
                return regra("A duração vai de 0,25 (15 minutos) a 24 horas.");
            }
            let fim = inicio + TimeDelta::minutes((horas * 60.0).round() as i64);
            return Ok(Intervalo { inicio, fim, horas: Some(horas) });
        }
        let data_fim = dia(self.data_fim.clone(), "Término")?.unwrap_or(data);
        let hora_fim = horario(self.hora_fim.clone(), "Escolha a hora de término.")?.unwrap_or(hora);
        let fim = data_fim.and_time(hora_fim);
        if fim <= inicio {
            return regra("O término precisa ser depois do início.");
        }
        if data_fim.year() > 2100 {
            return regra("Confira o ano da data de término.");
        }
        Ok(Intervalo { inicio, fim, horas: None })
    }
}

/// Só quem marcou, ou quem faz triagem: senão qualquer participante remarcaria a reunião dos outros.
fn altera(quem: &Quem, criado_por: Id) -> bool {
    quem.triar || quem.id == criado_por
}

impl Acao {
    async fn conferir(&mut self, m: Marcacao) -> Feito<(Intervalo, Campos, Vec<Id>)> {
        let Some(titulo) = ate(m.titulo.clone(), 255, "Título")? else { return regra("Dê um título ao compromisso.") };
        let descricao = ate(m.descricao.clone(), 2000, "Detalhes")?;
        let categoria = limpo(m.categoria.clone()).unwrap_or_else(|| "interna".into());
        if !CATEGORIAS.contains(&categoria.as_str()) {
            return regra("Categoria desconhecida.");
        }
        let i = m.intervalo()?;
        self.existe("tarefas", m.tarefa, "Esta tarefa não existe mais.").await?;
        self.existe("sistemas", m.sistema, "Este sistema não existe mais.").await?;
        let mut pessoas = vec![];
        for p in m.pessoas {
            if !pessoas.contains(&p) {
                self.existe("users", Some(p), "Uma das pessoas não existe mais.").await?;
                pessoas.push(p);
            }
        }
        // O sistema diz onde é a janela de manutenção; nas outras categorias não quer dizer nada.
        let sistema = m.sistema.filter(|_| categoria == "deploy");
        let campos = vec![
            ("titulo", titulo.into()),
            ("descricao", descricao.into()),
            ("categoria", categoria.into()),
            ("data", i.inicio.date().into()),
            ("hora", i.inicio.format("%H:%M:%S").to_string().into()),
            ("data_fim", i.fim.date().into()),
            ("hora_fim", i.fim.format("%H:%M:%S").to_string().into()),
            ("duracao_modo", i.horas.is_some().into()),
            ("duracao_horas", i.horas.map(|h| h.to_string()).into()),
            ("tarefa_id", m.tarefa.into()),
            ("sistema_id", sistema.into()),
        ];
        Ok((i, campos, pessoas))
    }

    async fn por_pessoas(&mut self, id: Id, data: NaiveDate, pessoas: &[Id]) -> sqlx::Result<()> {
        let c = self.conexao();
        let estavam: Vec<Id> = sqlx::query_scalar("SELECT user_id FROM compromisso_participantes WHERE compromisso_id = ?")
            .bind(id)
            .fetch_all(&mut *c)
            .await?;
        for p in estavam.iter().filter(|p| !pessoas.contains(p)) {
            sqlx::query("DELETE FROM compromisso_participantes WHERE compromisso_id = ? AND user_id = ?")
                .bind(id)
                .bind(p)
                .execute(&mut *c)
                .await?;
        }
        // A data se repete aqui: é por ela que o AlfaMatriz procura a carga de cada pessoa.
        for p in pessoas {
            let sql = if estavam.contains(p) {
                "UPDATE compromisso_participantes SET data = ? WHERE compromisso_id = ? AND user_id = ?"
            } else {
                "INSERT INTO compromisso_participantes (data, compromisso_id, user_id) VALUES (?, ?, ?)"
            };
            sqlx::query(sql).bind(data).bind(id).bind(p).execute(&mut *c).await?;
        }
        Ok(())
    }

    async fn avisar_quem_vai(&mut self, id: Id, verbo: &str) -> sqlx::Result<()> {
        let l = sqlx::query(
            "SELECT titulo, tarefa_id, data, hora, data_fim, hora_fim FROM compromissos WHERE id = ?",
        )
        .bind(id)
        .fetch_one(self.conexao())
        .await?;
        let quando = |d: &str, h: &str| -> sqlx::Result<NaiveDateTime> {
            Ok(l.try_get::<NaiveDate, _>(d)?.and_time(l.try_get::<NaiveTime, _>(h)?))
        };
        let i = Intervalo { inicio: quando("data", "hora")?, fim: quando("data_fim", "hora_fim")?, horas: None };
        let titulo = format!("Alguém {verbo} \"{}\"", l.try_get::<String, _>("titulo")?);
        let aviso = Aviso::da_agenda(titulo, i.inicio.date(), l.try_get("tarefa_id")?).meta(i.por_extenso(" · "));
        let pessoas: Vec<Id> = sqlx::query_scalar(
            "SELECT u.id FROM compromisso_participantes p JOIN users u ON u.id = p.user_id AND u.deleted_at IS NULL
              WHERE p.compromisso_id = ? ORDER BY u.name, u.id",
        )
        .bind(id)
        .fetch_all(self.conexao())
        .await?;
        for p in pessoas {
            self.avisar(Some(p), &aviso).await?;
        }
        Ok(())
    }

    /// Devolve o número e "24/12, 09:00–10:00".
    pub async fn marcar(&mut self, m: Marcacao) -> Feito<(Id, String)> {
        let (i, mut campos, pessoas) = self.conferir(m).await?;
        campos.push(("criado_por_id", self.quem.id.into()));
        let id = registro::inserir_sem_auditoria(self.conexao(), "compromissos", campos).await?;
        self.por_pessoas(id, i.inicio.date(), &pessoas).await?;
        self.avisar_quem_vai(id, "marcou").await?;
        Ok((id, i.por_extenso(", ")))
    }

    /// Tranca o compromisso e confere quem pode mexer. Devolve quando ele começava.
    async fn meu_compromisso(&mut self, id: Id, verbo: &str) -> Feito<NaiveDateTime> {
        let l = sqlx::query("SELECT criado_por_id, data, hora FROM compromissos WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(self.conexao())
            .await?
            .ok_or(Erro::NaoAchou("Este compromisso não existe mais."))?;
        if !altera(&self.quem, l.try_get("criado_por_id")?) {
            return Err(Erro::Proibido(format!("Só quem marcou este compromisso — ou quem faz triagem — pode {verbo}.")));
        }
        Ok(l.try_get::<NaiveDate, _>("data")?.and_time(l.try_get("hora")?))
    }

    pub async fn remarcar(&mut self, id: Id, m: Marcacao) -> Feito<()> {
        let antes = self.meu_compromisso(id, "alterá-lo").await?;
        let (i, mut campos, pessoas) = self.conferir(m).await?;
        // Mudou de hora: o lembrete de meia hora antes vale de novo.
        if i.inicio != antes {
            campos.push(("lembrete_enviado_em", Valor::Nulo));
        }
        registro::regravar(self.conexao(), "compromissos", id, campos).await?;
        self.por_pessoas(id, i.inicio.date(), &pessoas).await?;
        self.avisar_quem_vai(id, "remarcou").await?;
        Ok(())
    }

    pub async fn desmarcar(&mut self, id: Id) -> Feito<()> {
        self.meu_compromisso(id, "desmarcá-lo").await?;
        // Antes de apagar: depois não há mais a quem avisar.
        self.avisar_quem_vai(id, "desmarcou").await?;
        sqlx::query("DELETE FROM compromissos WHERE id = ?").bind(id).execute(self.conexao()).await?;
        Ok(())
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    fn m(json: serde_json::Value) -> Marcacao {
        serde_json::from_value(json).unwrap()
    }
    fn fim(json: serde_json::Value) -> Result<String, String> {
        match m(json).intervalo() {
            Ok(i) => Ok(i.fim.format("%d %H:%M").to_string()),
            Err(Erro::Regra(f)) => Err(f),
            Err(_) => unreachable!(),
        }
    }

    #[test]
    fn a_duracao_calcula_o_termino_e_atravessa_a_meia_noite() {
        let com = |h: f64| serde_json::json!({"data": "2027-01-05", "hora": "23:00", "duracao_horas": h});
        assert_eq!(fim(com(0.25)).unwrap(), "05 23:15");
        assert_eq!(fim(com(1.5)).unwrap(), "06 00:30");
        assert_eq!(fim(com(24.0)).unwrap(), "06 23:00");
        assert!(fim(com(0.2)).unwrap_err().contains("0,25"));
        assert!(fim(com(24.5)).is_err());
        assert_eq!(fim(serde_json::json!({"data": "2027-01-05", "hora": "09:00"})).unwrap(), "05 10:00");
    }

    #[test]
    fn no_horario_livre_o_termino_vem_depois_do_inicio() {
        let livre = |d: &str, h: &str| {
            serde_json::json!({"data": "2027-01-05", "hora": "09:00", "duracao_modo": false, "data_fim": d, "hora_fim": h})
        };
        assert_eq!(fim(livre("2027-01-07", "08:00")).unwrap(), "07 08:00");
        assert_eq!(fim(livre("", "11:00")).unwrap(), "05 11:00");
        for (d, h) in [("2027-01-05", "09:00"), ("2027-01-04", "12:00"), ("", "")] {
            assert_eq!(fim(livre(d, h)).unwrap_err(), "O término precisa ser depois do início.", "{d} {h}");
        }
    }

    #[test]
    fn data_e_hora_pela_metade_nao_passam() {
        for (d, h) in [("", "09:00"), ("2027-13-01", "09:00"), ("0202-01-05", "09:00"), ("2027-01-05", ""), ("2027-01-05", "25:00")] {
            assert!(fim(serde_json::json!({"data": d, "hora": h})).is_err(), "{d} {h}");
        }
    }
}
