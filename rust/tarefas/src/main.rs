use std::net::SocketAddr;
use std::path::{Path, PathBuf};
use std::sync::Arc;

use sqlx::mysql::MySqlConnectOptions;
use tarefas::acoes::Casa;
use tarefas::ao_vivo::{Publicador, vigiar};
use tarefas::banco::Banco;
use tarefas::demo::Demo;
use tarefas::matriz::Contrato;
use tarefas::mercadopago::MercadoPago;
use tarefas::monitor::Api;
use tarefas::servidor::{Estado, Fonte, rotas};
use tarefas::sessao::Chaveiro;

/// As variáveis têm os nomes do `.env` do AlfaMatriz de propósito: o serviço lê o mesmo
/// arquivo, e uma senha trocada lá vale aqui também.
fn ler(nome: &str) -> Option<String> {
    std::env::var(nome).ok().filter(|v| !v.trim().is_empty())
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    let porta: u16 = ler("QUADRO_PORTA").map(|p| p.parse()).transpose()?.unwrap_or(8140);
    let endereco = ler("QUADRO_ENDERECO").unwrap_or_else(|| "127.0.0.1".into());

    let estado = if ler("QUADRO_DEMO").is_some() || ler("DB_DATABASE").is_none() {
        let agora = chrono::Utc::now().timestamp();
        let demo = Demo::novo(agora, ler("QUADRO_PIOR_CASO").is_some());
        let publicador = Arc::new(Publicador::novo(demo.quadro(agora)));
        Estado { publicador, fonte: Fonte::Demo(Arc::new(demo)) }
    } else {
        let chaveiro = Chaveiro::do_ambiente(ler)?;
        let pasta = PathBuf::from(ler("FILESYSTEM_PUBLIC_ROOT").ok_or("Falta FILESYSTEM_PUBLIC_ROOT, a pasta dos anexos.")?);
        let mut opcoes = MySqlConnectOptions::new()
            .host(&ler("DB_HOST").unwrap_or_else(|| "127.0.0.1".into()))
            .port(ler("DB_PORT").map(|p| p.parse()).transpose()?.unwrap_or(3306))
            .database(&ler("DB_DATABASE").unwrap_or_default())
            .username(&ler("DB_USERNAME").unwrap_or_default());
        if let Some(senha) = ler("DB_PASSWORD") {
            opcoes = opcoes.password(&senha);
        }
        let banco = Banco::ligar(opcoes).await?.com_pasta(&pasta);
        let publicador = Arc::new(Publicador::novo(banco.quadro().await?));
        tokio::spawn(vigiar(banco.clone(), publicador.clone()));
        let monitor = Arc::new(Api::do_ambiente(ler)?);
        let casa = Casa { url: chaveiro.url.clone(), pasta };
        let contrato = Arc::new(Contrato::novo(ler("QUADRO_CERTIFICADOS").as_deref().map(Path::new))?);
        let mp = Arc::new(MercadoPago::do_ambiente(ler)?);
        Estado { publicador, fonte: Fonte::Banco { mp, banco, chaveiro: Arc::new(chaveiro), casa: Arc::new(casa), monitor, contrato } }
    };

    let ouvinte = tokio::net::TcpListener::bind((endereco.as_str(), porta)).await?;
    println!("quadro no ar em http://{}", ouvinte.local_addr()?);
    axum::serve(ouvinte, rotas(estado).into_make_service_with_connect_info::<SocketAddr>())
        .with_graceful_shutdown(async {
            tokio::signal::ctrl_c().await.ok();
        })
        .await?;
    Ok(())
}
