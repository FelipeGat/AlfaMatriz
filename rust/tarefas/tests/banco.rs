//! Contra um MySQL de verdade, com as tabelas que as migrações do Laravel criam.
//! Sem `DB_HOST` (o `testar-local --mysql` define), estes testes se declaram pulados.

use std::time::Duration;

use sqlx::mysql::MySqlConnectOptions;
use sqlx::{AssertSqlSafe, Executor};
use tarefas::ao_vivo::{Publicador, vigiar};
use tarefas::banco::{Banco, Recorte};
use tarefas::dominio::*;
use tarefas::sessao::Quem;

/// Cada teste no seu banco: rodam ao mesmo tempo.
async fn preparar(nome: &str) -> Option<Banco> {
    let host = std::env::var("DB_HOST").ok()?;
    let env = |n: &str| std::env::var(n).unwrap();
    let opcoes = MySqlConnectOptions::new()
        .host(&host)
        .port(env("DB_PORT").parse().unwrap())
        .username(&env("DB_USERNAME"))
        .password(&env("DB_PASSWORD"));
    let nome = format!("{}_{nome}", env("DB_DATABASE"));
    let raiz = Banco::ligar(opcoes.clone()).await.unwrap();
    raiz.pool()
        .execute(AssertSqlSafe(format!("CREATE DATABASE IF NOT EXISTS `{nome}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")))
        .await
        .unwrap();
    let banco = Banco::ligar(opcoes.database(&nome)).await.unwrap();
    // As chaves estrangeiras apontam para tabelas que não importam aqui.
    let mut c = banco.pool().acquire().await.unwrap();
    c.execute("SET FOREIGN_KEY_CHECKS=0").await.unwrap();
    let estrutura = include_str!("../banco/estrutura.sql");
    for tabela in estrutura.split("CREATE TABLE `").skip(1).filter_map(|t| t.split('`').next()) {
        c.execute(AssertSqlSafe(format!("DROP TABLE IF EXISTS `{tabela}`"))).await.unwrap();
    }
    c.execute(sqlx::raw_sql(estrutura)).await.unwrap();
    c.execute(sqlx::raw_sql(
        "INSERT INTO users (id,name,email,password) VALUES (1,'Ana','a@x','x'),(2,'Bia','b@x','x'),(3,'Caio','c@x','x');
         INSERT INTO sistemas (id,nome,slug) VALUES (7,'AlfaGym','alfagym');
         INSERT INTO tarefas (id,titulo,tipo,prioridade,status,criado_por_id,responsavel_id,sistema_id,created_at,updated_at,
                              retorno_de,pergunta_em,pergunta_para_id,rodadas,tarefa_pai_id,deleted_at,arquivada_em,versao_producao) VALUES
           (1,'No staging','bug','alta','em_staging',1,2,7,'2026-12-20 10:00:00','2026-12-21 10:00:00',NULL,'2026-12-21 09:00:00',1,2,NULL,NULL,NULL,NULL),
           (2,'Voltou','desenvolvimento','media','em_desenvolvimento',1,2,NULL,'2026-12-20 10:00:00','2026-12-20 10:00:00','em_testes',NULL,NULL,0,1,NULL,NULL,NULL),
           (3,'Encerrada','operacional','media','concluida',1,2,NULL,NOW(),NOW(),NULL,NULL,NULL,0,1,NULL,NULL,NULL),
           (4,'Apagada','bug','media','backlog',1,2,NULL,NOW(),NOW(),NULL,NULL,NULL,0,NULL,NOW(),NULL,NULL),
           (5,'Arquivada','bug','media','backlog',1,2,NULL,NOW(),NOW(),NULL,NULL,NULL,0,NULL,NULL,NOW(),NULL);
         INSERT INTO tarefa_eventos (id,tarefa_id,user_id,apontado_id,para_status,motivo,entrou_em,saiu_em) VALUES
           (10,1,1,NULL,'em_staging',NULL,'2026-12-20 11:00:00','2026-12-20 12:00:00'),
           (11,1,1,2,'em_staging','segunda passagem','2026-12-21 08:30:00',NULL);
         INSERT INTO tarefa_relatorios_teste (tarefa_id,user_id,tarefa_evento_id,aprovado) VALUES (1,2,10,0);
         INSERT INTO tarefa_itens (tarefa_id,texto,feito,ordem) VALUES (1,'um',1,0),(1,'dois',0,1);
         INSERT INTO tarefa_comentarios (tarefa_id,autor_id,corpo,pergunta,created_at) VALUES
           (1,2,'Pode subir?',1,'2026-12-21 09:00:00'),(1,1,'palavra-rara',0,'2026-12-21 09:30:00');
         INSERT INTO tarefa_anexos (tarefa_id,nome_original,nome_arquivo,caminho,tamanho) VALUES (1,'print.png','a','a',1);",
    ))
    .await
    .unwrap();
    Some(banco)
}

/// 08:30 em São Paulo (UTC-3).
const ENTROU: Instante = 1_797_852_600;

#[tokio::test]
async fn le_do_banco_o_mesmo_que_a_tela_do_php_mostra() {
    let Some(banco) = preparar("quadro").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    assert_eq!(chrono::DateTime::from_timestamp(ENTROU, 0).unwrap().to_rfc3339(), "2026-12-21T11:30:00+00:00");

    let q = banco.quadro().await.unwrap();
    // Encerrada, apagada e arquivada não aparecem.
    assert_eq!(q.tarefas.keys().copied().collect::<Vec<_>>(), [1, 2]);

    let t = &q.tarefas[&1];
    assert_eq!((t.etapa, t.tipo, t.prioridade), (Etapa::EmStaging, Tipo::Bug, Prioridade::Alta));
    assert_eq!(t.entrou_em, ENTROU);
    assert_eq!((t.apontado, t.sistema, t.responsavel), (Some(2), Some(7), Some(2)));
    // A reprovação é da passagem anterior: nesta ainda não há veredito.
    assert_eq!(t.veredito, None);
    assert_eq!(t.itens, Some(Progresso { feitos: 1, total: 2 }));
    assert_eq!(t.subtarefas, Some(Progresso { feitos: 1, total: 2 }));
    assert_eq!((t.comentarios, t.anexos), (2, 1));
    let p = t.pergunta.as_ref().unwrap();
    assert_eq!((p.para, p.rodada, p.texto.as_deref()), (Some(1), 2, Some("Pode subir?")));

    let volta = &q.tarefas[&2];
    assert_eq!(volta.retorno.as_ref().unwrap().rotulo, "Voltou de Em testes");
    assert_eq!(volta.mae.as_ref().unwrap().titulo, "No staging");
    // Sem evento nenhum, conta a partir da criação.
    assert_eq!(volta.entrou_em, volta.criada_em);

    let ana = Quem { id: 1, ler: true, ..Quem::default() };
    let d = banco.detalhe(1, &ana).await.unwrap().unwrap();
    assert_eq!((d.itens.len(), d.comentarios.len(), d.eventos.len()), (2, 2, 2));
    assert!(banco.detalhe(5, &ana).await.unwrap().is_some(), "arquivada também abre");
    assert!(banco.detalhe(4, &ana).await.unwrap().is_none(), "apagada não abre");
    // Quem não participa e não faz triagem abre a tarefa, mas não lê a conversa.
    let estranho = Quem { id: 99, ler: true, ..Quem::default() };
    let d = banco.detalhe(1, &estranho).await.unwrap().unwrap();
    assert!(!d.conversa && d.comentarios.is_empty());
    // O card segue a mesma porta: a prévia é a última mensagem, e só de quem pode ler.
    let previas = banco.conversas(&ana).await.unwrap().previas;
    assert_eq!((previas.len(), previas[&1].autor, previas[&1].texto.as_str()), (1, Some(1), "palavra-rara"));
    let mut caio = Quem { id: 3, ler: true, ..Quem::default() };
    assert!(banco.conversas(&caio).await.unwrap().previas.is_empty(), "quem está de fora não vê a prévia");
    caio.triar = true;
    let lista = banco.conversas(&caio).await.unwrap();
    assert!(lista.conversas.is_empty() && lista.previas.contains_key(&1), "a triagem lê sem entrar na lista");

    let achado = |onde: &str| [tarefas::banco::Achado { id: 1, onde: onde.into() }];
    assert_eq!(banco.buscar("palavra-rara", &Recorte::Quadro).await.unwrap(), achado("conversa"));
    assert_eq!(banco.buscar("segunda passagem", &Recorte::Quadro).await.unwrap(), achado("historico"));
    assert_eq!(banco.buscar("print.png", &Recorte::Quadro).await.unwrap(), achado("anexo"));
    assert!(banco.buscar("' OR 1=1 -- ", &Recorte::Quadro).await.unwrap().is_empty());

    // Alguém grava pelo PHP, e o quadro aberto fica sabendo.
    let publicador = std::sync::Arc::new(Publicador::novo(q));
    let mut rx = publicador.assinar();
    rx.borrow_and_update();
    tokio::spawn(vigiar(banco.clone(), publicador));
    tokio::time::sleep(Duration::from_millis(1500)).await;
    banco
        .pool()
        .execute("INSERT INTO tarefa_relatorios_teste (tarefa_id,user_id,tarefa_evento_id,aprovado) VALUES (1,2,11,1)")
        .await
        .unwrap();
    let gravou = std::time::Instant::now();
    tokio::time::timeout(Duration::from_secs(5), rx.changed()).await.expect("o aviso não chegou").unwrap();
    eprintln!("aviso do banco até o quadro: {:?}", gravou.elapsed());
    assert_eq!(rx.borrow().tarefas[&1].veredito, Some(Veredito { aprovado: true, por: Some(2) }));
}

#[tokio::test]
async fn separa_o_que_o_vigia_de_logs_abriu() {
    let Some(banco) = preparar("origem").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "INSERT INTO users (id,name,email,password,deleted_at) VALUES (9,'Vigia de logs','vigia-de-logs@alfamatriz.interno','x',NOW());
             INSERT INTO tarefas (id,titulo,tipo,prioridade,status,criado_por_id,created_at,updated_at) VALUES
               (20,'Erro do log','bug','media','backlog',9,NOW(),NOW()),(21,'Erro resolvido','bug','media','concluida',9,NOW(),NOW())",
        ))
        .await
        .unwrap();
    let q = banco.quadro().await.unwrap();
    assert!(q.tarefas[&20].do_vigia && !q.tarefas[&1].do_vigia && !q.tarefas[&2].do_vigia);

    for (origem, esperadas) in [("vigia", vec![21]), ("pessoas", vec![3]), ("marte", vec![3, 21])] {
        let f = tarefas::banco::FiltroDoHistorico { origem: origem.into(), ..Default::default() };
        let mut ids: Vec<Id> = banco.historico(&f).await.unwrap().tarefas.iter().map(|e| e.tarefa.id).collect();
        ids.sort();
        assert_eq!(ids, esperadas, "{origem}");
    }
}

#[tokio::test]
async fn historico_pela_data() {
    let Some(banco) = preparar("datas").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    // A 30 reabriu e encerrou de novo em dezembro; a 31 foi editada depois de encerrada; a 32 não tem linha do tempo.
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "DELETE FROM tarefas WHERE id = 3;
             INSERT INTO tarefas (id,titulo,tipo,prioridade,status,criado_por_id,created_at,updated_at) VALUES
               (30,'Reaberta','bug','media','concluida',1,'2026-10-01 08:00:00','2026-12-05 09:00:00'),
               (31,'Editada depois','bug','media','cancelada',1,'2026-11-01 00:00:00','2026-12-20 09:00:00'),
               (32,'Antiga','bug','media','concluida',1,'2026-11-30 23:59:59','2026-12-31 23:59:59');
             INSERT INTO tarefa_eventos (tarefa_id,para_status,entrou_em) VALUES
               (30,'concluida','2026-11-12 09:00:00'),(30,'concluida','2026-12-05 09:00:00'),(31,'cancelada','2026-11-30 23:59:59')",
        ))
        .await
        .unwrap();
    for (data, de, ate, esperadas) in [
        ("encerrada", "2026-11-01", "2026-11-30", vec![31]),
        ("encerrada", "2026-12-01", "2026-12-31", vec![30, 32]),
        ("encerrada", "", "2026-12-05", vec![30, 31]),
        ("criada", "2026-11-01", "2026-11-30", vec![31, 32]),
        ("criada", "2026-11-02", "", vec![32]),
        ("criada", "2026-02-31", "ontem", vec![30, 31, 32]),
        ("prazo", "2026-11-01", "2026-11-30", vec![30, 31, 32]),
    ] {
        let f = tarefas::banco::FiltroDoHistorico { data: data.into(), data_de: de.into(), data_ate: ate.into(), ..Default::default() };
        let h = banco.historico(&f).await.unwrap();
        let mut ids: Vec<Id> = h.tarefas.iter().map(|e| e.tarefa.id).collect();
        ids.sort();
        assert_eq!((ids, h.total as usize), (esperadas.clone(), esperadas.len()), "{data} {de} {ate}");
        if let Some(e) = h.tarefas.iter().find(|e| e.tarefa.id == 31) {
            // A data da coluna é a do encerramento, e não a da última edição.
            assert_eq!(e.encerrada_em - e.tarefa.criada_em, e.ciclo);
        }
    }
}

#[tokio::test]
async fn o_sino_de_cada_pessoa() {
    let Some(banco) = preparar("sino").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "INSERT INTO notificacoes (id,destinatario_id,tipo,nivel,sonora,icone,titulo,meta,rota,tarefa_id,lida_em,created_at) VALUES
               (1,1,'pergunta','atencao',1,'duvida','Bia perguntou','#1','https://velho/tarefas',1,NULL,'2026-12-21 08:30:00'),
               (2,1,'prazo','critico',0,'clock','Dois prazos hoje','','https://velho/tarefas?esperando=1',NULL,NOW(),NOW()),
               (3,2,'x','marca',0,'bell','De outra pessoa',NULL,NULL,NULL,NULL,NOW()),
               (4,1,'cobranca','marca',0,'bell','Outra tela',NULL,'https://velho/cobrancas',NULL,NULL,NOW())",
        ))
        .await
        .unwrap();
    let mut ana = Quem { id: 1, ler: true, ..Quem::default() };
    let s = banco.sino(&ana).await.unwrap();
    assert_eq!((s.nao_lidos, s.ultimo, s.ultimo_sonoro), (2, 4, 1));
    let [outra, prazo, pergunta] = &s.avisos[..] else { panic!("esperava 3 avisos") };
    // O que é do quadro se resolve aqui; o resto, no AlfaMatriz.
    assert_eq!((outra.caminho.as_deref(), outra.tarefa), (Some("/notificacoes/4/abrir"), None));
    assert_eq!((prazo.caminho.as_deref(), prazo.espera, prazo.lido, prazo.tom), (None, true, true, "crit"));
    assert_eq!((pergunta.tarefa, pergunta.em, pergunta.meta.as_deref()), (Some(1), Some(ENTROU), Some("#1")));

    ana.leituras.insert("secretario".into());
    let s = banco.sino(&ana).await.unwrap();
    assert_eq!(s.avisos[2].caminho.as_deref(), Some("/secretario/acompanhamentos?notificacao=1#notificacoes"));

    assert!(!banco.dar_por_lido(1, Some(3)).await.unwrap(), "o de outra pessoa não existe para ela");
    assert!(banco.dar_por_lido(1, Some(1)).await.unwrap());
    assert!(banco.dar_por_lido(1, Some(1)).await.unwrap(), "de novo não é erro");
    assert_eq!(banco.sinos().await.unwrap()[&1], (1, 4));
    banco.dar_por_lido(1, None).await.unwrap();
    let sinos = banco.sinos().await.unwrap();
    assert_eq!((sinos[&1], sinos[&2]), ((0, 4), (1, 3)));
}

#[tokio::test]
async fn a_agenda_marca_remarca_e_desmarca() {
    use tarefas::acoes::{Acao, Casa, Erro};
    use tarefas::sessao::NaAgenda;

    let Some(banco) = preparar("agenda").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    let dia = |d: &str| d.parse::<chrono::NaiveDate>().unwrap();
    let casa = std::sync::Arc::new(Casa { url: "https://velho".into(), ..Casa::default() });
    let ana = Quem { id: 1, nome: "Ana".into(), ler: true, ..Quem::default() };
    let acao = async |quem: &Quem| Acao::nova(&banco, quem.clone(), casa.clone()).await.unwrap();
    let m = |j: serde_json::Value| serde_json::from_value::<tarefas::agenda::Marcacao>(j).unwrap();
    let vazia = banco.marca_da_agenda().await.unwrap();

    let mut a = acao(&ana).await;
    let dados = serde_json::json!({"titulo": " Virada ", "categoria": "deploy", "sistema": 7, "tarefa": 1, "data": "2027-01-31",
        "hora": "23:00", "duracao_horas": 2.5, "pessoas": [2, 1, 2]});
    let (id, quando) = a.marcar(m(dados.clone())).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(quando, "31/01, 23:00–01:30");
    let marca = banco.marca_da_agenda().await.unwrap();
    assert_ne!(marca, vazia);

    // Aparece nos dois dias que toca, e só neles.
    for (d, n) in [("2027-01-30", 0), ("2027-01-31", 1), ("2027-02-01", 1), ("2027-02-02", 0)] {
        assert_eq!(banco.agenda(dia(d), dia(d)).await.unwrap().compromissos.len(), n, "{d}");
    }
    let f = banco.agenda(dia("2027-01-01"), dia("2027-02-28")).await.unwrap();
    let c = &f.compromissos[0];
    assert_eq!((c.titulo.as_str(), c.hora.as_str(), c.hora_fim.as_str(), c.data_fim), ("Virada", "23:00", "01:30", dia("2027-02-01")));
    assert_eq!((c.duracao_horas, c.sistema, &c.pessoas[..], &f.com_reuniao[..]), (Some(2.5), Some(7), &[1, 2][..], &[1][..]));

    // Quem só participa não mexe; quem faz triagem, sim.
    let mut bia = Quem { id: 2, nome: "Bia".into(), ler: true, ..Quem::default() };
    assert!(matches!(acao(&bia).await.desmarcar(id).await, Err(Erro::Proibido(_))));
    assert!(matches!(acao(&bia).await.remarcar(id, m(dados.clone())).await, Err(Erro::Proibido(_))));
    bia.triar = true;

    // O lembrete já enviado só vale de novo se a hora mudou. A troca de pessoas muda a marca sozinha.
    let lembrete = async || sqlx::query_scalar::<_, i64>("SELECT COUNT(lembrete_enviado_em) FROM compromissos").fetch_one(banco.pool()).await.unwrap();
    banco.pool().execute("UPDATE compromissos SET lembrete_enviado_em = NOW()").await.unwrap();
    let mut outro = dados.clone();
    outro["pessoas"] = serde_json::json!([1, 3]);
    let mut a = acao(&bia).await;
    a.remarcar(id, m(outro.clone())).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(lembrete().await, 1);
    assert_ne!(banco.marca_da_agenda().await.unwrap(), marca);
    outro["hora"] = "22:00".into();
    outro["categoria"] = "interna".into();
    let mut a = acao(&bia).await;
    a.remarcar(id, m(outro)).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(lembrete().await, 0);
    let c = banco.agenda(dia("2027-01-31"), dia("2027-01-31")).await.unwrap().compromissos.remove(0);
    assert_eq!((c.sistema, &c.pessoas[..]), (None, &[1, 3][..]), "sistema é só da janela de manutenção");

    // O detalhe da tarefa traz a reunião só para quem vê a Agenda.
    assert!(banco.detalhe(1, &ana).await.unwrap().unwrap().reunioes.is_empty());
    let ve = Quem { agenda: NaAgenda { ler: true, ..NaAgenda::default() }, ..ana.clone() };
    assert_eq!(banco.detalhe(1, &ve).await.unwrap().unwrap().reunioes.len(), 1);

    let mut a = acao(&ana).await;
    a.desmarcar(id).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(banco.marca_da_agenda().await.unwrap(), vazia);
    assert!(matches!(acao(&ana).await.desmarcar(id).await, Err(Erro::NaoAchou(_))));
    let avisos: Vec<(u64, String, String)> = sqlx::query_as("SELECT destinatario_id, titulo, rota FROM notificacoes ORDER BY id")
        .fetch_all(banco.pool())
        .await
        .unwrap();
    let rota = "https://velho/agenda?em=2027-01-31".to_owned();
    let esperados = [(2, "marcou"), (1, "remarcou"), (3, "remarcou"), (1, "remarcou"), (3, "remarcou"), (3, "desmarcou")];
    assert_eq!(avisos, esperados.map(|(p, v)| (p, format!("Alguém {v} \"Virada\""), rota.clone())));

    // No sino, o aviso abre a Agenda daqui; quem não a vê continua indo pelo AlfaMatriz.
    let caio = |ler| Quem { id: 3, ler: true, agenda: NaAgenda { ler, ..NaAgenda::default() }, ..Quem::default() };
    let a = &banco.sino(&caio(true)).await.unwrap().avisos[0];
    assert_eq!((a.dia, a.tarefa, a.caminho.is_none()), (Some(dia("2027-01-31")), None, true));
    assert!(banco.sino(&caio(false)).await.unwrap().avisos[0].caminho.is_some());

    // O prazo pela Agenda: só o responsável, e só se ninguém mexeu antes.
    let prazo = |p: &str| Some(p.to_owned());
    assert!(matches!(acao(&caio(true)).await.remarcar_prazo(1, prazo("2027-02-01"), None).await, Err(Erro::Proibido(_))));
    let mut a = acao(&bia).await;
    a.remarcar_prazo(1, prazo("2027-02-01"), None).await.unwrap();
    a.valer().await.unwrap();
    assert!(matches!(acao(&bia).await.remarcar_prazo(1, prazo("2027-02-03"), None).await, Err(Erro::Regra(_))));
}

#[tokio::test]
async fn os_alertas_que_o_alfamonitor_mandou() {
    let Some(banco) = preparar("alertas").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    let api = tarefas::monitor::Api::do_ambiente(|n| (n == "ALFAMONITOR_URL").then(|| "https://monitor.exemplo/".into())).unwrap();
    let ler = async |r: tarefas::monitor::Recorte, hostinger| banco.alertas_do_monitor(&r, hostinger, &api).await.unwrap();
    let vazio = ler(Default::default(), true).await;
    assert!(vazio.ultimo_recebido.is_none() && !vazio.ligado && vazio.total == 0);

    let mut c = banco.pool().acquire().await.unwrap();
    c.execute("SET FOREIGN_KEY_CHECKS=0, time_zone='-03:00'").await.unwrap();
    c.execute(sqlx::raw_sql(
        "UPDATE sistemas SET monitor_token_hash='x' WHERE id=7;
         INSERT INTO monitor_alertas (id,kind,entity,title,severity,body,link,aberto,caiu_em,ultimo_aviso_em,created_at,updated_at) VALUES
           (1,'device','gym:1','Catraca','critical','Parou de responder','/devices',1,NOW()-INTERVAL 2 DAY,NOW(),NOW(),NOW()),
           (2,'monitor','alfagym','AlfaGym','warning',NULL,NULL,0,NULL,NOW(),NOW(),NOW()),
           (3,'hostinger','venc:1','VPS','critical','Vence em 3 dias',NULL,1,NOW(),NOW(),NOW(),NOW());
         INSERT INTO monitor_eventos (id,event_id,monitor_alerta_id,resolved,derived,aplicado,severity,title,body,incident_id,ocorreu_em,created_at,updated_at) VALUES
           (1,1,1,0,0,1,'critical','x','Caiu',NULL,NOW()-INTERVAL 2 DAY,NOW(),NOW()),
           (2,2,1,0,1,1,'critical','x','Continua',NULL,NOW()-INTERVAL 1 DAY,NOW(),NOW()),
           (3,3,2,0,0,1,'warning','x','Lento',NULL,NOW()-INTERVAL 5 HOUR,NOW(),NOW()),
           (4,4,2,1,0,1,'warning','x','Voltou',3,NOW()-INTERVAL 2 HOUR,NOW(),NOW()),
           (5,5,2,0,0,0,'warning','x','Atrasado',NULL,NOW()-INTERVAL 40 DAY,NOW(),NOW()),
           (6,6,3,0,0,1,'critical','x','Vence',NULL,NOW(),NOW(),NOW());",
    ))
    .await
    .unwrap();

    let a = ler(Default::default(), true).await;
    assert!(a.ligado && a.ultimo_recebido.is_some());
    assert_eq!((a.fora, a.criticos, a.quedas_7d, a.voltas_24h, a.total), (2, 2, 3, 1, 4), "{a:?}");
    let catraca = a.abertos.iter().find(|x| x.id == 1).unwrap();
    assert_eq!(catraca.o_que.link.as_deref(), Some("https://monitor.exemplo/devices"));
    let volta = a.eventos.iter().find(|e| e.voltou).unwrap();
    assert_eq!(volta.em.unwrap() - volta.caiu_em.unwrap(), 3 * 3600);

    let sem = ler(Default::default(), false).await;
    assert_eq!((sem.fora, sem.criticos, sem.quedas_7d, sem.total), (1, 1, 2, 3), "vencimento da Hostinger tem permissão própria");
    let so_dele = ler(tarefas::monitor::Recorte { kind: "monitor".into(), periodo: "90".into(), ..Default::default() }, true).await;
    assert_eq!((so_dele.abertos.len(), so_dele.total, so_dele.fora), (0, 3, 2), "os números de cima são do todo");
    assert!(so_dele.eventos.iter().any(|e| e.fora_de_ordem));
    let com_lembrete = ler(tarefas::monitor::Recorte { lembretes: "1".into(), ..Default::default() }, true).await;
    assert_eq!(com_lembrete.total, 5);
}

#[tokio::test]
async fn a_manutencao_le_o_que_o_vigia_e_os_changelogs_gravaram() {
    let Some(banco) = preparar("manutencao").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    use tarefas::manutencao::Recorte;
    let vazia = banco.erros_do_vigia(&Recorte::default()).await.unwrap();
    assert!(vazia.sistemas.is_empty() && vazia.erros.is_empty() && vazia.numeros.vigiados == 0);
    assert_eq!(banco.atualizacoes(&Recorte { pagina: "9".into(), ..Default::default() }).await.unwrap().pagina, 1);

    let mut c = banco.pool().acquire().await.unwrap();
    c.execute("SET FOREIGN_KEY_CHECKS=0, @a = UTC_TIMESTAMP() - INTERVAL 3 HOUR").await.unwrap();
    c.execute(sqlx::raw_sql(
        "UPDATE sistemas SET vigia_token_hash='x' WHERE id=7;
         INSERT INTO sistemas (id,nome,slug,vigia_token_hash) VALUES (8,'AlfaHome','alfahome','y'),(9,'Sem vigia','sem',NULL);
         INSERT INTO vigia_erros (id,sistema_id,ambiente,assinatura,padrao,nivel,excecao,mensagem,trecho,primeira_vez,ultima_vez,total,tarefa_id,ignorado,pico_avisado_em) VALUES
           (1,7,'producao','a','Pedido {n} sumiu','ERROR','App\\\\Erro','Pedido 5 sumiu',NULL,@a-INTERVAL 40 DAY,@a,90,1,0,@a-INTERVAL 2 DAY),
           (2,7,'staging','b','lento','WARN',NULL,'lento','#0 /app/vendor/x.php(1)\\n#1 /var/www/_run.php(3)',@a,@a-INTERVAL 1 HOUR,3,4,1,@a-INTERVAL 9 DAY),
           (3,7,'producao','c','calmo','ERROR',NULL,'calmo',NULL,@a,@a-INTERVAL 2 HOUR,1,NULL,0,NULL);
         INSERT INTO vigia_ignorados (id,sistema_id,padrao) VALUES (1,NULL,'/var/www/_run.php'),(2,7,'LENTO');
         INSERT INTO vigia_erros_horas (vigia_erro_id,hora,total) VALUES
           (1,TIMESTAMP(DATE(@a)),4),(1,TIMESTAMP(DATE(@a))-INTERVAL 3 DAY,9),(1,TIMESTAMP(DATE(@a))-INTERVAL 2 DAY,9),(1,TIMESTAMP(DATE(@a))-INTERVAL 7 DAY,500);
         UPDATE tarefas SET versao_producao='v1', sistema_id=7 WHERE id IN (2,3);
         INSERT INTO atualizacoes (id,sistema_id,data,versao,titulo,texto,chave,origem,registrado_por_id,created_at) VALUES
           (1,7,'2026-12-20','v1','Um','<b>a</b>\\n---\\nb','a','script',1,'2026-12-20 14:05:00'),
           (2,7,'2026-12-20',NULL,'','só','b','script',1,'2026-12-21 09:00:00'),
           (3,8,'2026-12-01','v1','Velho','x','c','importado',NULL,'2026-12-20 10:00:00');
         INSERT INTO atualizacao_tarefa (atualizacao_id,tarefa_id) VALUES (1,4),(1,2);
         INSERT INTO compromissos (id,titulo,categoria,data,hora,data_fim,hora_fim,tarefa_id,sistema_id,criado_por_id) VALUES
           (1,'Já foi','deploy',DATE(@a)-INTERVAL 1 DAY,'09:00',DATE(@a)-INTERVAL 1 DAY,'10:00',NULL,7,1),
           (2,'Agora','deploy',DATE(@a)-INTERVAL 1 DAY,'09:00',DATE(@a)+INTERVAL 1 DAY,'10:00',1,NULL,1),
           (3,'Reunião','cliente',DATE(@a)+INTERVAL 1 DAY,'09:00',DATE(@a)+INTERVAL 1 DAY,'10:00',NULL,NULL,1);
         INSERT INTO compromisso_participantes (compromisso_id,user_id,data) VALUES (2,2,DATE(@a)),(2,1,DATE(@a));",
    ))
    .await
    .unwrap();

    let ler = async |sistema: &str, ambiente: &str, situacao: &str| {
        let r = Recorte { sistema: sistema.into(), ambiente: ambiente.into(), situacao: situacao.into(), ..Default::default() };
        banco.erros_do_vigia(&r).await.unwrap()
    };
    let e = ler("", "", "").await;
    assert_eq!((e.numeros.vigiados, e.numeros.ignorados, e.numeros.picos), (2, 1, 1));
    assert_eq!(e.sistemas.iter().map(|s| (s.id, s.quantos)).collect::<Vec<_>>(), [(7, 2), (8, 0)], "ligado e sem erro aparece; desligado, não");
    assert_eq!(e.erros.iter().map(|x| x.id).collect::<Vec<_>>(), [1, 3], "o mais recente primeiro");
    let um = &e.erros[0];
    assert_eq!((um.dias, um.total), ([0, 0, 0, 9, 9, 0, 4], 90));
    let cheia = um.hora_mais_cheia.as_ref().unwrap();
    assert_eq!((cheia.total, um.dias.iter().sum::<i64>()), (9, 22), "a de oito dias atrás fica de fora");
    assert!(um.pico_em.is_some() && um.tarefa.as_ref().unwrap().etapa == "Em staging");
    // O de sempre primeiro: entre duas horas iguais, a mais antiga.
    assert!(cheia.em < um.ultima_vez.unwrap() - 2 * 86_400);

    let calados = ler("7", "staging", "ignorados").await;
    assert_eq!(calados.erros.len(), 1);
    assert_eq!(calados.erros[0].regra, Some(2), "a regra do sistema vem antes da global");
    assert!(calados.erros[0].tarefa.as_ref().unwrap().excluida && calados.erros[0].pico_em.is_none());
    assert_eq!(e.regras.iter().map(|r| (r.id, r.calados)).collect::<Vec<_>>(), [(1, 1), (2, 1)], "a de caminho conta pelo rastro");
    assert_eq!(ler("8", "", "todos").await.erros.len(), 0);

    let a = banco.atualizacoes(&Recorte::default()).await.unwrap();
    assert_eq!(a.lista.iter().map(|x| x.id).collect::<Vec<_>>(), [2, 1, 3]);
    assert_eq!((a.lista[1].hora.as_deref(), a.lista[0].hora.as_deref(), a.lista[2].hora.as_deref()), (Some("14:05"), None, None));
    assert_eq!(a.lista[1].tarefas.iter().map(|t| (t.id, t.excluida)).collect::<Vec<_>>(), [(2, false), (3, false), (4, true)]);
    assert!(a.lista[2].tarefas.is_empty(), "a mesma versão em outro sistema não conta");
    assert_eq!((a.lista[1].partes.len(), a.lista[0].titulo.as_deref()), (2, None));
    assert_eq!(banco.atualizacoes(&Recorte { sistema: "8".into(), ..Default::default() }).await.unwrap().total, 1);

    let p = banco.programadas().await.unwrap();
    assert_eq!(p.len(), 1);
    assert_eq!((p[0].sistema, p[0].pessoas.clone()), (Some(7), vec!["Ana".to_owned(), "Bia".to_owned()]), "o sistema vem da tarefa");

    let marca = banco.marca_da_manutencao().await.unwrap();
    c.execute("UPDATE vigia_erros SET total=total+1 WHERE id=3").await.unwrap();
    assert_ne!(banco.marca_da_manutencao().await.unwrap(), marca);
}

#[tokio::test]
async fn regra_que_nao_se_entende_nao_solta_o_que_ja_estava_calado() {
    let Some(banco) = preparar("regras").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    use tarefas::acoes::{Acao, Casa};
    let mut c = banco.pool().acquire().await.unwrap();
    c.execute(sqlx::raw_sql(
        "SET FOREIGN_KEY_CHECKS=0;
         INSERT INTO vigia_erros (id,sistema_id,ambiente,assinatura,padrao,nivel,mensagem,primeira_vez,ultima_vez,ignorado) VALUES
           (1,7,'producao','a','um','ERROR','um',NOW(),NOW(),1),(2,7,'producao','b','dois','ERROR','dois',NOW(),NOW(),0);
         INSERT INTO vigia_ignorados (id,sistema_id,padrao) VALUES (1,7,'/(?R)?um/');",
    ))
    .await
    .unwrap();
    let marcas = async || sqlx::query_scalar::<_, bool>("SELECT ignorado FROM vigia_erros ORDER BY id").fetch_all(banco.pool()).await.unwrap();
    let ana = Quem { id: 1, nome: "Ana".into(), ..Quem::default() };
    let nova = async || Acao::nova(&banco, ana.clone(), std::sync::Arc::new(Casa::default())).await.unwrap();

    let mut a = nova().await;
    a.ignorar(Some(" dois ".into()), None).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(marcas().await, [true, true]);
    let mut a = nova().await;
    let regra: Id = sqlx::query_scalar("SELECT id FROM vigia_ignorados WHERE padrao='dois'").fetch_one(banco.pool()).await.unwrap();
    a.deixar_de_ignorar(regra).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(marcas().await, [true, false]);
}

#[tokio::test]
async fn o_link_do_t3_e_de_uma_conta_so() {
    let Some(banco) = preparar("conversa_t3").await else {
        eprintln!("PULADO: sem MySQL");
        return;
    };
    use tarefas::acoes::{Acao, Campo, Casa};
    const LINK: &str = "https://app.t3.codes/threads/0a1b-2c3d/mcp%3Ae3ba0367";
    let base = Quem { ler: true, editar: true, triar: true, admin: true, ..Quem::default() };
    let dono = Quem { id: 1, email: "RossinideSouza06@gmail.com".into(), ..base.clone() };
    let outro = Quem { id: 2, email: "b@x".into(), ..base };
    let gravar = async |quem: &Quem, link: Option<&str>| {
        let mut a = Acao::nova(&banco, quem.clone(), std::sync::Arc::new(Casa::default())).await.unwrap();
        let campo = Campo { conversa_t3: Some(link.map(str::to_owned)), ..Campo::default() };
        a.atualizar(2, campo).await.map_err(|_| ())?;
        a.valer().await.map_err(|_| ())
    };
    let gravado = async || sqlx::query_scalar::<_, Option<String>>("SELECT conversa_t3 FROM tarefas WHERE id=2").fetch_one(banco.pool()).await.unwrap();

    // Um bug antigo, sem relato nem responsável: ligar a conversa não cobra nada e não muda de coluna.
    sqlx::query("UPDATE tarefas SET tipo='bug', status='backlog', responsavel_id=NULL WHERE id=2").execute(banco.pool()).await.unwrap();

    gravar(&outro, Some(LINK)).await.unwrap();
    assert_eq!(gravado().await, None, "de quem não vê, é ignorado");
    for ruim in ["javascript:alert(1)", "https://exemplo.com/threads/a/b", "https://app.t3.codes/threads/a", "https://app.t3.codes/threads/a/b?x"] {
        assert!(gravar(&dono, Some(ruim)).await.is_err(), "{ruim}");
    }
    gravar(&dono, Some(LINK)).await.unwrap();
    assert_eq!(gravado().await.as_deref(), Some(LINK));
    let etapa: String = sqlx::query_scalar("SELECT status FROM tarefas WHERE id=2").fetch_one(banco.pool()).await.unwrap();
    assert_eq!(etapa, "backlog");

    let ver = async |q: &Quem| {
        let d = serde_json::to_string(&banco.detalhe(2, q).await.unwrap().unwrap()).unwrap();
        let l = serde_json::to_string(&banco.conversas(q).await.unwrap()).unwrap();
        (d, l)
    };
    let (d, l) = ver(&dono).await;
    assert!(d.contains(LINK) && l.contains(LINK));
    let (d, l) = ver(&outro).await;
    assert!(!d.contains("t3") && !l.contains("t3"), "o outro administrador não vê nem o campo");
    // O quadro é o mesmo para todas as telas, e a auditoria é lida por outros.
    assert!(!serde_json::to_string(&banco.quadro().await.unwrap().tarefas[&2]).unwrap().contains("t3.codes"));
    let rastro: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM auditorias WHERE CAST(alteracoes AS CHAR) LIKE '%t3%'").fetch_one(banco.pool()).await.unwrap();
    assert_eq!(rastro, 0);

    gravar(&dono, None).await.unwrap();
    assert_eq!(gravado().await, None);
}

#[tokio::test]
async fn projetos_ritmo_e_historia() {
    let Some(banco) = preparar("projetos").await else { return };
    // Oito é inativo e nove é da VixCard: nenhum dos dois é projeto da casa.
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "SET @hoje = DATE(UTC_TIMESTAMP() - INTERVAL 3 HOUR);
             INSERT INTO sistemas (id,nome,slug,ativo,natureza) VALUES (8,'Parado','parado',0,'produto'),(9,'Vix','vix',1,'vixcard'),(10,'Interno','interno',1,'interno');
             INSERT INTO tarefas (id,titulo,tipo,prioridade,status,criado_por_id,responsavel_id,sistema_id,created_at,updated_at,deleted_at,arquivada_em) VALUES
               (20,'Hoje','bug','media','concluida',1,2,7,@hoje,@hoje,NULL,NULL),
               (21,'Seis dias','bug','media','concluida',1,2,7,@hoje,@hoje,NULL,NULL),
               (22,'Sete dias','bug','media','concluida',1,2,7,@hoje,@hoje,NULL,NULL),
               (23,'55 dias','bug','media','concluida',1,2,7,@hoje,@hoje,NULL,NULL),
               (24,'56 dias','bug','media','concluida',1,2,7,@hoje,@hoje,NULL,NULL),
               (25,'Apagada','bug','media','concluida',1,2,7,@hoje,@hoje,@hoje,NULL),
               (26,'Arquivada','bug','media','concluida',1,2,7,@hoje,@hoje,NULL,@hoje),
               (27,'Cancelada','bug','media','cancelada',1,2,7,@hoje,@hoje,NULL,NULL),
               (28,'Do inativo','bug','media','concluida',1,2,8,@hoje,@hoje,NULL,NULL);
             INSERT INTO tarefa_eventos (tarefa_id,user_id,para_status,entrou_em) VALUES
               (20,1,'concluida',@hoje + INTERVAL 10 MINUTE),(21,1,'concluida',@hoje - INTERVAL 6 DAY),(22,1,'concluida',@hoje - INTERVAL 7 DAY + INTERVAL 23 HOUR),
               (23,1,'concluida',@hoje - INTERVAL 55 DAY),(24,1,'concluida',@hoje - INTERVAL 56 DAY),(25,1,'concluida',@hoje),(26,1,'concluida',@hoje),(27,1,'cancelada',@hoje),(28,1,'concluida',@hoje);
             INSERT INTO atualizacoes (id,sistema_id,titulo,data,versao,texto,chave) VALUES
               (11,7,'Velha','2026-12-01','v1','a','a'),(12,7,'Nova','2026-12-20','v3','b','b'),(1,7,'Mesmo dia, antes','2026-12-20','v2','c','c');
             INSERT INTO compromissos (id,titulo,categoria,data,hora,data_fim,hora_fim,criado_por_id,sistema_id,tarefa_id) VALUES
               (1,'Do sistema','cliente',@hoje + INTERVAL 2 DAY,'10:00','2099-01-01','11:00',1,7,NULL),
               (2,'Da tarefa','interna',@hoje + INTERVAL 1 DAY,'10:00','2099-01-01','11:00',1,NULL,1),
               (3,'Passado','interna',@hoje - INTERVAL 1 DAY,'10:00',@hoje - INTERVAL 1 DAY,'11:00',1,7,NULL),
               (4,'De outro','interna',@hoje,'10:00','2099-01-01','11:00',1,10,NULL);
             INSERT INTO secretario_reunioes (id,user_id,titulo,origem,mime,tamanho,sha256,sistema_id,created_at) VALUES
               (1,1,'Com a Bia','web','a',1,'a',7,@hoje),(2,1,'Só da Ana','web','a',1,'b',7,@hoje),(3,1,'De outro sistema','web','a',1,'c',10,@hoje);
             INSERT INTO secretario_reuniao_participantes (reuniao_id,user_id) VALUES (1,2),(1,1),(3,2);",
        ))
        .await
        .unwrap();
    let d = banco.projetos().await.unwrap();
    assert_eq!(d.projetos.iter().map(|p| p.id).collect::<Vec<_>>(), [7, 10]);
    let gym = &d.projetos[0];
    assert_eq!((gym.semanas, gym.concluidas), ([1, 0, 0, 0, 0, 0, 1, 2], 5));
    let no_ar = gym.no_ar.as_ref().unwrap();
    assert_eq!((no_ar.data.to_string().as_str(), no_ar.versao.as_deref()), ("2026-12-20", Some("v3")));
    assert_eq!((d.projetos[1].concluidas, &d.projetos[1].no_ar), (0, &None));

    let mut bia = Quem { id: 2, ler: true, ..Quem::default() };
    let h = banco.historia_do_projeto(7, &bia).await.unwrap().unwrap();
    assert_eq!(h.concluidas.iter().map(|t| t.id).collect::<Vec<_>>(), [20, 21, 22, 23, 24]);
    assert_eq!(h.publicadas.iter().map(|p| p.versao.as_deref().unwrap()).collect::<Vec<_>>(), ["v3", "v2", "v1"]);
    assert!(h.compromissos.is_empty(), "sem a Agenda, não vê os compromissos");
    assert_eq!(h.reunioes.iter().map(|r| r.titulo.as_str()).collect::<Vec<_>>(), ["Com a Bia"]);
    bia.agenda.ler = true;
    let h = banco.historia_do_projeto(7, &bia).await.unwrap().unwrap();
    assert_eq!(h.compromissos.iter().map(|c| c.id).collect::<Vec<_>>(), [2, 1]);
    for (quem, por) in [(1, "a própria não se compartilha"), (3, "quem não participou")] {
        assert!(banco.historia_do_projeto(7, &Quem { id: quem, ..bia.clone() }).await.unwrap().unwrap().reunioes.is_empty(), "{por}");
    }
    for fora in [8, 9, 999] {
        assert!(banco.historia_do_projeto(fora, &bia).await.unwrap().is_none());
    }
}
