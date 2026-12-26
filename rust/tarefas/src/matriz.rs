//! A conversa com os sistemas da Alfa, pelo contrato `/api/matriz/v1`. Espelha `ContratoMatriz`.
//! Só escreve quando alguém manda: liberar uma licença, criar o cliente ou a revenda do outro lado.

use std::path::Path;
use std::time::Duration;

use reqwest::header::{ACCEPT, CONTENT_TYPE};
use serde_json::Value;
use sqlx::{MySqlConnection, Row};

use crate::acoes::{Erro, Feito, regra};
use crate::banco::texto;
use crate::certificados;
use crate::dominio::Id;
use crate::sessao::Chaveiro;

const VERSAO: &str = "1.0";
const PACIENCIA: Duration = Duration::from_secs(30);

/// Um sistema com quem a Matriz fala. O token vem cifrado do banco e só é aberto na hora de usar.
pub struct Sistema {
    pub id: Id,
    pub nome: String,
    base: Option<String>,
    token: Option<String>,
    capacidades: Vec<String>,
}

impl Sistema {
    pub fn suporta(&self, capacidade: &str) -> bool {
        self.capacidades.iter().any(|c| c == capacidade)
    }

    fn da_linha(l: &sqlx::mysql::MySqlRow) -> sqlx::Result<Self> {
        Ok(Sistema {
            id: l.try_get("id")?,
            nome: l.try_get("nome")?,
            base: texto(l, "base_url")?,
            token: texto(l, "token")?,
            capacidades: capacidades(texto(l, "capacidades")?),
        })
    }

    pub async fn achar(c: &mut MySqlConnection, id: Id) -> Feito<Self> {
        let l = sqlx::query(
            "SELECT id, nome, base_url, token, CAST(capacidades AS CHAR) AS capacidades FROM sistemas WHERE id = ?",
        )
        .bind(id)
        .fetch_optional(c)
        .await?
        .ok_or(Erro::NaoAchou("Este sistema não existe mais."))?;
        Ok(Self::da_linha(&l)?)
    }

    /// Os que fazem isto, na ordem em que foram cadastrados.
    pub async fn com(c: &mut MySqlConnection, capacidade: &str) -> sqlx::Result<Vec<Self>> {
        sqlx::query(
            "SELECT id, nome, base_url, token, CAST(capacidades AS CHAR) AS capacidades FROM sistemas
              WHERE JSON_CONTAINS(capacidades, JSON_QUOTE(?)) ORDER BY id",
        )
        .bind(capacidade)
        .fetch_all(c)
        .await?
        .iter()
        .map(Self::da_linha)
        .collect()
    }
}

pub fn capacidades(json: Option<String>) -> Vec<String> {
    json.and_then(|j| serde_json::from_str(&j).ok()).unwrap_or_default()
}

pub struct Contrato {
    http: reqwest::Client,
}

impl Contrato {
    /// `da_casa` é a pasta dos certificados internos; ver `certificados`.
    pub fn novo(da_casa: Option<&Path>) -> Result<Self, String> {
        let http = reqwest::Client::builder()
            .use_preconfigured_tls(certificados::tls(da_casa)?)
            .connect_timeout(Duration::from_secs(8))
            .timeout(PACIENCIA)
            // Um desvio levaria a chave para outro endereço.
            .redirect(reqwest::redirect::Policy::none())
            .no_proxy()
            .build()
            .map_err(|e| e.to_string())?;
        Ok(Contrato { http })
    }

    /// Manda e devolve os `dados` da resposta. Nunca repete sozinho: renovar duas vezes são duas renovações.
    pub async fn enviar(&self, chaveiro: &Chaveiro, s: &Sistema, caminho: &str, corpo: &Value) -> Feito<Value> {
        let (Some(base), Some(cifrado)) = (&s.base, &s.token) else {
            return regra("Sistema sem endereço ou sem chave configurada.");
        };
        let Some(token) = chaveiro.decifrar(cifrado) else {
            eprintln!("contrato: a chave do {} não abre com o APP_KEY", s.nome);
            return regra(format!("Não consegui ler a chave do {}. Grave a chave dele de novo no cadastro do sistema.", s.nome));
        };
        let url = format!("{}/api/matriz/v1{caminho}", base.trim_end_matches('/'));
        let resposta = self
            .http
            .post(url)
            .header("X-Matriz-Key", token)
            .header(ACCEPT, "application/json")
            .header(CONTENT_TYPE, "application/json")
            .body(corpo.to_string())
            .send()
            .await;
        // Sem o endereço no registro: ele não diz nada a mais, e a mensagem sai em log.
        let falhou = |e: reqwest::Error| {
            eprintln!("contrato: {}: {}", s.nome, e.without_url());
        };
        let resposta = match resposta {
            Ok(r) => r,
            Err(e) if e.is_connect() || e.is_builder() => {
                falhou(e);
                return regra(format!("Não consegui falar com o {}. Nada foi mudado; tente de novo.", s.nome));
            }
            Err(e) => {
                falhou(e);
                return sem_resposta(s);
            }
        };
        let status = resposta.status();
        let texto = match resposta.text().await {
            Ok(t) => t,
            Err(e) => {
                falhou(e);
                return sem_resposta(s);
            }
        };
        let envelope: Value = serde_json::from_str(&texto).unwrap_or(Value::Null);
        if !status.is_success() {
            return regra(match envelope["erro"]["mensagem"].as_str() {
                Some(m) if !m.is_empty() => format!("{} recusou: {m}", s.nome),
                _ => format!("{} respondeu {}.", s.nome, status.as_u16()),
            });
        }
        if envelope["contrato"] != VERSAO {
            return regra(format!("{} respondeu com contrato incompatível.", s.nome));
        }
        Ok(envelope["dados"].clone())
    }
}

/// O pedido saiu e a resposta não voltou: pode ter valido do outro lado.
fn sem_resposta<T>(s: &Sistema) -> Feito<T> {
    regra(format!("O {} não respondeu a tempo. Confira lá se valeu antes de tentar de novo.", s.nome))
}

/// O número que o outro lado deu ao cadastro: vem como texto ou como número.
pub fn numero_de_la(s: &Sistema, dados: &Value) -> Feito<String> {
    match &dados["id_externo"] {
        Value::String(t) if !t.is_empty() => Ok(t.clone()),
        Value::Number(n) => Ok(n.to_string()),
        _ => regra(format!("O {} aceitou, mas não disse o número do cadastro. Confira lá antes de tentar de novo.", s.nome)),
    }
}

/// O número deste cadastro no outro sistema, se ele já existe lá.
pub async fn ancora(c: &mut MySqlConnection, classe: &str, id: Id, sistema: Id) -> sqlx::Result<Option<String>> {
    sqlx::query_scalar("SELECT id_externo FROM origens_externas WHERE entidade_type = ? AND entidade_id = ? AND sistema_id = ? LIMIT 1")
        .bind(classe)
        .bind(id)
        .bind(sistema)
        .fetch_optional(c)
        .await
}
