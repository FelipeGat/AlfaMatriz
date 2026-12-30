//! A Cobrança de revendas contra um MySQL de verdade e um Mercado Pago de mentira. Nenhum boleto sai daqui.

use std::sync::{Arc, Mutex};

use axum::body::to_bytes;
use axum::extract::Request;
use axum::http::StatusCode;
use axum::response::IntoResponse;
use chrono::{Days, NaiveDate};
use serde_json::{Value, json};
use sqlx::mysql::MySqlConnectOptions;
use sqlx::{AssertSqlSafe, Executor};
use tarefas::acoes::{Acao, Casa, Erro};
use tarefas::banco::Banco;
use tarefas::boletos::{Dados, Emissao, Emitir, NoBanco};
use tarefas::dominio::Id;
use tarefas::mercadopago::MercadoPago;
use tarefas::sessao::Quem;

async fn preparar(nome: &str) -> Option<Banco> {
    let host = std::env::var("DB_HOST").ok()?;
    let env = |n: &str| std::env::var(n).unwrap();
    let opcoes = MySqlConnectOptions::new().host(&host).port(env("DB_PORT").parse().unwrap()).username(&env("DB_USERNAME")).password(&env("DB_PASSWORD"));
    let nome = format!("{}_{nome}", env("DB_DATABASE"));
    let raiz = Banco::ligar(opcoes.clone()).await.unwrap();
    raiz.pool().execute(AssertSqlSafe(format!("CREATE DATABASE IF NOT EXISTS `{nome}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"))).await.unwrap();
    let banco = Banco::ligar(opcoes.database(&nome)).await.unwrap();
    let mut c = banco.pool().acquire().await.unwrap();
    c.execute("SET FOREIGN_KEY_CHECKS=0").await.unwrap();
    let estrutura = include_str!("../banco/estrutura.sql");
    for tabela in estrutura.split("CREATE TABLE `").skip(1).filter_map(|t| t.split('`').next()) {
        c.execute(AssertSqlSafe(format!("DROP TABLE IF EXISTS `{tabela}`"))).await.unwrap();
    }
    c.execute(sqlx::raw_sql(estrutura)).await.unwrap();
    // Dia 20 do mês que vem não é sempre dentro dos 28 dias: os vencimentos saem de hoje.
    c.execute(sqlx::raw_sql(
        "SET @hoje = DATE(UTC_TIMESTAMP() - INTERVAL 3 HOUR);
         INSERT INTO users (id,name,email,password,ativo) VALUES (1,'Ana','a@x','x',1),(2,'Bia','b@x','x',1),(3,'Caio','c@x','x',1);
         INSERT INTO perfis (id,nome,slug) VALUES (1,'Financeiro','fin');
         INSERT INTO permissoes (id,recurso,descricao) VALUES (1,'cobranca_revendas','Cobrança de revendas');
         INSERT INTO perfil_permissao (perfil_id,permissao_id,ler,incluir,editar) VALUES (1,1,1,1,1);
         INSERT INTO perfil_user (perfil_id,user_id) VALUES (1,1),(1,2);
         INSERT INTO contas_financeiras (id,nome,tipo,saldo,ativo) VALUES (1,'Banco','corrente',0,1),(2,'Antiga','corrente',0,0);
         INSERT INTO sistemas (id,nome,slug,natureza,ativo) VALUES (7,'AlfaGym','alfagym','produto',1),(8,'AlfaHome','alfahome','produto',1);
         INSERT INTO revendas (id,nome,cnpj,ativo,cobranca_por_cliente,dia_vencimento,email_financeiro,cep,logradouro,numero,bairro,cidade,uf,conta_financeira_id) VALUES
           (1,'Norte Sistemas Ltda','11.222.333/0001-81',1,1,11,'fin@x.com','77000-000','Rua A',NULL,NULL,'Palmas','TO',1),
           (2,'Sul','99.888.777/0001-66',1,0,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL),(3,'Fechada',NULL,0,1,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL);
         INSERT INTO clientes (id,nome,ativo,revenda_id) VALUES (70,'Loja Um',1,1),(71,'Loja Dois',1,1),(72,'Loja Três',1,2);
         INSERT INTO cliente_sistema (cliente_id,sistema_id,ativo,faturavel) VALUES (70,7,1,1),(71,7,1,1),(72,7,1,1);
         INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,competencia,revenda_id,conta_financeira_id,mp_payment_id,mp_status) VALUES
           (10,'Nova',1538.30,@hoje + INTERVAL 10 DAY,'pendente','locacao_sistema','2026-11',1,NULL,NULL,NULL),
           (11,'Vencida sem boleto',50,@hoje - INTERVAL 3 DAY,'pendente','locacao_sistema','2026-10',1,1,NULL,NULL),
           (12,'Boleto morto',99.90,@hoje - INTERVAL 30 DAY,'pendente','locacao_sistema','2026-09',1,1,'900','cancelled'),
           (13,'Recebida na mão',10,@hoje,'pago','locacao_sistema','2026-08',1,1,'901','pending'),
           (14,'Da outra',10,@hoje + INTERVAL 5 DAY,'pendente','locacao_sistema','2026-08',2,1,NULL,NULL),
           (15,'Avulsa',10,@hoje + INTERVAL 5 DAY,'pendente','avulsa',NULL,1,1,NULL,NULL);",
    ))
    .await
    .unwrap();
    Some(banco)
}

type Pedidos = Arc<Mutex<Vec<(String, String, Value)>>>;

/// Guarda o que pediram: o método e o caminho, a chave de repetição e o corpo. `responde` recebe os dois primeiros.
async fn banco_de_mentira(responde: impl Fn(&str, &str, &Value) -> (u16, Value) + Clone + Send + Sync + 'static) -> (MercadoPago, Pedidos) {
    let pedidos = Pedidos::default();
    let anotar = pedidos.clone();
    let app = axum::Router::new().fallback(move |r: Request| {
        let (responde, anotar) = (responde.clone(), anotar.clone());
        async move {
            assert_eq!(r.headers()["authorization"], "Bearer segredo-do-teste");
            let onde = format!("{} {}", r.method(), r.uri());
            let chave = r.headers().get("x-idempotency-key").map(|v| v.to_str().unwrap().to_owned()).unwrap_or_default();
            let corpo: Value = serde_json::from_slice(&to_bytes(r.into_body(), 1 << 20).await.unwrap()).unwrap_or(Value::Null);
            anotar.lock().unwrap().push((onde.clone(), chave.clone(), corpo.clone()));
            let (status, corpo) = responde(&onde, &chave, &corpo);
            (StatusCode::from_u16(status).unwrap(), corpo.to_string()).into_response()
        }
    });
    let porta = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let base = format!("http://{}", porta.local_addr().unwrap());
    tokio::spawn(async move { axum::serve(porta, app).await.unwrap() });
    (mp(Some(base)), pedidos)
}
fn mp(base: Option<String>) -> MercadoPago {
    MercadoPago::do_ambiente(|n| match n {
        "MERCADOPAGO_URL" => base.clone(),
        "MERCADOPAGO_ACCESS_TOKEN" => base.as_ref().map(|_| "segredo-do-teste".into()),
        _ => None,
    })
    .unwrap()
}

fn boleto(id: u64, status: &str, corpo: &Value) -> Value {
    json!({
        "id": id, "status": status, "status_detail": "detalhe", "date_of_expiration": corpo["date_of_expiration"], "transaction_amount": corpo["transaction_amount"],
        "transaction_details": { "external_resource_url": "https://exemplo.invalid/b", "digitable_line": "001 002" }, "barcode": { "content": "0001" },
    })
}
fn pago(valor: f64) -> Value {
    json!({ "id": 1, "status": "approved", "status_detail": "accredited", "transaction_amount": valor, "transaction_details": { "total_paid_amount": valor }, "date_approved": "2026-12-01T23:30:00.000-04:00" })
}

struct Cena {
    banco: Banco,
}
impl Cena {
    async fn nova(&self) -> Acao {
        Acao::nova(&self.banco, Quem { id: 1, nome: "Ana".into(), ..Quem::default() }, Arc::new(Casa::default())).await.unwrap()
    }
    async fn emitir(&self, id: Id, dia: Option<NaiveDate>, mp: &MercadoPago) -> Result<NoBanco, String> {
        let mut a = self.nova().await;
        let r = a.emitir_boleto(id, Emissao { vencimento: dia.map(|d| d.to_string()), valor: None }, mp).await.map_err(frase)?;
        a.valer().await.unwrap();
        Ok(r)
    }
    async fn conferir(&self, id: Id, mp: &MercadoPago) -> Result<NoBanco, String> {
        let mut a = self.nova().await;
        let r = a.conferir_boleto(id, mp).await.map_err(frase)?;
        a.valer().await.unwrap();
        Ok(r)
    }
    async fn uma(&self, sql: &'static str) -> String {
        sqlx::query_scalar::<_, Option<String>>(sql).fetch_one(self.banco.pool()).await.unwrap().unwrap_or_default()
    }
}
fn frase(e: Erro) -> String {
    match e {
        Erro::Regra(f) | Erro::Proibido(f) => f,
        Erro::NaoAchou(f) => f.into(),
        Erro::Banco(e) => panic!("{e}"),
        Erro::Arquivo(e) => panic!("{e}"),
    }
}
fn hoje() -> NaiveDate {
    tarefas::registro::agora().date()
}

#[tokio::test]
async fn emite_uma_vez_e_so_quando_pode() {
    let Some(banco) = preparar("boletos_emite").await else { return };
    let cena = Cena { banco };
    let (mp, pedidos) = banco_de_mentira(|_, _, corpo| (201, boleto(555, "pending", corpo))).await;

    // O que não pode nem chega ao Mercado Pago.
    for (id, parte) in [(11, "novo vencimento"), (13, "em aberto"), (14, "não paga por cliente"), (15, "em aberto"), (99, "não existe")] {
        assert!(cena.emitir(id, None, &mp).await.unwrap_err().contains(parte), "{id}");
    }
    for dia in [hoje(), hoje() + Days::new(29)] {
        assert!(cena.emitir(11, Some(dia), &mp).await.unwrap_err().contains("vai de amanhã"));
    }
    assert!(cena.emitir(10, None, &self::mp(None)).await.unwrap_err().contains("não está configurado"));
    assert!(pedidos.lock().unwrap().is_empty());

    // Dois cliques juntos: um boleto só.
    let (a, b) = tokio::join!(cena.emitir(10, None, &mp), cena.emitir(10, None, &mp));
    assert_eq!([&a, &b].iter().filter(|r| r.is_ok()).count(), 1, "{a:?} {b:?}");
    {
        let p = pedidos.lock().unwrap();
        assert_eq!(p.len(), 1);
        let (onde, chave, corpo) = &p[0];
        assert_eq!((onde.as_str(), chave.as_str()), ("POST /v1/payments", "matriz-cobranca-10"));
        let vence = hoje() + Days::new(10);
        assert_eq!(
            corpo,
            &json!({
                "transaction_amount": 1538.30, "description": "Nova", "payment_method_id": "bolbradesco", "date_of_expiration": format!("{vence}T23:59:59.000-03:00"),
                "external_reference": "MATRIZ-COBRANCA-10",
                "payer": {
                    "email": "fin@x.com", "first_name": "Norte", "last_name": "Sistemas Ltda", "identification": { "type": "CNPJ", "number": "11222333000181" },
                    "address": { "zip_code": "77000000", "street_name": "Rua A", "street_number": "S/N", "neighborhood": "Centro", "city": "Palmas", "federal_unit": "TO" },
                },
            })
        );
    }
    assert_eq!(cena.uma("SELECT CONCAT_WS('|',mp_payment_id,mp_status,mp_ticket_url,mp_linha_digitavel,mp_codigo_barras,forma_pagamento,status) FROM cobrancas WHERE id=10").await, "555|pending|https://exemplo.invalid/b|001 002|0001|boleto|pendente");
    // Quem fez não recebe o aviso; quem mais vê a tela, sim.
    assert_eq!(cena.uma("SELECT GROUP_CONCAT(CONCAT(destinatario_id,' ',titulo)) FROM notificacoes").await, "2 Boleto emitido: Norte Sistemas Ltda");

    // Vencida sem boleto: sai com o dia novo, e a cobrança passa a vencer nele.
    let dia = hoje() + Days::new(7);
    // O CNPJ com letras chega inteiro ao Mercado Pago, mesmo gravado com pontos.
    sqlx::query("UPDATE revendas SET cnpj='12.abc.345/01de-35' WHERE id=1").execute(cena.banco.pool()).await.unwrap();
    cena.emitir(11, Some(dia), &mp).await.unwrap().unwrap();
    assert_eq!(pedidos.lock().unwrap().last().unwrap().2["payer"]["identification"]["number"], "12ABC34501DE35");
    assert_eq!(cena.uma("SELECT CAST(data_vencimento AS CHAR) FROM cobrancas WHERE id=11").await, dia.to_string());
    let b = cena.banco.boletos(&mp).await.unwrap();
    assert_eq!(b.revendas.iter().map(|r| r.id).collect::<Vec<_>>(), [1, 2]);
    assert!(b.revendas[0].cobrancas.iter().filter(|c| c.id != 12).all(|c| c.emitir.is_none()));
    assert_eq!(b.revendas[0].cobrancas.iter().find(|c| c.id == 12).unwrap().emitir, Some(Emitir::ComOutroDia));
}

#[tokio::test]
async fn outro_boleto_so_depois_de_o_antigo_estar_morto_la_tambem() {
    let Some(banco) = preparar("boletos_outro").await else { return };
    let cena = Cena { banco };
    let dia = hoje() + Days::new(7);
    let como = async || cena.uma("SELECT CONCAT_WS('|',mp_payment_id,mp_status,status,DATEDIFF(data_vencimento,DATE(UTC_TIMESTAMP() - INTERVAL 3 HOUR)),mp_erro) FROM cobrancas WHERE id=12").await;

    // O antigo não respondeu, ou ainda vale: nada de outro.
    let (fora, pedidos) = banco_de_mentira(|_, _, _| (500, json!({}))).await;
    assert!(cena.emitir(12, Some(dia), &fora).await.unwrap().unwrap_err().contains("não emiti outro"));
    assert_eq!(pedidos.lock().unwrap().len(), 1);
    assert!(como().await.starts_with("900|cancelled|pendente|-30|Não consegui"));
    let (vivo, pedidos) = banco_de_mentira(|_, _, _| (200, json!({ "id": 900, "status": "pending" }))).await;
    assert!(cena.emitir(12, Some(dia), &vivo).await.unwrap().unwrap_err().contains("esperando pagamento"));
    assert_eq!(pedidos.lock().unwrap().iter().filter(|p| p.0.starts_with("POST")).count(), 0);
    assert_eq!(como().await, "900|pending|pendente|-30");

    // Morto lá: sai outro, com a chave do antigo. O Mercado Pago recusou o pedido: o antigo fica como estava.
    let morto = |onde: &str, corpo: &Value, status: &str| if onde.starts_with("GET") { (200, json!({ "id": 900, "status": "cancelled" })) } else { (201, boleto(901, status, corpo)) };
    sqlx::query("UPDATE cobrancas SET mp_status='cancelled', mp_erro=NULL WHERE id=12").execute(cena.banco.pool()).await.unwrap();
    let (recusa, _) = banco_de_mentira(|onde, _, _| if onde.starts_with("GET") { (200, json!({ "status": "cancelled" })) } else { (400, json!({ "cause": [{ "description": "<b>CNPJ</b> inválido" }] })) }).await;
    assert_eq!(cena.emitir(12, Some(dia), &recusa).await.unwrap().unwrap_err(), "O Mercado Pago recusou: CNPJ inválido");
    assert_eq!(como().await, "900|cancelled|pendente|-30|O Mercado Pago recusou: CNPJ inválido");
    let (certo, pedidos) = banco_de_mentira(move |onde, _, corpo| morto(onde, corpo, "pending")).await;
    cena.emitir(12, Some(dia), &certo).await.unwrap().unwrap();
    assert_eq!(como().await, "901|pending|pendente|7");
    assert_eq!(pedidos.lock().unwrap().iter().map(|p| (p.0.clone(), p.1.clone())).collect::<Vec<_>>(), [("GET /v1/payments/900".to_owned(), String::new()), ("POST /v1/payments".into(), "matriz-cobranca-12-depois-de-900".into())]);
    assert!(cena.emitir(12, Some(dia), &certo).await.unwrap_err().contains("já tem boleto"));

    // O antigo tinha sido pago nesse meio tempo: entra a baixa, e não sai outro.
    sqlx::query("UPDATE cobrancas SET mp_status='cancelled' WHERE id=12").execute(cena.banco.pool()).await.unwrap();
    let (quitado, pedidos) = banco_de_mentira(|_, _, _| (200, pago(99.90))).await;
    assert!(cena.emitir(12, Some(dia), &quitado).await.unwrap().unwrap_err().contains("A baixa foi feita"));
    assert_eq!(pedidos.lock().unwrap().len(), 1);
    assert!(como().await.starts_with("901|approved|pago"));
    assert_eq!(cena.uma("SELECT CAST(saldo AS CHAR) FROM contas_financeiras WHERE id=1").await, "99.90");
}

#[tokio::test]
async fn conferir_da_baixa_uma_vez_e_nao_deixa_dinheiro_sem_dono() {
    let Some(banco) = preparar("boletos_confere").await else { return };
    let cena = Cena { banco };
    sqlx::query("UPDATE cobrancas SET mp_payment_id='950', mp_status='pending' WHERE id=10").execute(cena.banco.pool()).await.unwrap();
    let (espera, _) = banco_de_mentira(|_, _, _| (200, json!({ "status": "pending" }))).await;
    assert_eq!(cena.conferir(10, &espera).await.unwrap().unwrap(), "Ainda não foi pago.");
    assert_eq!(cena.uma("SELECT CAST(COUNT(*) AS CHAR) FROM notificacoes").await, "0");
    assert!(cena.conferir(11, &espera).await.unwrap_err().contains("não tem boleto"));

    // Pago com a conta da revenda desativada: fica em aberto, com aviso. Escolhida a conta, entra uma vez só.
    let (quitado, _) = banco_de_mentira(|_, _, _| (200, pago(1540.0))).await;
    sqlx::query("UPDATE revendas SET conta_financeira_id=2 WHERE id=1").execute(cena.banco.pool()).await.unwrap();
    assert!(cena.conferir(10, &quitado).await.unwrap().unwrap_err().contains("falta a conta"));
    assert_eq!(cena.uma("SELECT CONCAT(status,mp_status) FROM cobrancas WHERE id=10").await, "pendenteapproved");
    sqlx::query("UPDATE revendas SET conta_financeira_id=1 WHERE id=1").execute(cena.banco.pool()).await.unwrap();
    let (a, b) = tokio::join!(cena.conferir(10, &quitado), cena.conferir(10, &quitado));
    assert!(a.unwrap().is_ok() && b.unwrap().is_ok());
    // Onze e meia da noite lá já é o dia seguinte aqui.
    assert_eq!(cena.uma("SELECT CONCAT_WS('|',status,valor_pago,data_pagamento,conta_financeira_id) FROM cobrancas WHERE id=10").await, "pago|1540.00|2026-12-02|1");
    assert_eq!(cena.uma("SELECT GROUP_CONCAT(CONCAT(tipo,valor,data)) FROM movimentacoes_financeiras").await, "entrada1540.002026-12-02");

    // Já recebida na mão, e o boleto também foi pago: avisa, e não lança de novo.
    assert!(cena.conferir(13, &quitado).await.unwrap().unwrap_err().contains("duas vezes"));
    assert!(cena.conferir(13, &quitado).await.unwrap().is_ok());
    assert_eq!(cena.uma("SELECT CAST(COUNT(*) AS CHAR) FROM movimentacoes_financeiras").await, "1");
    assert_eq!(cena.uma("SELECT GROUP_CONCAT(titulo ORDER BY id SEPARATOR '|') FROM notificacoes").await,
        "Boleto pago, mas sem baixa: Norte Sistemas Ltda|Boleto pago: Norte Sistemas Ltda|Boleto pago, mas a cobrança não estava aberta: Norte Sistemas Ltda");

    // Credencial recusada: nada muda, e ela não aparece na frase.
    let (sem, _) = banco_de_mentira(|_, _, _| (401, json!({ "message": "invalid segredo-do-teste" }))).await;
    let f = cena.conferir(13, &sem).await.unwrap().unwrap_err();
    assert!(f.contains("credencial") && !f.contains("segredo"));
}

#[tokio::test]
async fn emite_so_o_que_a_pessoa_confirmou_e_avisa_do_boleto_diferente() {
    let Some(banco) = preparar("boletos_visto").await else { return };
    let cena = Cena { banco };
    // Um boleto que já tinha saído volta pela mesma chave, com o valor de antes.
    let (mp, pedidos) = banco_de_mentira(|_, _, corpo| {
        let mut b = boleto(555, "pending", corpo);
        b["transaction_amount"] = json!(1000);
        (201, b)
    })
    .await;
    let pedir = async |vencimento: NaiveDate, valor| {
        let mut a = cena.nova().await;
        let r = a.emitir_boleto(10, Emissao { vencimento: Some(vencimento.to_string()), valor: Some(valor) }, &mp).await.map_err(frase)?;
        a.valer().await.unwrap();
        Ok::<_, String>(r)
    };
    let certo = hoje() + Days::new(10);
    assert!(pedir(certo, 120_000).await.unwrap_err().contains("A cobrança mudou"));
    assert!(pedir(certo + Days::new(1), 153_830).await.unwrap_err().contains("A cobrança mudou"));
    assert_eq!(pedidos.lock().unwrap().len(), 0);
    let f = pedir(certo, 153_830).await.unwrap().unwrap_err();
    assert!(f.contains("O boleto saiu de R$ 1.000") && f.contains("diferente do pedido"), "{f}");
    assert_eq!(cena.uma("SELECT mp_payment_id FROM cobrancas WHERE id=10").await, "555");
    assert_eq!(cena.uma("SELECT titulo FROM notificacoes ORDER BY id DESC LIMIT 1").await, "Boleto diferente da cobrança: Norte Sistemas Ltda");
    // Conferir não apaga o aviso: ele vale enquanto o boleto valer.
    let (mp2, _) = banco_de_mentira(|_, _, corpo| (200, boleto(555, "pending", corpo))).await;
    let mut a = cena.nova().await;
    a.conferir_boleto(10, &mp2).await.map_err(frase).unwrap().unwrap();
    a.valer().await.unwrap();
    assert!(cena.uma("SELECT mp_erro FROM cobrancas WHERE id=10").await.contains("diferente do pedido"));

    // Conta do Caixa desativada: a baixa não teria onde entrar, e o boleto não sai.
    sqlx::query("UPDATE revendas SET conta_financeira_id=2 WHERE id=1").execute(cena.banco.pool()).await.unwrap();
    assert!(cena.emitir(12, Some(certo), &mp).await.unwrap_err().contains("conta do Caixa"));
    // Devolvido: diz o que fazer, em vez de não dizer nada.
    sqlx::query("UPDATE cobrancas SET mp_status='refunded' WHERE id=12").execute(cena.banco.pool()).await.unwrap();
    assert!(cena.emitir(12, Some(certo), &mp).await.unwrap_err().contains("o dinheiro voltou"));
}

#[tokio::test]
async fn os_dados_o_preco_e_quem_e_cobrado() {
    let Some(banco) = preparar("boletos_dados").await else { return };
    let cena = Cena { banco };
    let mp = mp(None);
    let da = async |id: Id| cena.banco.boletos(&mp).await.unwrap().revendas.into_iter().find(|r| r.id == id).unwrap();
    let mudar = async |id: Id, d: Value| -> Result<(), String> {
        let mut a = cena.nova().await;
        a.mudar_cobranca_da_revenda(id, serde_json::from_value::<Dados>(d).unwrap()).await.map_err(frase)?;
        a.valer().await.unwrap();
        Ok(())
    };
    for torto in [json!({"dia":0}), json!({"dia":29}), json!({"uf":"T1"}), json!({"uf":"Tocantins"}), json!({"email":"sem-arroba"}), json!({"conta":2}), json!({"cnpj":"11222333000181"}), json!({"cep":"77.000-0000"})] {
        assert!(mudar(2, torto.clone()).await.is_err(), "{torto}");
    }
    assert!(mudar(9, json!({"dia":1})).await.is_err());
    mudar(2, json!({"por_cliente":true,"dia":20,"email":"s@x.com","cep":"77000-000","logradouro":"Rua B","cidade":"Palmas","uf":"to","conta":1})).await.unwrap();
    let r = da(2).await;
    assert!(r.por_cliente && r.falta.is_empty() && r.uf.as_deref() == Some("TO") && r.dia == Some(20));
    mudar(2, json!({"cidade":null})).await.unwrap();
    assert_eq!(da(2).await.falta, ["cidade"]);
    mudar(2, json!({"cidade":"Palmas"})).await.unwrap();

    // O CNPJ com letras: o torto não entra; o certo entra limpo, e uma revenda só o tem.
    assert_eq!(mudar(2, json!({"cnpj":"12.abc.345/01de-36"})).await.unwrap_err(), "CNPJ inválido. Confira as letras e os números.");
    mudar(2, json!({"cnpj":"12.abc.345/01de-35"})).await.unwrap();
    let r = da(2).await;
    assert_eq!((r.cnpj.as_deref(), r.falta.is_empty()), (Some("12ABC34501DE35"), true));
    assert!(mudar(1, json!({"cnpj":"12ABC34501DE35"})).await.unwrap_err().contains("já é da revenda Sul"));
    // Ficha antiga, com texto no campo: reenviada como está, não trava.
    sqlx::query("UPDATE revendas SET cnpj='a definir 1' WHERE id=2").execute(cena.banco.pool()).await.unwrap();
    mudar(2, json!({"cnpj":"a definir 1","dia":21})).await.unwrap();
    assert_eq!(da(2).await.cnpj.as_deref(), Some("a definir 1"));

    let preco = async |valor| -> Result<(), String> {
        let mut a = cena.nova().await;
        a.preco_por_cliente(1, 7, valor).await.map_err(frase)?;
        a.valer().await.unwrap();
        Ok(())
    };
    assert_eq!(da(1).await.produtos[0].preco, None);
    assert!(preco(-1).await.is_err() && preco(9_999_901).await.is_err());
    preco(9_990).await.unwrap();
    preco(7_990).await.unwrap();
    let r = da(1).await;
    assert_eq!((r.produtos[0].preco, r.produtos[0].quantos, r.proximo.as_ref().unwrap().total), (Some(7_990), 2, 15_980));
    assert_eq!(cena.uma("SELECT CAST(COUNT(*) AS CHAR) FROM precos_atacado").await, "1");

    let cobrar = async |revenda, cliente, cobra| -> Result<(), String> {
        let mut a = cena.nova().await;
        a.cobrar_cliente(revenda, cliente, 7, cobra).await.map_err(frase)?;
        a.valer().await.unwrap();
        Ok(())
    };
    assert!(cobrar(1, 72, false).await.is_err(), "cliente de outra revenda");
    cobrar(1, 70, false).await.unwrap();
    cobrar(1, 70, false).await.unwrap();
    assert_eq!(cena.uma("SELECT CAST(COUNT(*) AS CHAR) FROM auditorias WHERE auditavel_id=70 AND JSON_CONTAINS_PATH(alteracoes,'one','$.faturavel')").await, "1");
    let r = da(1).await;
    assert_eq!((r.produtos[0].quantos, r.produtos[0].clientes.len(), r.proximo.unwrap().total), (1, 2, 7_990));

    // Mês já cobrado: a conta que vem é a do outro.
    let mes = hoje().format("%Y-%m").to_string();
    sqlx::query("UPDATE cobrancas SET competencia=? WHERE id=10").bind(&mes).execute(cena.banco.pool()).await.unwrap();
    assert!(da(1).await.proximo.unwrap().competencia > mes);

    // Um preço de outro tipo na frente: a tela não finge que mudou.
    sqlx::query("UPDATE precos_atacado SET id = 500").execute(cena.banco.pool()).await.unwrap();
    sqlx::query("INSERT INTO precos_atacado (id,sistema_id,revenda_id,nome,preco_base,ordem,vigencia_inicio) VALUES (1,7,1,'Pacote',500,0,'2026-01-01')").execute(cena.banco.pool()).await.unwrap();
    assert!(preco(100).await.unwrap_err().contains("«Pacote»"));
    let p = &da(1).await.produtos[0];
    assert_eq!((p.preco, p.outro_preco.as_deref()), (None, Some("Pacote")));
}
