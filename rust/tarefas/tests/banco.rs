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

#[tokio::test]
async fn receitas_baixa_caixa_e_o_caminho_de_volta() {
    let Some(banco) = preparar("receitas").await else { return };
    use tarefas::acoes::{Acao, Casa, Erro};
    use tarefas::receitas::{Baixa, BaixaDeVarias, Dados, Quando};
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "SET FOREIGN_KEY_CHECKS=0; SET @hoje = DATE(UTC_TIMESTAMP() - INTERVAL 3 HOUR);
             INSERT INTO contas_financeiras (id,nome,tipo,saldo,ativo) VALUES (1,'Banco','corrente',80,1),(2,'Caixa','caixa',0,1),(3,'Fechada','caixa',0,0);
             INSERT INTO movimentacoes_financeiras (id,conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES
               (1,1,'entrada','Antes',100,100,'2026-01-10'),(2,1,'saida','Aluguel',20,80,'2099-01-01'),(3,1,'entrada','Antiga',55.5,0,'2026-02-02');
             INSERT INTO revendas (id,nome,ativo) VALUES (5,'Sul',1);
             INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,conta_financeira_id,revenda_id,data_pagamento,valor_pago,mp_payment_id,mp_status) VALUES
               (1,'Uma',10.10,@hoje,'pendente','avulsa',1,5,NULL,NULL,NULL,NULL),
               (2,'Sem conta',20,'2020-01-01','pendente','avulsa',NULL,NULL,NULL,NULL,NULL,NULL),
               (3,'Cancelada',30,@hoje,'cancelado','avulsa',1,NULL,NULL,NULL,NULL,NULL),
               (4,'Antiga',55.5,'2026-02-01','pago','avulsa',1,NULL,'2026-02-02',55.5,NULL,NULL),
               (5,'Do boleto',70,'2026-02-01','pago','locacao_sistema',1,5,@hoje,70,'99','approved'),
               (6,'Paga sem entrada',9,'2026-02-01','pago','avulsa',1,NULL,'2026-02-09',9,NULL,NULL),
               (7,'Outra',5,'2027-06-01','pendente','avulsa',2,NULL,NULL,NULL,NULL,NULL);
             INSERT INTO cobranca_anexos (id,cobranca_id,tipo,nome_original,nome_arquivo,caminho,tamanho) VALUES (1,2,'nf','a.pdf','x.pdf','anexos/cobrancas/x.pdf',9);",
        ))
        .await
        .unwrap();
    let ana = Quem { id: 1, nome: "Ana".into(), ..Quem::default() };
    let nova = async || Acao::nova(&banco, ana.clone(), std::sync::Arc::new(Casa::default())).await.unwrap();
    let recusa = |r: Result<(), Erro>| assert!(r.is_err());
    let receita = async |id: Id| -> (String, Option<String>, Option<Id>) {
        sqlx::query_as("SELECT CAST(status AS CHAR), CAST(valor_pago AS CHAR), conta_financeira_id FROM cobrancas WHERE id=?").bind(id).fetch_one(banco.pool()).await.unwrap()
    };
    let caixa = async |conta: Id| -> (String, Vec<String>) {
        let saldo = sqlx::query_scalar("SELECT CAST(saldo AS CHAR) FROM contas_financeiras WHERE id=?").bind(conta).fetch_one(banco.pool()).await.unwrap();
        let linhas = sqlx::query_scalar("SELECT CONCAT(descricao,' ',saldo_resultante) FROM movimentacoes_financeiras WHERE conta_financeira_id=? ORDER BY data,id").bind(conta);
        (saldo, linhas.fetch_all(banco.pool()).await.unwrap())
    };
    let itens = async |mes: &str| {
        let hoje = tarefas::registro::agora().date();
        let r = banco.receitas(Quando { mes: mes.into(), ..Quando::default() }.periodo(hoje)).await.unwrap();
        let mut ids: Vec<Id> = r.itens.iter().map(|x| x.id).collect();
        ids.sort_unstable();
        (ids, r.marca)
    };
    let hoje = tarefas::registro::agora().format("%Y-%m-%d").to_string();
    // O que está em aberto vem sempre, de qualquer mês; o resto, pelo mês em que venceu ou foi recebido.
    let (ids, marca) = itens("").await;
    assert_eq!(ids, [1, 2, 3, 5, 7]);
    assert_eq!(itens("2026-02").await.0, [1, 2, 4, 5, 6, 7]);
    assert_eq!(itens("todos").await.0, [1, 2, 3, 4, 5, 6, 7]);

    // Receber menos: vale o que entrou, no dia que entrou, e os saldos seguintes se acertam.
    let mut a = nova().await;
    a.baixar_receita(1, Baixa { valor: Some(1000), data: Some("2026-02-01".into()), conta: None }).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(receita(1).await, ("pago".into(), Some("10.00".into()), Some(1)));
    assert_eq!(caixa(1).await, ("145.50".into(), vec!["Antes 100.00".into(), "Uma 110.00".into(), "Antiga 165.50".into(), "Aluguel 145.50".into()]));
    assert_ne!(itens("").await.1, marca);

    // Várias: uma que não pode derruba todas.
    for ids in [vec![2, 7, 3], vec![2, 7, 1], vec![2, 7, 999], vec![]] {
        let mut a = nova().await;
        assert!(a.baixar_receitas(BaixaDeVarias { ids, data: None, conta: Some(1) }).await.is_err());
        drop(a);
        assert_eq!((receita(2).await.0.as_str(), receita(7).await.0.as_str()), ("pendente", "pendente"));
    }
    let mut a = nova().await;
    assert!(a.baixar_receitas(BaixaDeVarias { ids: vec![2, 7], data: None, conta: None }).await.is_err(), "falta dizer a conta");
    drop(a);
    let mut a = nova().await;
    assert_eq!(a.baixar_receitas(BaixaDeVarias { ids: vec![2, 7, 2], data: None, conta: Some(1) }).await.ok(), Some(2));
    a.valer().await.unwrap();
    assert_eq!((receita(2).await.2, receita(7).await.2), (Some(1), Some(2)), "a conta de cada uma vale mais que a escolhida");
    assert_eq!((caixa(1).await.0.as_str(), caixa(2).await.0.as_str()), ("165.50", "5.00"));

    // Recusas: nada muda.
    let ontem_que_vem = "2099-01-01";
    for (id, b) in [
        (3, Baixa::default()),
        (1, Baixa::default()),
        (999, Baixa::default()),
        (7, Baixa { data: Some(ontem_que_vem.into()), ..Baixa::default() }),
    ] {
        recusa(nova().await.baixar_receita(id, b).await);
    }
    recusa(nova().await.excluir_receita(1).await.map(|_| ()));
    recusa(nova().await.cancelar_receita(1, true).await);
    recusa(nova().await.cancelar_receita(1, false).await);
    recusa(nova().await.mudar_receita(1, Dados { valor: Some(1), ..Dados::default() }).await);
    recusa(nova().await.mudar_receita(1, Dados { conta: Some(Some(2)), ..Dados::default() }).await);
    recusa(nova().await.desfazer_recebimento(5).await);
    recusa(nova().await.desfazer_recebimento(6).await);
    recusa(nova().await.desfazer_recebimento(3).await);

    // Desfazer: a nova se acha pela origem; a antiga, pelo que foi escrito.
    for id in [1, 4] {
        let mut a = nova().await;
        a.desfazer_recebimento(id).await.unwrap();
        a.valer().await.unwrap();
        assert_eq!(receita(id).await, ("pendente".into(), None, Some(1)));
    }
    assert_eq!(caixa(1).await, ("100.00".into(), vec!["Antes 100.00".into(), "Sem conta 120.00".into(), "Aluguel 100.00".into()]));
    recusa(nova().await.desfazer_recebimento(1).await);

    // Em aberto de novo, tudo se muda; a conta desativada só não entra numa receita nova.
    let mut a = nova().await;
    a.mudar_receita(1, Dados { valor: Some(1234), conta: Some(None), competencia: Some(Some("2026-11".into())), ..Dados::default() }).await.unwrap();
    a.cancelar_receita(1, true).await.unwrap();
    a.valer().await.unwrap();
    recusa(nova().await.baixar_receita(1, Baixa { conta: Some(1), ..Baixa::default() }).await);
    let mut a = nova().await;
    a.cancelar_receita(1, false).await.unwrap();
    a.valer().await.unwrap();
    recusa(nova().await.baixar_receita(1, Baixa::default()).await);
    recusa(nova().await.baixar_receita(1, Baixa { conta: Some(3), ..Baixa::default() }).await);
    recusa(nova().await.baixar_receita(1, Baixa { conta: Some(1), valor: Some(0), ..Baixa::default() }).await);
    let certa = Dados { descricao: Some(" Nova ".into()), tipo: Some("avulsa".into()), valor: Some(500), vencimento: Some(hoje), ..Dados::default() };
    for ruim in [
        Dados { descricao: Some(" ".into()), ..certa.clone() },
        Dados { valor: Some(0), ..certa.clone() },
        Dados { valor: Some(-5), ..certa.clone() },
        Dados { vencimento: Some("2026-02-30".into()), ..certa.clone() },
        Dados { tipo: Some("outro".into()), ..certa.clone() },
        Dados { tipo: None, ..certa.clone() },
        Dados { competencia: Some(Some("2026-13".into())), ..certa.clone() },
        Dados { conta: Some(Some(3)), ..certa.clone() },
        Dados { revenda: Some(Some(999)), ..certa.clone() },
        Dados { cliente: Some(Some(999)), ..certa.clone() },
    ] {
        assert!(nova().await.criar_receita(ruim.clone()).await.is_err(), "{ruim:?}");
    }
    let mut a = nova().await;
    let id = a.criar_receita(certa).await.unwrap();
    a.valer().await.unwrap();
    let mut a = nova().await;
    a.excluir_receita(id).await.unwrap();
    a.valer().await.unwrap();

    // Remover leva junto os arquivos. A de número 2 está recebida: antes, volta a ficar em aberto.
    let mut a = nova().await;
    a.desfazer_recebimento(2).await.unwrap();
    assert_eq!(a.excluir_receita(2).await.unwrap(), ["anexos/cobrancas/x.pdf"]);
    a.valer().await.unwrap();
    assert_eq!(caixa(1).await.0, "80.00");

    // Pagas em duas janelas ao mesmo tempo: uma entra, a outra é recusada.
    let juntas = async || {
        let mut a = nova().await;
        a.baixar_receita(1, Baixa { conta: Some(2), ..Baixa::default() }).await.map_err(|_| ())?;
        a.valer().await.map_err(|_| ())
    };
    let (x, y) = tokio::join!(juntas(), juntas());
    assert!(x.is_ok() != y.is_ok());
    assert_eq!(caixa(2).await.0, "17.34");

    // A ficha com todas as horas preenchidas, como na vida real.
    sqlx::query("UPDATE cobrancas SET created_at=NOW(), mp_emitido_em=NOW(), mp_conferido_em=NOW() WHERE id=5").execute(banco.pool()).await.unwrap();
    sqlx::query("INSERT INTO cobranca_anexos (cobranca_id,tipo,nome_original,nome_arquivo,caminho,tamanho,created_at) VALUES (5,'nf','b.pdf','b','b',9,NOW())").execute(banco.pool()).await.unwrap();
    let f = banco.ficha_da_receita(5, &ana).await.unwrap().unwrap();
    assert!(f.criada_em.is_some() && f.boleto_emitido_em.is_some() && f.boleto_conferido_em.is_some() && f.anexos[0].em.is_some());

    // O histórico só para quem vê a Auditoria, sem a conferência automática do boleto.
    sqlx::query("INSERT INTO auditorias (usuario_nome,recurso,acao,auditavel_type,auditavel_id,alteracoes,created_at) VALUES ('Sistema','cobrancas','alterou',?,1,'{\"mp_conferido_em\":{\"de\":null,\"para\":\"x\"}}',NOW())")
        .bind("App\\Models\\Cobranca")
        .execute(banco.pool())
        .await
        .unwrap();
    assert!(banco.ficha_da_receita(1, &ana).await.unwrap().unwrap().historico.is_none());
    let mut auditora = ana.clone();
    auditora.receitas.historico = true;
    let h = banco.ficha_da_receita(1, &auditora).await.unwrap().unwrap().historico.unwrap();
    assert!(h.len() >= 5 && h.iter().all(|e| !e.mudou.is_empty()), "{h:?}");
    assert!(banco.ficha_da_receita(999, &ana).await.unwrap().is_none());
}

#[tokio::test]
async fn receitas_previstas_vem_do_faturamento() {
    let Some(banco) = preparar("previstas").await else { return };
    use chrono::Datelike;
    use tarefas::receitas::Quando;
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "SET FOREIGN_KEY_CHECKS=0;
             UPDATE sistemas SET natureza='produto', ativo=1 WHERE id=7;
             INSERT INTO revendas (id,nome,ativo,dia_vencimento,cobranca_por_cliente) VALUES (5,'Sul',1,11,0),(6,'Norte',1,20,1);
             INSERT INTO precos_atacado (sistema_id,revenda_id,nome,preco_base,unidades_inclusas,valor_excedente_unidade,limite_unidades,ordem,vigencia_inicio) VALUES
               (7,NULL,'Start',99.90,2,NULL,2,1,'2020-01-01'),(7,6,'Por cliente',0,0,50,NULL,0,'2020-01-01');
             INSERT INTO clientes (id,nome,revenda_id,ativo) VALUES (70,'Um',5,1),(71,'Dois',6,1),(72,'Três',6,1);
             INSERT INTO cliente_sistema (cliente_id,sistema_id,ativo,faturavel) VALUES (70,7,1,1),(71,7,1,1),(72,7,1,1);",
        ))
        .await
        .unwrap();
    let hoje = tarefas::registro::agora().date();
    let ler = async |mes: &str| banco.receitas(Quando { mes: mes.into(), ..Quando::default() }.periodo(hoje)).await.unwrap().previstas;
    let chave = |n: i32| {
        let m = hoje.year() * 12 + hoje.month0() as i32 + n;
        format!("{}-{:02}", m / 12, m % 12 + 1)
    };
    let ver = |l: Vec<tarefas::receitas::Prevista>| l.into_iter().map(|p| (p.revenda.nome, p.competencia, p.vencimento.day(), p.valor)).collect::<Vec<_>>();
    // Os dois jeitos de cobrar entram; a competência é a do mês anterior ao vencimento.
    let vem = |de: i32| vec![("Sul".to_owned(), chave(de), 11, 9_990), ("Norte".to_owned(), chave(de), 20, 10_000)];
    assert_eq!(ver(ler(&chave(0)).await), vem(-1));
    assert_eq!(ver(ler(&chave(1)).await), vem(0));
    assert_eq!(ver(ler(&chave(-1)).await), [], "o mês que passou não tem previsão");
    assert_eq!(ver(ler("todos").await), [vem(-1), vem(0), vem(1)].concat());
    // Cobrada, sai da previsão; cancelada também, porque o fechamento não gera outra.
    for status in ["pendente", "cancelado"] {
        sqlx::query("DELETE FROM cobrancas").execute(banco.pool()).await.unwrap();
        sqlx::query("INSERT INTO cobrancas (revenda_id,descricao,valor,data_vencimento,status,tipo,competencia) VALUES (6,'x',1,'2026-01-01',?,'locacao_sistema',?)")
            .bind(status)
            .bind(chave(0))
            .execute(banco.pool())
            .await
            .unwrap();
        assert_eq!(ver(ler(&chave(1)).await), vem(0)[..1], "{status}");
    }
}

#[tokio::test]
async fn receitas_o_dinheiro_nao_se_perde_de_vista() {
    let Some(banco) = preparar("receitas_dinheiro").await else { return };
    use tarefas::acoes::{Acao, Casa};
    use tarefas::receitas::{Baixa, BaixaDeVarias, Dados};
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "SET FOREIGN_KEY_CHECKS=0;
             INSERT INTO contas_financeiras (id,nome,tipo,saldo,ativo) VALUES (1,'Banco','corrente',0,1),(2,'Caixa','caixa',0,1);
             INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,conta_financeira_id,mp_payment_id,mp_status) VALUES
               (1,'Vivo',10,'2026-12-01','pendente','locacao_sistema',1,'1','pending'),(2,'Sem notícia',10,'2026-12-01','pendente','locacao_sistema',1,'2',NULL),
               (3,'Pago sem conta',10,'2026-12-01','pendente','locacao_sistema',NULL,'3','approved'),(4,'Recusado',10,'2026-12-01','pendente','locacao_sistema',1,'4','rejected'),
               (5,'Cancelado',10,'2026-12-01','pendente','locacao_sistema',1,'5','cancelled');
             INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,conta_financeira_id,valor_pago,data_pagamento) VALUES
               (6,'Paga lá',7,'2026-12-01','pago','avulsa',1,7,'2026-12-02');
             INSERT INTO movimentacoes_financeiras (id,conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES (50,1,'entrada','Paga lá',7,7,'2026-12-02');",
        ))
        .await
        .unwrap();
    let ana = Quem { id: 1, nome: "Ana".into(), ..Quem::default() };
    let nova = async || Acao::nova(&banco, ana.clone(), std::sync::Arc::new(Casa::default())).await.unwrap();
    // Boleto que ainda pode ser pago, ou que já foi: a receita não some nem deixa de ser esperada.
    for id in [1, 2, 3] {
        assert!(nova().await.cancelar_receita(id, true).await.is_err(), "cancelar {id}");
        assert!(nova().await.excluir_receita(id).await.is_err(), "remover {id}");
    }
    for id in [1, 3] {
        assert!(nova().await.mudar_receita(id, Dados { tipo: Some("avulsa".into()), ..Dados::default() }).await.is_err());
    }
    nova().await.cancelar_receita(4, true).await.unwrap();
    nova().await.excluir_receita(5).await.unwrap();
    nova().await.baixar_receita(3, Baixa { conta: Some(1), ..Baixa::default() }).await.unwrap();

    // Recebida pelo PHP, que não guarda a origem: mudar o nome não pode esconder a entrada.
    let mut a = nova().await;
    a.mudar_receita(6, Dados { descricao: Some("Outro nome".into()), ..Dados::default() }).await.unwrap();
    a.desfazer_recebimento(6).await.unwrap();
    a.valer().await.unwrap();
    let sobrou = async || sqlx::query_scalar::<_, Id>("SELECT origem_id FROM movimentacoes_financeiras ORDER BY id").fetch_all(banco.pool()).await.unwrap();
    assert!(sobrou().await.is_empty());

    // Gêmeas: sai a entrada daquela, e não a da outra.
    sqlx::query("INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,conta_financeira_id) VALUES (7,'Igual',5,'2026-12-01','pendente','avulsa',1),(8,'Igual',5,'2026-12-01','pendente','avulsa',1)")
        .execute(banco.pool())
        .await
        .unwrap();
    let mut a = nova().await;
    a.baixar_receitas(BaixaDeVarias { ids: vec![7, 8], ..BaixaDeVarias::default() }).await.unwrap();
    a.desfazer_recebimento(7).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(sobrou().await, [8]);

    // Muitas baixas no mesmo instante, em duas contas e em ordens trocadas: todas entram e o saldo é a soma.
    for volta in 0..8u64 {
        sqlx::query("DELETE FROM movimentacoes_financeiras").execute(banco.pool()).await.unwrap();
        for n in 0..8u64 {
            sqlx::query("INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,conta_financeira_id) VALUES (?,'Junta',?,'2026-12-01','pendente','avulsa',?)")
                .bind(100 + volta * 10 + n)
                .bind(n + 1)
                .bind(if n < 6 { n % 2 + 1 } else { 2 - n % 2 })
                .execute(banco.pool())
                .await
                .unwrap();
        }
        let baixar = async |n: u64| {
            let id = (100 + volta * 10 + n) as Id;
            let mut a = nova().await;
            if n < 4 {
                a.baixar_receita(id, Baixa::default()).await.unwrap();
            } else {
                a.baixar_receitas(BaixaDeVarias { ids: vec![id, id + 1], ..BaixaDeVarias::default() }).await.unwrap();
            }
            a.valer().await.unwrap();
        };
        tokio::join!(baixar(0), baixar(1), baixar(2), baixar(3), baixar(4), baixar(6));
        let saldos: Vec<String> = sqlx::query_scalar("SELECT CAST(saldo AS CHAR) FROM contas_financeiras ORDER BY id").fetch_all(banco.pool()).await.unwrap();
        assert_eq!(saldos, ["17.00", "19.00"], "volta {volta}");
    }
}

#[tokio::test]
async fn despesas_pagar_desfazer_e_o_caixa() {
    let Some(banco) = preparar("despesas").await else { return };
    use tarefas::acoes::{Acao, Casa, Erro};
    use tarefas::despesas::Dados;
    use tarefas::receitas::{Baixa, BaixaDeVarias, Quando};
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "SET FOREIGN_KEY_CHECKS=0; SET @hoje = DATE(UTC_TIMESTAMP() - INTERVAL 3 HOUR);
             INSERT INTO contas_financeiras (id,nome,tipo,saldo,ativo) VALUES (1,'Banco','corrente',44.5,1),(2,'Gaveta','caixa',0,1),(3,'Fechada','caixa',0,0);
             INSERT INTO movimentacoes_financeiras (id,conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES
               (1,1,'entrada','Antes',100,100,'2026-01-10'),(2,1,'saida','Antiga',55.5,44.5,'2026-02-02');
             INSERT INTO fornecedores (id,razao_social,nome_fantasia,ativo,deleted_at) VALUES (5,'Rede Ltda','Rede',1,NULL),(6,'Só razão','',1,NULL),(7,'Saiu','',1,NOW());
             INSERT INTO categorias (id,nome) VALUES (1,'Fixas'); INSERT INTO subcategorias (id,categoria_id,nome) VALUES (1,1,'Casa'); INSERT INTO contas (id,subcategoria_id,nome,ativo) VALUES (1,1,'Luz',1);
             INSERT INTO centros_custo (id,nome,ativo) VALUES (1,'Alfa',1);
             INSERT INTO contas_pagar (id,descricao,valor,data_vencimento,status,conta_financeira_id,fornecedor_id,data_pagamento,valor_pago) VALUES
               (1,'Uma',10.10,@hoje,'em_aberto',1,5,NULL,NULL),
               (2,'Sem conta',20,'2020-01-01','em_aberto',NULL,7,NULL,NULL),
               (3,'Cancelada',30,@hoje,'cancelado',1,NULL,NULL,NULL),
               (4,'Antiga',55.5,'2026-02-01','pago',1,NULL,'2026-02-02',55.5),
               (5,'Paga pelo Gestor',70,'2026-02-01','pago',NULL,6,'2026-02-03',70),
               (6,'Paga sem saída',9,'2026-02-01','pago',1,NULL,'2026-02-09',9),
               (7,'Outra',5,'2027-06-01','em_aberto',2,NULL,NULL,NULL);
             INSERT INTO conta_pagar_anexos (id,conta_pagar_id,tipo,nome_original,nome_arquivo,caminho,tamanho,created_at) VALUES (1,2,'nf','a.pdf','x.pdf','anexos/contas-pagar/x.pdf',9,NOW());",
        ))
        .await
        .unwrap();
    let ana = Quem { id: 1, nome: "Ana".into(), ..Quem::default() };
    let nova = async || Acao::nova(&banco, ana.clone(), std::sync::Arc::new(Casa::default())).await.unwrap();
    let recusa = |r: Result<(), Erro>| assert!(matches!(r, Err(Erro::Regra(_) | Erro::NaoAchou(_))), "{r:?}");
    let despesa = async |id: Id| -> (String, Option<String>, Option<Id>) {
        sqlx::query_as("SELECT CAST(status AS CHAR), CAST(valor_pago AS CHAR), conta_financeira_id FROM contas_pagar WHERE id=?").bind(id).fetch_one(banco.pool()).await.unwrap()
    };
    let caixa = async |conta: Id| -> (String, Vec<String>) {
        let saldo = sqlx::query_scalar("SELECT CAST(saldo AS CHAR) FROM contas_financeiras WHERE id=?").bind(conta).fetch_one(banco.pool()).await.unwrap();
        let linhas = sqlx::query_scalar("SELECT CONCAT(descricao,' ',saldo_resultante) FROM movimentacoes_financeiras WHERE conta_financeira_id=? ORDER BY data,id").bind(conta);
        (saldo, linhas.fetch_all(banco.pool()).await.unwrap())
    };
    let itens = async |mes: &str| {
        let hoje = tarefas::registro::agora().date();
        let r = banco.despesas(Quando { mes: mes.into(), ..Quando::default() }.periodo(hoje)).await.unwrap();
        let mut ids: Vec<Id> = r.itens.iter().map(|x| x.id).collect();
        ids.sort_unstable();
        (ids, r)
    };
    let (ids, antes) = itens("").await;
    assert_eq!(ids, [1, 2, 3, 7]);
    assert_eq!(itens("2026-02").await.0, [1, 2, 4, 5, 6, 7]);
    assert_eq!(itens("todos").await.0, [1, 2, 3, 4, 5, 6, 7]);
    // Nome fantasia; sem ele, a razão social, mesmo de quem saiu do cadastro.
    let nome = |id: Id| antes.itens.iter().find(|x| x.id == id).unwrap().fornecedor.as_ref().map(|f| f.nome.clone());
    assert_eq!((nome(1), nome(2), nome(3)), (Some("Rede".into()), Some("Saiu".into()), None));
    assert_eq!((antes.categorias[0].grupo.as_str(), antes.categorias[0].nome.as_str()), ("Fixas › Casa", "Luz"));

    // Com juros, num dia passado: vale o que saiu, e os saldos seguintes se acertam. O Caixa pode ficar no vermelho.
    let mut a = nova().await;
    a.pagar_despesa(1, Baixa { valor: Some(11_000), data: Some("2026-02-01".into()), conta: None }).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(despesa(1).await, ("pago".into(), Some("110.00".into()), Some(1)));
    assert_eq!(caixa(1).await, ("-65.50".into(), vec!["Antes 100.00".into(), "Uma -10.00".into(), "Antiga -65.50".into()]));
    assert_ne!(itens("").await.1.marca, antes.marca);

    // Várias: uma que não pode derruba todas.
    for ids in [vec![2, 7, 3], vec![2, 7, 1], vec![2, 7, 999], vec![]] {
        assert!(nova().await.pagar_despesas(BaixaDeVarias { ids, data: None, conta: Some(1) }).await.is_err());
        assert_eq!((despesa(2).await.0.as_str(), despesa(7).await.0.as_str()), ("em_aberto", "em_aberto"));
    }
    assert!(nova().await.pagar_despesas(BaixaDeVarias { ids: vec![2, 7], data: None, conta: None }).await.is_err(), "falta dizer a conta");
    let mut a = nova().await;
    assert_eq!(a.pagar_despesas(BaixaDeVarias { ids: vec![2, 7, 2], data: None, conta: Some(1) }).await.ok(), Some(2));
    a.valer().await.unwrap();
    assert_eq!((caixa(1).await.0.as_str(), caixa(2).await.0.as_str()), ("-85.50", "-5.00"), "a conta de cada uma vale mais que a escolhida");

    // Recusas: nada muda.
    for (id, b) in [
        (3, Baixa::default()),
        (1, Baixa::default()),
        (999, Baixa::default()),
    ] {
        recusa(nova().await.pagar_despesa(id, b).await);
    }
    recusa(nova().await.excluir_despesa(1).await.map(|_| ()));
    recusa(nova().await.cancelar_despesa(1, true).await);
    recusa(nova().await.cancelar_despesa(1, false).await);
    recusa(nova().await.mudar_despesa(1, Dados { valor: Some(1), ..Dados::default() }).await);
    recusa(nova().await.mudar_despesa(1, Dados { conta: Some(Some(2)), ..Dados::default() }).await);
    recusa(nova().await.mudar_despesa(5, Dados { conta: Some(Some(2)), ..Dados::default() }).await);
    recusa(nova().await.desfazer_pagamento(6).await.map(|_| ()));
    recusa(nova().await.desfazer_pagamento(3).await.map(|_| ()));

    // Paga pelo PHP, que não guarda a origem: com outro nome, a saída ainda se acha.
    let mut a = nova().await;
    a.mudar_despesa(4, Dados { descricao: Some("Outro nome".into()), categoria: Some(Some(1)), ..Dados::default() }).await.unwrap();
    a.valer().await.unwrap();
    // Desfazer: a que nunca passou pelo Caixa volta também, e o Caixa não muda.
    for (id, havia) in [(1, true), (4, true), (5, false)] {
        let mut a = nova().await;
        assert_eq!(a.desfazer_pagamento(id).await.ok(), Some(havia));
        a.valer().await.unwrap();
        assert_eq!(despesa(id).await.0, "em_aberto");
    }
    assert_eq!(caixa(1).await, ("80.00".into(), vec!["Antes 100.00".into(), "Sem conta 80.00".into()]));
    recusa(nova().await.desfazer_pagamento(1).await.map(|_| ()));

    // Em aberto de novo, tudo se muda. O que não mudou não é conferido, mesmo que tenha saído do cadastro.
    let mut a = nova().await;
    a.mudar_despesa(1, Dados { valor: Some(1234), conta: Some(None), fornecedor: Some(None), ..Dados::default() }).await.unwrap();
    a.mudar_despesa(2, Dados { fornecedor: Some(Some(7)), forma: Some(Some("PIX".into())), ..Dados::default() }).await.unwrap();
    a.cancelar_despesa(1, true).await.unwrap();
    a.valer().await.unwrap();
    recusa(nova().await.pagar_despesa(1, Baixa { conta: Some(1), ..Baixa::default() }).await);
    let mut a = nova().await;
    a.cancelar_despesa(1, false).await.unwrap();
    a.valer().await.unwrap();
    for b in [
        Baixa::default(),
        Baixa { conta: Some(3), ..Baixa::default() },
        Baixa { conta: Some(1), valor: Some(0), ..Baixa::default() },
        Baixa { conta: Some(1), data: Some("2099-01-01".into()), ..Baixa::default() },
    ] {
        recusa(nova().await.pagar_despesa(1, b).await);
    }
    let certa = Dados { descricao: Some(" Nova ".into()), valor: Some(500), vencimento: Some("2026-12-30".into()), ..Dados::default() };
    for ruim in [
        Dados { descricao: Some(" ".into()), ..certa.clone() },
        Dados { descricao: None, ..certa.clone() },
        Dados { valor: Some(0), ..certa.clone() },
        Dados { valor: None, ..certa.clone() },
        Dados { vencimento: Some("2026-02-30".into()), ..certa.clone() },
        Dados { vencimento: None, ..certa.clone() },
        Dados { conta: Some(Some(3)), ..certa.clone() },
        Dados { fornecedor: Some(Some(7)), ..certa.clone() },
        Dados { categoria: Some(Some(9)), ..certa.clone() },
        Dados { centro: Some(Some(9)), ..certa.clone() },
    ] {
        assert!(nova().await.criar_despesa(ruim.clone()).await.is_err(), "{ruim:?}");
    }
    let mut a = nova().await;
    let id = a.criar_despesa(certa).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(despesa(id).await.0, "em_aberto");
    let f = banco.ficha_da_despesa(id, &ana).await.unwrap().unwrap();
    assert!(!f.despesa.repete && f.criada_em.is_some() && f.historico.is_none() && f.despesa.descricao == "Nova");

    // Paga pelo PHP, que depois deixou apagar a conta: a saída ainda está no Caixa, e desfazer a tira de lá.
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "INSERT INTO contas_pagar (id,descricao,valor,data_vencimento,status,conta_financeira_id,data_pagamento,valor_pago) VALUES
               (30,'Aluguel',7,'2026-04-01','pago',NULL,'2026-04-02',7),(31,'Gêmea',8,'2026-04-01','pago',NULL,'2026-04-02',8),(32,'Gêmea',8,'2026-04-01','pago',2,'2026-04-02',8);
             INSERT INTO movimentacoes_financeiras (id,conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES
               (30,2,'saida','Aluguel',7,0,'2026-04-02'),(31,2,'saida','Gêmea',8,0,'2026-04-02')",
        ))
        .await
        .unwrap();
    for (id, havia) in [(30, true), (31, false)] {
        let mut a = nova().await;
        assert_eq!(a.desfazer_pagamento(id).await.ok(), Some(havia), "a da outra despesa paga não se mexe");
        a.valer().await.unwrap();
    }
    assert_eq!(caixa(2).await.1.iter().filter(|l| l.starts_with("Aluguel") || l.starts_with("Gêmea")).count(), 1);
    sqlx::query("UPDATE contas_pagar SET status='pago', data_pagamento='2026-04-02', valor_pago=7 WHERE id=30").execute(banco.pool()).await.unwrap();
    sqlx::raw_sql("INSERT INTO movimentacoes_financeiras (conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES (1,'saida','Aluguel',7,0,'2026-04-02'),(2,'saida','Aluguel',7,0,'2026-04-02')").execute(banco.pool()).await.unwrap();
    recusa(nova().await.desfazer_pagamento(30).await.map(|_| ()));
    sqlx::raw_sql("DELETE FROM movimentacoes_financeiras WHERE descricao IN ('Aluguel','Gêmea'); DELETE FROM contas_pagar WHERE id>=30").execute(banco.pool()).await.unwrap();

    // Remover leva junto os arquivos.
    let mut a = nova().await;
    a.desfazer_pagamento(2).await.unwrap();
    assert!(banco.ficha_da_despesa(2, &ana).await.unwrap().unwrap().anexos[0].em.is_some());
    assert_eq!(a.excluir_despesa(2).await.unwrap(), ["anexos/contas-pagar/x.pdf"]);
    a.valer().await.unwrap();
    assert_eq!(caixa(1).await.0, "100.00");

    // Muitas no mesmo instante, em duas contas: cada uma sai uma vez só, e o saldo é a soma.
    for n in 0..8u64 {
        sqlx::query("INSERT INTO contas_pagar (id,descricao,valor,data_vencimento,status,conta_financeira_id) VALUES (?,'Junta',1,'2026-12-01','em_aberto',?)")
            .bind(200 + n)
            .bind(1 + n % 2)
            .execute(banco.pool())
            .await
            .unwrap();
    }
    let pagar = async |id: Id| {
        let mut a = nova().await;
        a.pagar_despesa(id, Baixa::default()).await.map_err(|_| ())?;
        a.valer().await.map_err(|_| ())
    };
    let r = tokio::join!(pagar(200), pagar(201), pagar(202), pagar(203), pagar(204), pagar(205), pagar(206), pagar(207));
    assert_eq!(r, (Ok(()), Ok(()), Ok(()), Ok(()), Ok(()), Ok(()), Ok(()), Ok(())));
    assert_eq!((caixa(1).await.0.as_str(), caixa(2).await.0.as_str()), ("96.00", "-9.00"));
    sqlx::query("UPDATE contas_pagar SET conta_financeira_id=2 WHERE id=1").execute(banco.pool()).await.unwrap();
    let (x, y) = tokio::join!(pagar(1), pagar(1));
    assert!(x.is_ok() != y.is_ok(), "duas vezes a mesma: só uma vale");
    assert_eq!(caixa(2).await.0, "-21.34");

    // O histórico, como gente lê.
    let mut auditora = ana.clone();
    auditora.despesas.historico = true;
    let h = banco.ficha_da_despesa(1, &auditora).await.unwrap().unwrap().historico.unwrap();
    let mudou: Vec<_> = h.iter().flat_map(|e| &e.mudou).collect();
    assert!(mudou.iter().any(|m| m.campo == "Fornecedor" && m.de.as_deref() == Some("Rede") && m.para.is_none()), "{h:?}");
    assert!(mudou.iter().any(|m| m.campo == "Valor pago" && m.para.as_deref() == Some("R$ 12,34")));
}

#[tokio::test]
async fn despesas_que_se_repetem() {
    let Some(banco) = preparar("recorrentes").await else { return };
    use chrono::Datelike;
    use tarefas::acoes::{Acao, Casa};
    use tarefas::despesas::{Dados, Lancar};
    use tarefas::receitas::Quando;
    let hoje = tarefas::registro::agora().date();
    let chave = |n: i32| {
        let m = hoje.year() * 12 + hoje.month0() as i32 + n;
        format!("{}-{:02}", m / 12, m % 12 + 1)
    };
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "SET FOREIGN_KEY_CHECKS=1; -- remover a recorrente solta as contas dela pela chave estrangeira
             INSERT INTO contas_financeiras (id,nome,tipo,saldo,ativo) VALUES (1,'Banco','corrente',0,1);
             INSERT INTO fornecedores (id,razao_social,ativo) VALUES (5,'Rede',1);
             INSERT INTO contas_fixas_pagar (id,descricao,valor,dia_vencimento,data_inicio,data_fim,ativo,conta_financeira_id,fornecedor_id,forma_pagamento) VALUES
               (1,'Luz',100.55,31,'2026-01-01',NULL,1,1,5,'PIX'),(2,'Pausada',50,10,'2026-01-01',NULL,0,NULL,NULL,NULL),(3,'Acabou',70,10,'2020-01-01','2020-12-31',1,NULL,NULL,NULL);",
        ))
        .await
        .unwrap();
    let ana = Quem { id: 1, nome: "Ana".into(), ..Quem::default() };
    let nova = async || Acao::nova(&banco, ana.clone(), std::sync::Arc::new(Casa::default())).await.unwrap();
    let ler = async |n: i32| banco.despesas(Quando { mes: chave(n), ..Quando::default() }.periodo(hoje)).await.unwrap();
    let previstas = async |n: i32| ler(n).await.previstas.into_iter().map(|p| (p.recorrente, p.competencia, p.valor)).collect::<Vec<_>>();
    assert_eq!(previstas(0).await, [(1, chave(0), 10_055)]);
    assert_eq!(previstas(-1).await, []);

    // Duas pessoas lançando o mesmo mês: nasce uma conta só.
    let lancar = async |n: i32| {
        let mut a = nova().await;
        let r = a.lancar_recorrentes(Lancar { mes: chave(n), recorrentes: None }).await.map_err(|_| ())?;
        a.valer().await.map_err(|_| ())?;
        Ok::<_, ()>(r.len())
    };
    let (x, y) = tokio::join!(lancar(1), lancar(1));
    assert!(matches!((x, y), (Ok(1), Err(())) | (Err(()), Ok(1))));
    assert_eq!(previstas(1).await, []);
    let l = ler(1).await.itens.pop().unwrap();
    let fim = tarefas::faturamento::Mes::ler(&chave(1)).unwrap().fim();
    assert_eq!((l.descricao.as_str(), l.valor, l.vencimento, l.competencia, l.recorrente, l.repete, l.conta, l.forma.as_deref()), ("Luz", 10_055, fim, Some(chave(1)), Some(1), true, Some(1), Some("PIX")));
    for ruim in [chave(-1), chave(14), "2026-13".into(), String::new()] {
        assert!(nova().await.lancar_recorrentes(Lancar { mes: ruim, recorrentes: None }).await.is_err());
    }
    for ids in [vec![2], vec![3], vec![99]] {
        assert!(nova().await.lancar_recorrentes(Lancar { mes: chave(0), recorrentes: Some(ids) }).await.is_err());
    }

    // Cadastrar: a conta deste mês já nasce, e só a dela.
    let certa = Dados { descricao: Some("Internet".into()), valor: Some(12_990), dia: Some(5), inicio: Some(hoje.to_string()), ..Dados::default() };
    for ruim in [
        Dados { descricao: None, ..certa.clone() },
        Dados { valor: None, ..certa.clone() },
        Dados { dia: None, ..certa.clone() },
        Dados { dia: Some(32), ..certa.clone() },
        Dados { inicio: None, ..certa.clone() },
        Dados { fim: Some(Some("2020-01-01".into())), ..certa.clone() },
    ] {
        assert!(nova().await.criar_recorrente(ruim.clone()).await.is_err(), "{ruim:?}");
    }
    let mut a = nova().await;
    let (id, lancada) = a.criar_recorrente(certa.clone()).await.unwrap();
    a.valer().await.unwrap();
    assert!(lancada.is_some());
    assert_eq!(previstas(0).await, [(1, chave(0), 10_055)], "a outra continua só prevista");
    let mut a = nova().await;
    let futura = a.criar_recorrente(Dados { inicio: Some(format!("{}-01", chave(2))), ..certa }).await.unwrap();
    a.valer().await.unwrap();
    assert!(futura.1.is_none(), "ainda não começou");

    // Mudar vale para as próximas; pausar tira da previsão; o fim não pode ficar antes do começo.
    let mut a = nova().await;
    a.mudar_recorrente(id, Dados { valor: Some(20_000), ..Dados::default() }).await.unwrap();
    a.valer().await.unwrap();
    let f = banco.ficha_da_recorrente(id, &ana).await.unwrap().unwrap();
    assert_eq!((f.recorrente.valor, f.lancadas[0].valor, f.recorrente.deste_mes.as_ref().unwrap().valor), (20_000, 12_990, 12_990));
    assert!(f.criada_em.is_some() && f.historico.is_none());
    assert!(previstas(1).await.contains(&(id, chave(1), 20_000)));
    assert!(nova().await.mudar_recorrente(id, Dados { fim: Some(Some("2020-01-01".into())), ..Dados::default() }).await.is_err());
    assert!(nova().await.mudar_recorrente(999, Dados::default()).await.is_err());
    let mut a = nova().await;
    a.mudar_recorrente(id, Dados { ativa: Some(false), ..Dados::default() }).await.unwrap();
    a.valer().await.unwrap();
    assert!(!previstas(1).await.iter().any(|p| p.0 == id));

    // A cancelada segura o mês: não volta a ser prevista. A removida solta.
    let mut a = nova().await;
    let conta = a.lancar_recorrentes(Lancar { mes: chave(0), recorrentes: Some(vec![1]) }).await.unwrap()[0];
    a.cancelar_despesa(conta, true).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(previstas(0).await, []);
    assert_eq!(ler(0).await.recorrentes.iter().find(|x| x.id == 1).unwrap().deste_mes.as_ref().unwrap().status, "cancelado");
    let mut a = nova().await;
    a.excluir_despesa(conta).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(previstas(0).await, [(1, chave(0), 10_055)]);

    // Remover a recorrente deixa as contas dela.
    let mut a = nova().await;
    a.excluir_recorrente(id).await.unwrap();
    a.valer().await.unwrap();
    let ficou = banco.ficha_da_despesa(lancada.unwrap(), &ana).await.unwrap().unwrap().despesa;
    assert_eq!((ficou.recorrente, ficou.repete, ficou.status.as_str()), (None, true, "em_aberto"));
    assert!(banco.ficha_da_recorrente(id, &ana).await.unwrap().is_none());
    let mut auditora = ana.clone();
    auditora.despesas.historico = true;
    assert!(banco.ficha_da_recorrente(1, &auditora).await.unwrap().unwrap().historico.is_some());
}

#[tokio::test]
async fn caixa_contas_saldo_e_extrato() {
    let Some(banco) = preparar("caixa").await else { return };
    use tarefas::acoes::{Acao, Casa, Erro};
    use tarefas::contas::{Acerto, Dados};
    use tarefas::receitas::{Baixa, Quando};
    banco
        .pool()
        .execute(sqlx::raw_sql(
            "SET FOREIGN_KEY_CHECKS=0; SET @hoje = DATE(UTC_TIMESTAMP() - INTERVAL 3 HOUR);
             INSERT INTO contas_financeiras (id,nome,tipo,saldo,ativo) VALUES (1,'Banco','corrente',-35,1),(2,'Gaveta','caixa',0,1),(3,'Antiga','poupanca',0,0);
             INSERT INTO fornecedores (id,razao_social,nome_fantasia,ativo) VALUES (5,'Rede Ltda','Rede',1);
             INSERT INTO clientes (id,nome,ativo) VALUES (70,'Loja Um',1);
             INSERT INTO contas_pagar (id,descricao,valor,data_vencimento,status,conta_financeira_id,fornecedor_id,data_pagamento,valor_pago) VALUES
               (1,'Luz',10,'2026-02-01','pago',1,5,'2026-02-02',12),(2,'Café',5,'2026-02-01','pago',1,NULL,'2026-02-03',5),(3,'Café',5,'2026-02-01','pago',1,NULL,'2026-02-03',5),
               (4,'Hoje',90,@hoje,'em_aberto',2,NULL,NULL,NULL),(5,'Longe',900,'2099-01-01','em_aberto',NULL,NULL,NULL,NULL),(6,'Fora',300,@hoje,'cancelado',1,NULL,NULL,NULL);
             INSERT INTO cobrancas (id,descricao,valor,data_vencimento,status,tipo,conta_financeira_id,cliente_id,data_pagamento,valor_pago) VALUES
               (1,'Aula',7,'2026-02-01','pago','avulsa',1,70,'2026-02-04',7),(2,'Atrasada',40,'2026-01-01','pendente','avulsa',1,70,NULL,NULL);
             INSERT INTO movimentacoes_financeiras (id,conta_financeira_id,tipo,descricao,valor,saldo_resultante,data) VALUES
               (1,1,'saida','Luz',12,-12,'2026-02-02'),(2,1,'saida','Café',5,-17,'2026-02-03'),(3,1,'saida','Café',5,-22,'2026-02-03'),(4,1,'entrada','Aula',7,-15,'2026-02-04'),(5,1,'saida','Tarifa',20,-35,'2026-03-10');",
        ))
        .await
        .unwrap();
    let ana = Quem { id: 1, nome: "Ana".into(), ..Quem::default() };
    let nova = async || Acao::nova(&banco, ana.clone(), std::sync::Arc::new(Casa::default())).await.unwrap();
    fn recusa<T>(r: Result<T, Erro>) {
        assert!(matches!(r, Err(Erro::Regra(_) | Erro::NaoAchou(_))));
    }
    let ler = async |mes: &str| banco.caixa(Quando { mes: mes.into(), ..Quando::default() }.periodo(tarefas::registro::agora().date())).await.unwrap();
    // Do extrato: descrição, valor e o saldo depois; e o da conta tem de ser a soma.
    let extrato = async |conta: Id| -> Vec<String> {
        let linhas: Vec<String> = sqlx::query_scalar("SELECT CONCAT(tipo,' ',descricao,' ',valor,' ',saldo_resultante) FROM movimentacoes_financeiras WHERE conta_financeira_id=? ORDER BY data,id").bind(conta).fetch_all(banco.pool()).await.unwrap();
        let (saldo, soma): (String, String) = sqlx::query_as("SELECT CAST(saldo AS CHAR), CAST((SELECT COALESCE(SUM(IF(tipo='saida',-valor,valor)),0) FROM movimentacoes_financeiras WHERE conta_financeira_id=c.id) + 0.00 AS CHAR) FROM contas_financeiras c WHERE id=?")
            .bind(conta).fetch_one(banco.pool()).await.unwrap();
        assert_eq!(saldo, soma, "conta {conta}");
        linhas
    };

    let antes = ler("todos").await;
    let origem = |id: Id| antes.itens.iter().find(|m| m.id == id).unwrap().origem.as_ref().map(|o| (o.tela, o.id, o.nome.clone()));
    assert_eq!(origem(1), Some(("despesas", 1, Some("Rede".into()))), "pelo que foi pago, e não pelo valor da conta");
    assert_eq!((origem(2), origem(3), origem(5)), (None, None, None), "duas iguais não se adivinham");
    assert_eq!(origem(4), Some(("receitas", 1, Some("Loja Um".into()))));
    assert_eq!(antes.itens.iter().map(|m| (m.id, m.valor, m.saldo)).collect::<Vec<_>>(), [(5, -2000, -3500), (4, 700, -1500), (3, -500, -2200), (2, -500, -1700), (1, -1200, -1200)]);
    assert_eq!(antes.dias.iter().map(|d| d.valor).collect::<Vec<_>>(), [-1200, -1000, 700, -2000]);
    // A cancelada e a do outro século ficam de fora; a atrasada entra.
    assert_eq!((antes.adiante.a_receber, antes.adiante.a_pagar, antes.adiante.gasto_por_mes), (4000, 9000, 3000));
    assert_eq!(antes.contas.iter().map(|c| (c.id, c.ativa, c.lancamentos, c.acertada)).collect::<Vec<_>>(), [(1, true, 5, false), (2, true, 0, false), (3, false, 0, false)]);
    assert_eq!(ler("2026-03").await.itens.len(), 1);

    // Antes de tudo: vira saldo inicial, e os seguintes se acertam.
    let mut a = nova().await;
    assert_eq!(a.acertar_saldo(1, Acerto { saldo: Some(10_000), dia: Some("2026-02-01".into()) }).await.ok(), Some(10_000));
    // No meio, para menos: vale o que havia no fim daquele dia.
    assert_eq!(a.acertar_saldo(1, Acerto { saldo: Some(-100), dia: Some("2026-02-03".into()) }).await.ok(), Some(-7_900));
    a.valer().await.unwrap();
    let certo = ["ajuste Saldo inicial 100.00 100.00", "saida Luz 12.00 88.00", "saida Café 5.00 83.00", "saida Café 5.00 78.00", "ajuste Acerto de saldo -79.00 -1.00", "entrada Aula 7.00 6.00", "saida Tarifa 20.00 -14.00"];
    assert_eq!(extrato(1).await, certo);
    let depois = ler("todos").await;
    assert_ne!(depois.marca, antes.marca);
    assert!(depois.contas[0].acertada && depois.contas[0].saldo == -1400);
    for ruim in [
        Acerto { saldo: Some(-1400), dia: None },
        Acerto { saldo: None, dia: None },
        Acerto { saldo: Some(1), dia: Some("2099-01-01".into()) },
        Acerto { saldo: Some(1), dia: Some("2026-02-30".into()) },
        Acerto { saldo: Some(1), dia: Some("0001-01-01".into()) },
        Acerto { saldo: Some(i64::MAX), dia: None },
        Acerto { saldo: Some(i64::MIN), dia: None },
        // Cabe no dia dele, e não no que vem depois.
        Acerto { saldo: Some(-999_999_999_999), dia: Some("2026-02-04".into()) },
    ] {
        recusa(nova().await.acertar_saldo(1, ruim).await);
    }
    recusa(nova().await.acertar_saldo(99, Acerto { saldo: Some(1), dia: None }).await);
    assert_eq!(extrato(1).await, certo);

    // Desfazer: só o acerto.
    let id: Id = sqlx::query_scalar("SELECT id FROM movimentacoes_financeiras WHERE descricao='Acerto de saldo'").fetch_one(banco.pool()).await.unwrap();
    for outro in [1, 4, 999] {
        recusa(nova().await.desfazer_acerto(outro).await);
    }
    let mut a = nova().await;
    a.desfazer_acerto(id).await.unwrap();
    a.valer().await.unwrap();
    assert_eq!(extrato(1).await.last().unwrap(), "saida Tarifa 20.00 65.00");
    recusa(nova().await.desfazer_acerto(id).await);

    // Contas: com lançamento não sai; sem, sai e solta quem apontava para ela.
    recusa(nova().await.excluir_conta(1).await);
    recusa(nova().await.excluir_conta(99).await);
    let f = banco.ficha_da_conta(2, &ana).await.unwrap().unwrap();
    assert_eq!((f.usos.despesas, f.usos.receitas, f.historico.is_none()), (1, 0, true));
    let mut a = nova().await;
    a.excluir_conta(2).await.unwrap();
    a.valer().await.unwrap();
    assert!(banco.ficha_da_conta(2, &ana).await.unwrap().is_none());

    let boa = Dados { nome: Some(" Nova ".into()), tipo: Some("caixa".into()), ..Dados::default() };
    for ruim in [
        Dados { nome: Some("  ".into()), ..boa.clone() },
        Dados { nome: None, ..boa.clone() },
        Dados { nome: Some("a".repeat(256)), ..boa.clone() },
        Dados { tipo: Some("cofre".into()), ..boa.clone() },
        Dados { tipo: None, ..boa.clone() },
        Dados { banco: Some(Some("1".repeat(11))), ..boa.clone() },
        Dados { saldo: Some(5), dia: Some("2099-01-01".into()), ..boa.clone() },
    ] {
        recusa(nova().await.criar_conta(ruim).await);
    }
    let mut a = nova().await;
    let vazia = a.criar_conta(boa.clone()).await.unwrap();
    let cheia = a.criar_conta(Dados { saldo: Some(-5_050), dia: Some("2026-01-31".into()), agencia: Some(Some("0001".into())), ..boa }).await.unwrap();
    a.mudar_conta(vazia, Dados { ativa: Some(false), ..Dados::default() }).await.unwrap();
    a.valer().await.unwrap();
    assert!(extrato(vazia).await.is_empty());
    assert_eq!(extrato(cheia).await, ["ajuste Saldo inicial -50.50 -50.50"]);
    let c = banco.ficha_da_conta(vazia, &ana).await.unwrap().unwrap().conta;
    assert!(!c.ativa && c.nome == "Nova" && c.tipo == "caixa");
    recusa(nova().await.mudar_conta(vazia, Dados { nome: Some(String::new()), ..Dados::default() }).await);
    recusa(nova().await.mudar_conta(99, Dados::default()).await);

    // A que a tela nova paga diz a origem, e vale mesmo depois de mudar de nome.
    let mut a = nova().await;
    a.pagar_despesa(4, Baixa { conta: Some(cheia), ..Baixa::default() }).await.unwrap();
    a.valer().await.unwrap();
    sqlx::query("UPDATE contas_pagar SET descricao='Outro nome' WHERE id=4").execute(banco.pool()).await.unwrap();
    assert_eq!(ler("").await.itens.iter().find(|m| m.descricao == "Hoje").unwrap().origem.as_ref().map(|o| o.id), Some(4));

    // Quem já estava certa: a primeira vez anota, mesmo sem diferença; a segunda não tem o que acertar.
    let mut a = nova().await;
    let zerada = a.criar_conta(Dados { nome: Some("Zerada".into()), tipo: Some("caixa".into()), saldo: Some(0), ..Dados::default() }).await.unwrap();
    assert_eq!(a.acertar_saldo(3, Acerto { saldo: Some(0), dia: None }).await.ok(), Some(0));
    a.valer().await.unwrap();
    assert_eq!((extrato(zerada).await, extrato(3).await), (vec!["ajuste Saldo inicial 0.00 0.00".to_string()], vec!["ajuste Saldo inicial 0.00 0.00".to_string()]));
    recusa(nova().await.acertar_saldo(3, Acerto { saldo: Some(0), dia: None }).await);

    // Desfazer enquanto uma baixa termina: espera por ela, e a conta.
    let mut baixa = nova().await;
    baixa.baixar_receita(2, Baixa::default()).await.unwrap();
    let inicial: Id = sqlx::query_scalar("SELECT id FROM movimentacoes_financeiras WHERE conta_financeira_id=1 AND tipo='ajuste'").fetch_one(banco.pool()).await.unwrap();
    let desfazer = async {
        let mut a = nova().await;
        a.desfazer_acerto(inicial).await.unwrap();
        a.valer().await.unwrap();
    };
    let terminar = async {
        tokio::time::sleep(std::time::Duration::from_millis(300)).await;
        baixa.valer().await.unwrap();
    };
    tokio::join!(desfazer, terminar);
    assert!(extrato(1).await.last().unwrap().contains("Atrasada"));

    // Dois acertos e uma baixa ao mesmo tempo: o saldo continua sendo a soma.
    for volta in 0..4 {
        sqlx::query("UPDATE cobrancas SET status='pendente', data_pagamento=NULL WHERE id=2").execute(banco.pool()).await.unwrap();
        let acertar = async |v: i64| {
            let mut a = nova().await;
            if a.acertar_saldo(1, Acerto { saldo: Some(v), dia: None }).await.is_ok() {
                a.valer().await.unwrap();
            }
        };
        let baixar = async || {
            let mut a = nova().await;
            a.baixar_receita(2, Baixa::default()).await.unwrap();
            a.valer().await.unwrap();
        };
        tokio::join!(acertar(1000 + volta), acertar(2000 + volta), baixar());
        extrato(1).await;
    }
}
