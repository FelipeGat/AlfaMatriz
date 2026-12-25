use std::sync::Arc;

use axum::body::Body;
use axum::http::{Request, StatusCode};
use http_body_util::BodyExt;
use serde_json::Value;
use tarefas::ao_vivo::Publicador;
use tarefas::demo::Demo;
use tarefas::servidor::{Estado, Fonte, rotas};
use tower::ServiceExt;

fn app() -> axum::Router {
    // A hora de verdade: a simulação usa o relógio, e uma demonstração nascida em outra data mudaria inteira.
    let agora = chrono::Utc::now().timestamp();
    let demo = Demo::novo(agora, false);
    let publicador = Arc::new(Publicador::novo(demo.quadro(agora)));
    rotas(Estado { publicador, fonte: Fonte::Demo(Arc::new(demo)) })
}

async fn json(app: &axum::Router, uri: &str) -> Value {
    let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
    assert_eq!(r.status(), StatusCode::OK, "{uri}");
    serde_json::from_slice(&r.into_body().collect().await.unwrap().to_bytes()).unwrap()
}

async fn proximo(corpo: &mut Body) -> String {
    let espera = std::time::Duration::from_secs(2);
    let quadro = tokio::time::timeout(espera, corpo.frame()).await.expect("nada chegou").unwrap().unwrap();
    String::from_utf8(quadro.into_data().unwrap().to_vec()).unwrap()
}

#[tokio::test]
async fn quem_ja_tem_o_quadro_recebe_so_a_diferenca() {
    let app = app();
    let versao = json(&app, "/api/quadro").await["versao"].as_str().unwrap().to_owned();
    let r = app
        .clone()
        .oneshot(Request::get(format!("/api/quadro/ao-vivo?desde={versao}")).body(Body::empty()).unwrap())
        .await
        .unwrap();
    let mut corpo = r.into_body();
    // A primeira leitura liga a escuta; a tela já tem essa versão, então nada vem.
    let nada = tokio::time::timeout(std::time::Duration::from_millis(200), corpo.frame()).await;
    assert!(nada.is_err(), "mandou o que a tela já tinha");

    let sim = app.clone().oneshot(Request::post("/demo/simular").body(Body::empty()).unwrap()).await.unwrap();
    assert_eq!(sim.status(), StatusCode::OK);

    let evento = proximo(&mut corpo).await;
    assert!(evento.contains("event: mudou"), "{evento}");
    let dados = evento.lines().find_map(|l| l.strip_prefix("data: ")).expect("sem dados");
    let mudanca: Value = serde_json::from_str(dados).unwrap();
    let mexidas = mudanca["tarefas"].as_array().unwrap().len() + mudanca["sairam"].as_array().unwrap().len();
    assert_eq!(mexidas, 1, "mandou mais que a tarefa que mudou: {evento}");
}

#[tokio::test]
async fn quem_volta_com_versao_velha_recebe_o_quadro_inteiro() {
    let r = app()
        .oneshot(
            Request::get("/api/quadro/ao-vivo?desde=x").header("last-event-id", "velha").body(Body::empty()).unwrap(),
        )
        .await
        .unwrap();
    let evento = proximo(&mut r.into_body()).await;
    assert!(evento.contains("event: quadro") && evento.contains("\"etapas\""));
}

#[tokio::test]
async fn detalhe_busca_e_enderecos_que_nao_existem() {
    let app = app();
    let q = json(&app, "/api/quadro").await;
    let id = q["tarefas"][0]["id"].as_u64().unwrap();
    assert!(json(&app, &format!("/api/tarefas/{id}")).await["eventos"].is_array());
    assert_eq!(json(&app, "/api/busca?q=").await, Value::Array(vec![]));

    for uri in ["/api/tarefas/1", "/api/nada", "/assets/nada.js"] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status(), StatusCode::NOT_FOUND, "{uri}");
    }
}

#[tokio::test]
async fn a_agenda_da_demonstracao() {
    let app = app();
    let hoje = chrono::Utc::now().with_timezone(&chrono_tz::America::Sao_Paulo).date_naive();
    let (de, ate) = (hoje - chrono::Days::new(7), hoje + chrono::Days::new(7));
    let a = json(&app, &format!("/api/agenda?de={de}&ate={ate}")).await;
    assert!(a["compromissos"].as_array().unwrap().len() > 8 && a["equipe"].as_array().unwrap().len() == 6);
    for (uri, status) in [("/api/agenda/porta", 204), ("/api/agenda", 400), ("/agenda", 200)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}
