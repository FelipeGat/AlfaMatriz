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
