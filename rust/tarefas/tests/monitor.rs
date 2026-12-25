//! O retrato do AlfaMonitor, contra um AlfaMonitor de mentira que responde o que o de verdade respondia
//! (`tests/Fixtures/alfamonitor`, os mesmos do PHP).

use std::sync::{Arc, Mutex};

use axum::extract::Request;
use axum::http::StatusCode;
use axum::response::IntoResponse;
use serde_json::{Value, json};
use tarefas::monitor::{Api, Janela, Rota};

type Pedidos = Arc<Mutex<Vec<String>>>;

/// `responde` recebe o caminho pedido e quantos pedidos vieram antes dele.
async fn com(responde: impl Fn(&str, usize) -> (u16, Value) + Clone + Send + Sync + 'static) -> (Api, Pedidos) {
    let pedidos = Pedidos::default();
    let anotar = pedidos.clone();
    let app = axum::Router::new().fallback(move |r: Request| {
        let (responde, anotar) = (responde.clone(), anotar.clone());
        async move {
            assert_eq!(r.headers()["authorization"], "Bearer segredo");
            let onde = r.uri().to_string().replace("/api/v1/", "");
            let n = {
                let mut p = anotar.lock().unwrap();
                p.push(onde.clone());
                p.len() - 1
            };
            let (status, corpo) = responde(&onde, n);
            (StatusCode::from_u16(status).unwrap(), corpo.to_string()).into_response()
        }
    });
    let porta = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let base = format!("http://{}", porta.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(porta, app).await.unwrap() });
    (api(Some(base)), pedidos)
}

fn api(base: Option<String>) -> Api {
    Api::do_ambiente(|n| match n {
        "ALFAMONITOR_API_URL" => base.clone(),
        "ALFAMONITOR_API_TOKEN" => base.as_ref().map(|_| "segredo".into()),
        _ => None,
    })
    .unwrap()
}

fn gravado(nome: &str) -> Value {
    let arquivo = format!("{}/../../tests/Fixtures/alfamonitor/{nome}.json", env!("CARGO_MANIFEST_DIR"));
    serde_json::from_str(&std::fs::read_to_string(arquivo).unwrap()).unwrap()
}

const EM_ABERTO: Rota = Rota::Incidentes { dias: None, sev: None };

#[tokio::test]
async fn guarda_por_30_segundos_e_alerta_novo_pede_de_novo() {
    let (api, pedidos) = com(|_, n| (200, json!({ "v": 1, "gerado_em": n, "topo": { "acessos_hoje": n } }))).await;
    let api = Arc::new(api);
    let juntos = (0..10).map(|_| { let api = api.clone(); tokio::spawn(async move { api.buscar(&Rota::Geral, 5).await.unwrap() }) });
    for r in juntos.collect::<Vec<_>>() {
        assert_eq!(r.await.unwrap().dados.unwrap()["gerado_em"], 0);
    }
    assert_eq!(*pedidos.lock().unwrap(), ["visao-geral"], "dez abas abertas são um pedido");
    assert_eq!(api.buscar(&Rota::Geral, 6).await.unwrap().dados.unwrap()["gerado_em"], 1, "alerta novo, retrato novo");
    api.buscar(&Rota::Acesso("AlfaGym"), 6).await;
    assert_eq!(pedidos.lock().unwrap().last().unwrap(), "acesso?fonte=AlfaGym&por_pagina=200");
}

#[tokio::test]
async fn com_o_monitor_fora_mostra_o_ultimo_bom_e_diz_que_e_velho() {
    let (api, _) = com(|_, n| match n {
        0 => (200, json!({ "v": 1, "topo": { "acessos_hoje": 7 } })),
        1 => (503, json!({ "erro": "retrato_indisponivel" })),
        2 => (401, json!({})),
        3 => (200, json!({ "v": 2, "topo": { "acessos_hoje": 0 } })),
        _ => (500, json!({})),
    })
    .await;
    assert!(!api.buscar(&Rota::Geral, 0).await.unwrap().velho);
    for (alerta, frase) in [(1, "sem retrato recente"), (2, "recusou o token"), (3, "mudou o formato"), (4, "respondeu com erro (500)")] {
        let r = api.buscar(&Rota::Geral, alerta).await.unwrap();
        assert!(r.velho && r.erro.as_ref().unwrap().contains(frase), "{r:?}");
        assert_eq!(r.dados.unwrap()["topo"]["acessos_hoje"], 7);
    }
}

#[tokio::test]
async fn sem_retrato_nenhum_diz_o_porque() {
    let (fora, _) = com(|_, _| (500, json!({}))).await;
    let r = fora.buscar(&Rota::Clientes, 0).await.unwrap();
    assert!(r.dados.is_none() && !r.velho && r.erro.is_some());
    let r = api(None).buscar(&Rota::Geral, 0).await.unwrap();
    assert!(r.erro.unwrap().contains("ALFAMONITOR_API_TOKEN"));
    let r = api(Some("http://127.0.0.1:1".into())).buscar(&Rota::Geral, 0).await.unwrap();
    assert_eq!(r.erro.unwrap(), "O AlfaMonitor não respondeu.");
    let (nao_ha, _) = com(|_, _| (404, json!({}))).await;
    assert!(nao_ha.buscar(&Rota::Servidor("x".into()), 0).await.is_none());
    assert!(nao_ha.exportar(Janela::Dia).await.is_none());
}

#[tokio::test]
async fn junta_as_paginas_e_recomeca_quando_a_lista_muda() {
    let pagina = |ids: [u32; 2], total: u32| (200, json!({ "v": 1, "incidentes": [{ "id": ids[0] }, { "id": ids[1] }], "paginacao": { "total": total, "paginas": 2 } }));
    // Na primeira volta entra um incidente entre uma página e a outra.
    let (api, pedidos) = com(move |onde, n| match (onde.contains("&pagina=2"), n) {
        (false, 0) => pagina([1, 2], 4),
        (true, 1) => pagina([2, 3], 5),
        (false, _) => pagina([9, 1], 4),
        (true, _) => pagina([2, 3], 4),
    })
    .await;
    let r = api.buscar(&EM_ABERTO, 0).await.unwrap().dados.unwrap();
    let ids: Vec<_> = r["incidentes"].as_array().unwrap().iter().map(|i| i["id"].as_u64().unwrap()).collect();
    assert_eq!(ids, [9, 1, 2, 3]);
    assert_eq!(pedidos.lock().unwrap().len(), 4);

    let (nunca_para, _) = com(move |onde, n| pagina([1, 2], if onde.contains("&pagina=2") { 100 + n as u32 } else { 4 })).await;
    let r = nunca_para.buscar(&EM_ABERTO, 0).await.unwrap();
    assert!(r.dados.is_none() && r.erro.unwrap().contains("mudou durante a busca"));
}

#[tokio::test]
async fn em_acesso_as_paginas_sao_dos_clientes_de_cada_fonte() {
    let (api, _) = com(|onde, _| {
        let c = if onde.contains("&pagina=2") { 2 } else { 1 };
        (200, json!({ "v": 1, "fontes": [{ "fonte": "AlfaGym", "clientes": [{ "cliente_id": c }], "paginacao": { "total": 2, "paginas": 2 } }] }))
    })
    .await;
    let r = api.buscar(&Rota::Acesso("AlfaGym"), 0).await.unwrap().dados.unwrap();
    assert_eq!(r["fontes"][0]["clientes"], json!([{ "cliente_id": 1 }, { "cliente_id": 2 }]));
}

#[tokio::test]
async fn a_tela_recebe_o_que_mostra_e_nada_de_sonda() {
    let telas = [
        (Rota::Geral, "visao-geral"),
        (Rota::Hostinger, "hostinger"),
        (Rota::Acesso("AlfaGym"), "acesso-AlfaGym"),
        (Rota::Servidor("control-vps".into()), "servidor-control-vps"),
        (Rota::Clientes, "clientes"),
        (Rota::Cliente("AlfaGym:5".into()), "cliente-AlfaGym-5"),
        (EM_ABERTO, "incidentes-aberto"),
        (Rota::Relatorio(Janela::Semana), "relatorio-7d"),
    ];
    for (rota, nome) in telas {
        let mut inteiro = gravado(nome);
        inteiro["sondas"] = json!([{ "host": "10.0.0.9" }]);
        // Uma página só: as de verdade foram gravadas com o tamanho que tinham.
        let manda = inteiro.clone();
        let (api, _) = com(move |_, _| (200, manda.clone())).await;
        let r = api.buscar(&rota, 0).await.unwrap();
        let dados = r.dados.unwrap_or_else(|| panic!("{nome}: {:?}", r.erro));
        let texto = dados.to_string();
        assert!(!texto.contains("sonda") && !texto.contains("10.0.0.9"), "{nome}: {texto}");
        assert_eq!(dados["gerado_em"], inteiro["gerado_em"], "{nome}");
        contido(&dados, &inteiro, nome);
        assert!(dados.as_object().unwrap().len() > 1, "{nome} chegou vazio: {texto}");
    }
}

/// O recorte só tira: o que ficou é o que veio.
fn contido(parte: &Value, todo: &Value, onde: &str) {
    match (parte, todo) {
        (Value::Object(p), Value::Object(_)) => p.iter().for_each(|(c, v)| contido(v, &todo[c], &format!("{onde}.{c}"))),
        (Value::Array(p), Value::Array(t)) => {
            assert_eq!(p.len(), t.len(), "{onde}");
            p.iter().zip(t).for_each(|(a, b)| contido(a, b, onde));
        }
        _ => assert_eq!(parte, todo, "{onde}"),
    }
}
