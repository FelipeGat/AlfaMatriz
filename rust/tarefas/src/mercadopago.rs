//! O Mercado Pago, só o que o boleto da revenda usa: emitir e consultar. Espelha `MercadoPago` do PHP.
//! A credencial vem do `.env` do AlfaMatriz e não sai daqui: nem em registro, nem em erro, nem na tela.

use std::time::Duration;

use reqwest::RequestBuilder;
use reqwest::header::{ACCEPT, CONTENT_TYPE};
use serde_json::Value;

use crate::certificados;

const ENDERECO: &str = "https://api.mercadopago.com";

pub struct MercadoPago {
    http: reqwest::Client,
    base: String,
    credencial: Option<String>,
    /// Cada pedido prende uma conexão do banco enquanto espera a resposta: três por vez não param o resto do sistema.
    pub vez: tokio::sync::Semaphore,
}

impl MercadoPago {
    /// `MERCADOPAGO_URL` só existe nos testes, que falam com um de mentira.
    pub fn do_ambiente(ler: impl Fn(&str) -> Option<String>) -> Result<Self, String> {
        let http = reqwest::Client::builder()
            .use_preconfigured_tls(certificados::tls(None)?)
            .connect_timeout(Duration::from_secs(10))
            // Um desvio levaria a credencial para outro endereço.
            .redirect(reqwest::redirect::Policy::none())
            .no_proxy()
            .build()
            .map_err(|e| e.to_string())?;
        Ok(MercadoPago {
            http,
            base: ler("MERCADOPAGO_URL").unwrap_or_else(|| ENDERECO.into()).trim_end_matches('/').to_owned(),
            credencial: ler("MERCADOPAGO_ACCESS_TOKEN").map(|t| t.trim().to_owned()).filter(|t| !t.is_empty()),
            vez: tokio::sync::Semaphore::new(3),
        })
    }

    pub fn configurado(&self) -> bool {
        self.credencial.is_some()
    }

    /// Com a mesma `chave`, o Mercado Pago devolve o boleto que já fez em vez de fazer outro.
    pub(crate) async fn emitir(&self, corpo: &Value, chave: &str) -> Result<Value, String> {
        let pedido = self.http.post(format!("{}/v1/payments", self.base)).header("X-Idempotency-Key", chave).header(CONTENT_TYPE, "application/json").body(corpo.to_string());
        let p = self.mandar(pedido, 30).await?;
        if numero(&p).is_none() {
            return Err("O Mercado Pago respondeu sem o número do boleto.".into());
        }
        Ok(p)
    }

    pub(crate) async fn consultar(&self, pagamento: &str) -> Result<Value, String> {
        // O número vem do banco: só letra, número e traço entram no endereço.
        if pagamento.is_empty() || !pagamento.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-') {
            return Err("O número deste boleto está torto.".into());
        }
        self.mandar(self.http.get(format!("{}/v1/payments/{pagamento}", self.base)), 15).await
    }

    async fn mandar(&self, pedido: RequestBuilder, segundos: u64) -> Result<Value, String> {
        let Some(credencial) = &self.credencial else { return Err("O Mercado Pago não está configurado no servidor.".into()) };
        let calado = |e: reqwest::Error| {
            eprintln!("mercado pago: {}", e.without_url());
            "O Mercado Pago não respondeu.".to_owned()
        };
        let r = pedido.bearer_auth(credencial).header(ACCEPT, "application/json").timeout(Duration::from_secs(segundos)).send().await.map_err(calado)?;
        let status = r.status();
        let corpo: Value = serde_json::from_str(&r.text().await.map_err(calado)?).unwrap_or(Value::Null);
        if status.is_success() && corpo.is_object() {
            return Ok(corpo);
        }
        eprintln!("mercado pago: respondeu {}", status.as_u16());
        if status.as_u16() == 401 {
            return Err("O Mercado Pago recusou a credencial do servidor.".into());
        }
        let causa = corpo["cause"].as_array().and_then(|c| c.iter().find_map(|x| x["description"].as_str().filter(|t| !t.is_empty())));
        let motivo = causa.or(corpo["message"].as_str().filter(|t| !t.is_empty())).map_or_else(|| format!("erro {}", status.as_u16()), sem_marcas);
        Err(format!("O Mercado Pago recusou: {}", crate::registro::encurtar(&motivo, 160)))
    }
}

/// O número do pagamento vem como número ou como texto.
pub(crate) fn numero(p: &Value) -> Option<String> {
    match &p["id"] {
        Value::Number(n) => Some(n.to_string()),
        Value::String(t) if !t.is_empty() => Some(t.clone()),
        _ => None,
    }
}

fn sem_marcas(t: &str) -> String {
    let mut dentro = false;
    let limpo: String = t
        .chars()
        .filter(|&c| {
            let fica = !dentro && c != '<';
            dentro = if c == '<' { true } else { dentro && c != '>' };
            fica
        })
        .collect();
    limpo.split_whitespace().collect::<Vec<_>>().join(" ")
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_motivo_sai_sem_marcas() {
        assert_eq!(sem_marcas("<b>CNPJ</b>  inválido\n<br>"), "CNPJ inválido");
    }

    #[tokio::test]
    async fn sem_credencial_nem_pergunta() {
        let mp = MercadoPago::do_ambiente(|n| (n == "MERCADOPAGO_ACCESS_TOKEN").then(|| "  ".into())).unwrap();
        assert!(!mp.configurado());
        assert!(mp.consultar("1").await.unwrap_err().contains("não está configurado"));
        assert!(mp.consultar("../x").await.is_err());
    }
}
