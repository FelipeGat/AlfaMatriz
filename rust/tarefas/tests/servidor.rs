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

#[tokio::test]
async fn o_monitor_da_demonstracao() {
    let app = app();
    let geral = json(&app, "/api/monitor/geral").await;
    assert_eq!(geral["visao"]["dados"]["servidores"].as_array().unwrap().len(), 5);
    assert!(geral["hostinger"]["dados"]["assinaturas"].is_array());
    let slug = geral["visao"]["dados"]["servidores"][0]["slug"].as_str().unwrap();
    assert!(json(&app, &format!("/api/monitor/servidores/{slug}")).await["dados"]["serie_1h"]["pontos"].is_array());
    let acesso = json(&app, "/api/monitor/acesso?fonte=AlfaGym").await;
    assert_eq!(acesso["dados"]["fontes"][0]["fonte"], "AlfaGym");
    let id = &acesso["dados"]["fontes"][0]["clientes"][0]["cliente_id"];
    assert!(json(&app, &format!("/api/monitor/clientes/AlfaGym:{id}")).await["dados"]["serie_30d"].is_array());
    for tela in ["clientes", "incidentes?estado=historico&dias=30", "relatorio?janela=7d"] {
        assert!(json(&app, &format!("/api/monitor/{tela}")).await["dados"].is_object(), "{tela}");
    }
    assert!(json(&app, "/api/monitor/alertas?periodo=30").await["total"].as_i64().unwrap() > 0);
    for (nao_ha, frase) in [("servidores/nenhum", "este servidor"), ("clientes/a%2Fb", "este cliente"), ("servidores/..%2Fclientes", "este servidor")] {
        let r = app.clone().oneshot(Request::get(format!("/api/monitor/{nao_ha}")).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status(), StatusCode::NOT_FOUND, "{nao_ha}");
        let corpo = r.into_body().collect().await.unwrap().to_bytes();
        assert!(String::from_utf8_lossy(&corpo).contains(frase), "{nao_ha}");
    }
}

#[tokio::test]
async fn a_manutencao_da_demonstracao() {
    let app = app();
    let e = json(&app, "/api/manutencao/erros").await;
    let vistos = e["erros"].as_array().unwrap();
    assert!(!vistos.is_empty() && vistos.iter().all(|x| x["ignorado"] == false && x["dias"].as_array().unwrap().len() == 7));
    let calados = json(&app, "/api/manutencao/erros?situacao=ignorados&sistema=2").await;
    assert!(calados["erros"].as_array().unwrap().iter().all(|x| x["sistema"] == 2 && x["regra"].is_i64()));
    let a = json(&app, "/api/manutencao/atualizacoes?pagina=2").await;
    assert_eq!((a["pagina"].as_i64(), a["lista"].as_array().unwrap().len()), (Some(2), 15));
    assert!(!json(&app, "/api/manutencao/programadas").await.as_array().unwrap().is_empty());
    for (uri, status) in [("/api/manutencao/porta", 204), ("/manutencao", 200), ("/api/manutencao/nada", 404)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn o_funil_da_demonstracao() {
    let app = app();
    let f = json(&app, "/api/funil").await;
    let leads = f["leads"].as_array().unwrap();
    assert!(leads.len() > 40 && f["estagios"].as_array().unwrap().len() == 7);
    let com = leads.iter().find(|l| l["comentarios"].as_i64() > Some(1)).unwrap();
    let h = json(&app, &format!("/api/funil/{}", com["id"])).await;
    assert_eq!(h["comentarios"].as_array().unwrap().len() as i64, com["comentarios"].as_i64().unwrap());
    // A demonstração não grava: diz isso em vez de fingir.
    let r = app.oneshot(Request::delete(format!("/api/funil/{}", com["id"])).body(Body::empty()).unwrap()).await.unwrap();
    assert!(r.status().is_client_error(), "{}", r.status());
}

#[tokio::test]
async fn a_carteira_da_demonstracao() {
    let app = app();
    let d = json(&app, "/api/carteira").await;
    let clientes = d["clientes"].as_array().unwrap();
    assert!(clientes.len() > 30 && !d["revendas"].as_array().unwrap().is_empty());
    let c = &clientes[0];
    let ficha = json(&app, &format!("/api/clientes/{}", c["id"])).await;
    assert!(ficha["emails"].is_array() && ficha["telefones"].is_array());
    // A demonstração não grava, em nenhuma das portas.
    let id = &c["id"];
    let sistema = &d["produtos"][0]["id"];
    for (metodo, uri, corpo) in [
        ("POST", "/api/revendas".to_owned(), r#"{"nome":"X"}"#),
        ("PUT", format!("/api/revendas/{}", d["revendas"][0]["id"]), r#"{"nome":"X"}"#),
        ("DELETE", format!("/api/clientes/{id}"), "{}"),
        ("PUT", format!("/api/clientes/{id}/sistemas/{sistema}"), r#"{"usa":false}"#),
        ("POST", format!("/api/clientes/{id}/licencas/{sistema}"), r#"{"gesto":"bloquear"}"#),
    ] {
        let r = Request::builder().method(metodo).uri(&uri).header("content-type", "application/json").body(Body::from(corpo)).unwrap();
        let r = app.clone().oneshot(r).await.unwrap();
        assert!(r.status().is_client_error() && r.status() != 404 && r.status() != 405, "{metodo} {uri}: {}", r.status());
    }
    for (uri, status) in [("/revendas", 200), ("/api/revendas/porta", 204), ("/api/clientes/porta", 204), ("/api/clientes/999999", 404)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn os_produtos_da_demonstracao() {
    let app = app();
    let d = json(&app, "/api/produtos").await;
    let sistemas = d["sistemas"].as_array().unwrap();
    assert!(sistemas.iter().any(|s| s["natureza"] == "produto") && sistemas.iter().any(|s| s["natureza"] == "interno"));
    // A receita de cada um é a soma do que cada revenda paga, mais os módulos.
    for s in sistemas {
        let partes: i64 = s["partes"].as_array().unwrap().iter().map(|p| p["valor"].as_i64().unwrap()).sum();
        assert_eq!(s["mensal"].as_i64().unwrap(), partes + s["mensal_modulos"].as_i64().unwrap(), "{}", s["nome"]);
        assert!(s.get("token").is_none() && s.get("chave").is_none());
    }
    let id = &sistemas[0]["id"];
    assert!(!json(&app, &format!("/api/produtos/{id}/historico")).await["eventos"].as_array().unwrap().is_empty());
    for (metodo, uri, corpo) in [
        ("POST", "/api/produtos".to_owned(), r#"{"nome":"X","natureza":"interno"}"#),
        ("PUT", format!("/api/produtos/{id}"), r#"{"nome":"X"}"#),
        ("PUT", format!("/api/produtos/{id}/icone"), "x"),
        ("DELETE", format!("/api/produtos/{id}/icone"), ""),
        ("POST", format!("/api/produtos/{id}/precos"), r#"{"nome":"X"}"#),
        ("DELETE", format!("/api/produtos/{id}/precos/1"), ""),
    ] {
        let r = Request::builder().method(metodo).uri(&uri).header("content-type", "application/json").body(Body::from(corpo)).unwrap();
        let r = app.clone().oneshot(r).await.unwrap();
        assert!(r.status().is_client_error() && r.status() != 404 && r.status() != 405, "{metodo} {uri}: {}", r.status());
    }
    for (uri, status) in [("/produtos", 200), ("/api/produtos/porta", 204)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn o_faturamento_da_demonstracao() {
    let app = app();
    let d = json(&app, "/api/faturamento").await;
    assert_eq!(d["competencia"], d["atual"]);
    for r in d["revendas"].as_array().unwrap() {
        let linhas: i64 = r["linhas"].as_array().unwrap().iter().map(|l| l["valor"].as_i64().unwrap()).sum();
        assert_eq!(r["total"].as_i64().unwrap(), linhas, "{}", r["nome"]);
    }
    let r = app.clone().oneshot(Request::get("/api/faturamento/planilha").body(Body::empty()).unwrap()).await.unwrap();
    assert_eq!(r.headers()["content-type"], "text/csv; charset=UTF-8");
    let texto = String::from_utf8(axum::body::to_bytes(r.into_body(), 1 << 20).await.unwrap().to_vec()).unwrap();
    let quantas: usize = d["revendas"].as_array().unwrap().iter().map(|r| r["linhas"].as_array().unwrap().len()).sum();
    assert!(texto.starts_with('\u{feff}') && texto.lines().count() == quantas + 1, "{texto}");
    // A demonstração não grava. Mês torto no endereço abre o de hoje, em vez de quebrar.
    let corpo = r#"{"competencia":"2026-12","revendas":[{"id":1,"total":1}]}"#;
    let r = Request::post("/api/faturamento").header("content-type", "application/json").body(Body::from(corpo)).unwrap();
    assert!(app.clone().oneshot(r).await.unwrap().status().is_client_error());
    assert_eq!(json(&app, "/api/faturamento?competencia=2026-99").await["competencia"], d["atual"]);
    for (uri, status) in [("/faturamento", 200), ("/api/faturamento/porta", 204)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn os_projetos_da_demonstracao() {
    let app = app();
    let d = json(&app, "/api/projetos").await;
    let q = json(&app, "/api/quadro").await;
    let ativos = q["sistemas"].as_array().unwrap().iter().filter(|s| s["ativo"] == true && s["natureza"] != "vixcard").count();
    let todos = d["projetos"].as_array().unwrap();
    assert!(ativos > 2 && todos.len() == ativos);
    for p in todos {
        assert_eq!(p["semanas"].as_array().unwrap().len(), 8);
        let h = json(&app, &format!("/api/projetos/{}", p["id"])).await;
        assert_eq!(h["concluidas"].as_array().unwrap().is_empty(), p["concluidas"] == 0);
        assert_eq!(h["publicadas"].as_array().unwrap().is_empty(), p["no_ar"].is_null());
    }
    for (uri, status) in [("/projetos", 200), ("/api/projetos/porta", 204), ("/api/projetos/999", 404)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn as_receitas_da_demonstracao() {
    let app = app();
    let d = json(&app, "/api/receitas").await;
    let (hoje, de, ate) = (d["hoje"].as_str().unwrap(), d["periodo"]["de"].as_str().unwrap(), d["periodo"]["ate"].as_str().unwrap());
    assert!(de <= hoje && hoje <= ate);
    for r in d["itens"].as_array().unwrap() {
        let f = json(&app, &format!("/api/receitas/{}", r["id"])).await;
        assert_eq!(&f["receita"], r);
        let linhas = f["linhas"].as_array().unwrap();
        assert!(linhas.is_empty() || linhas.iter().map(|l| l["valor"].as_i64().unwrap()).sum::<i64>() == r["valor"].as_i64().unwrap());
    }
    // Endereço torto abre o mês de hoje, em vez de quebrar.
    assert_eq!(json(&app, "/api/receitas?mes=2026-99&de=x").await["periodo"], d["periodo"]);
    assert!(json(&app, "/api/receitas?mes=todos").await["periodo"]["de"].is_null());
    assert!(!json(&app, "/api/receitas/listas").await["revendas"].as_array().unwrap().is_empty());
    for (metodo, uri, corpo) in [
        ("POST", "/api/receitas", r#"{"descricao":"X"}"#),
        ("POST", "/api/receitas/baixar", r#"{"ids":[401]}"#),
        ("PUT", "/api/receitas/401", r#"{"valor":1}"#),
        ("DELETE", "/api/receitas/401", ""),
        ("POST", "/api/receitas/401/baixar", "{}"),
        ("POST", "/api/receitas/401/desfazer", ""),
        ("POST", "/api/receitas/401/cancelar", ""),
        ("POST", "/api/receitas/401/reabrir", ""),
        ("DELETE", "/api/receitas/anexos/1", ""),
    ] {
        let r = Request::builder().method(metodo).uri(uri).header("content-type", "application/json").body(Body::from(corpo)).unwrap();
        let r = app.clone().oneshot(r).await.unwrap();
        assert!(r.status().is_client_error() && r.status() != 404 && r.status() != 405, "{metodo} {uri}: {}", r.status());
    }
    for (uri, status) in [("/receitas", 200), ("/api/receitas/porta", 204), ("/api/receitas/999", 404)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn as_despesas_da_demonstracao() {
    let app = app();
    let d = json(&app, "/api/despesas").await;
    let (hoje, de, ate) = (d["hoje"].as_str().unwrap(), d["periodo"]["de"].as_str().unwrap(), d["periodo"]["ate"].as_str().unwrap());
    assert!(de <= hoje && hoje <= ate);
    for r in d["itens"].as_array().unwrap() {
        assert_eq!(&json(&app, &format!("/api/despesas/{}", r["id"])).await["despesa"], r);
    }
    for r in d["recorrentes"].as_array().unwrap() {
        let f = json(&app, &format!("/api/despesas/recorrentes/{}", r["id"])).await;
        assert_eq!(&f["recorrente"], r);
        assert!(f["lancadas"].as_array().unwrap().iter().all(|x| x["recorrente"] == r["id"]));
    }
    assert_eq!(json(&app, "/api/despesas?mes=2026-99&de=x").await["periodo"], d["periodo"]);
    assert!(json(&app, "/api/despesas?mes=todos").await["periodo"]["de"].is_null());
    assert!(!json(&app, "/api/despesas/listas").await.as_array().unwrap().is_empty());
    for (metodo, uri, corpo) in [
        ("POST", "/api/despesas", r#"{"descricao":"X"}"#),
        ("POST", "/api/despesas/baixar", r#"{"ids":[401]}"#),
        ("POST", "/api/despesas/lancar", r#"{"mes":"2026-12"}"#),
        ("POST", "/api/despesas/recorrentes", r#"{"descricao":"X"}"#),
        ("PUT", "/api/despesas/recorrentes/1", r#"{"ativa":false}"#),
        ("DELETE", "/api/despesas/recorrentes/1", ""),
        ("PUT", "/api/despesas/401", r#"{"valor":1}"#),
        ("DELETE", "/api/despesas/401", ""),
        ("POST", "/api/despesas/401/baixar", "{}"),
        ("POST", "/api/despesas/401/desfazer", ""),
        ("POST", "/api/despesas/401/cancelar", ""),
        ("POST", "/api/despesas/401/reabrir", ""),
        ("DELETE", "/api/despesas/anexos/1", ""),
    ] {
        let r = Request::builder().method(metodo).uri(uri).header("content-type", "application/json").body(Body::from(corpo)).unwrap();
        let r = app.clone().oneshot(r).await.unwrap();
        assert!(r.status().is_client_error() && r.status() != 404 && r.status() != 405, "{metodo} {uri}: {}", r.status());
    }
    for (uri, status) in [("/despesas", 200), ("/api/despesas/porta", 204), ("/api/despesas/999", 404), ("/api/despesas/recorrentes/999", 404)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn o_caixa_da_demonstracao() {
    let app = app();
    let c = json(&app, "/api/caixa").await;
    let (de, ate) = (c["periodo"]["de"].as_str().unwrap(), c["periodo"]["ate"].as_str().unwrap());
    let itens = c["itens"].as_array().unwrap();
    assert!(!itens.is_empty() && itens.iter().all(|m| (de..=ate).contains(&m["data"].as_str().unwrap())));
    for m in itens.iter().filter(|m| !m["origem"].is_null()) {
        let o = &m["origem"];
        assert!(json(&app, &format!("/api/{}/{}", o["tela"].as_str().unwrap(), o["id"])).await.is_object());
    }
    for conta in c["contas"].as_array().unwrap() {
        assert_eq!(&json(&app, &format!("/api/caixa/contas/{}", conta["id"])).await["conta"], conta);
    }
    assert_eq!(json(&app, "/api/caixa?mes=2026-99&de=x").await["periodo"], c["periodo"]);
    assert!(json(&app, "/api/caixa?mes=todos").await["itens"].as_array().unwrap().len() > itens.len());
    for (metodo, uri, corpo) in [
        ("POST", "/api/caixa/contas", r#"{"nome":"X"}"#),
        ("PUT", "/api/caixa/contas/1", r#"{"ativa":false}"#),
        ("DELETE", "/api/caixa/contas/1", ""),
        ("POST", "/api/caixa/contas/1/acertar", r#"{"saldo":1}"#),
        ("DELETE", "/api/caixa/acertos/1", ""),
    ] {
        let r = Request::builder().method(metodo).uri(uri).header("content-type", "application/json").body(Body::from(corpo)).unwrap();
        let r = app.clone().oneshot(r).await.unwrap();
        assert!(r.status().is_client_error() && r.status() != 404 && r.status() != 405, "{metodo} {uri}: {}", r.status());
    }
    for (uri, status) in [("/caixa", 200), ("/api/caixa/porta", 204), ("/api/caixa/contas/999", 404)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}

#[tokio::test]
async fn a_cobranca_de_revendas_da_demonstracao() {
    let app = app();
    let b = json(&app, "/api/cobranca-revendas").await;
    let revendas = b["revendas"].as_array().unwrap();
    assert!(revendas[0]["por_cliente"].as_bool().unwrap() && revendas.iter().any(|r| !r["por_cliente"].as_bool().unwrap()));
    for (metodo, uri, corpo) in [
        ("PUT", "/api/cobranca-revendas/3", r#"{"dia":10}"#),
        ("PUT", "/api/cobranca-revendas/3/precos/1", r#"{"valor":1}"#),
        ("PUT", "/api/cobranca-revendas/3/clientes/1", r#"{"sistema":1,"cobra":false}"#),
        ("POST", "/api/cobranca-revendas/boletos/300/emitir", "{}"),
        ("POST", "/api/cobranca-revendas/boletos/300/conferir", ""),
    ] {
        let r = Request::builder().method(metodo).uri(uri).header("content-type", "application/json").body(Body::from(corpo)).unwrap();
        let r = app.clone().oneshot(r).await.unwrap();
        assert!(r.status().is_client_error() && r.status() != 404 && r.status() != 405, "{metodo} {uri}: {}", r.status());
    }
    for (uri, status) in [("/cobranca-revendas?revenda=3", 200), ("/api/cobranca-revendas/porta", 204)] {
        let r = app.clone().oneshot(Request::get(uri).body(Body::empty()).unwrap()).await.unwrap();
        assert_eq!(r.status().as_u16(), status, "{uri}");
    }
}
