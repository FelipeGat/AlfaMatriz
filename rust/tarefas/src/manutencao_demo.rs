//! Erros, changelogs e janelas de mentira, para a demonstração. Nada aqui saiu de um log de verdade.

use chrono::TimeZone;
use chrono_tz::America::Sao_Paulo;

use crate::dominio::{Id, Instante};
use crate::manutencao::*;
use crate::vigia::{Alvo, Regra, eh_regex, quem_cala};

const MIN: i64 = 60;
const HORA: i64 = 60 * MIN;
const DIA: i64 = 24 * HORA;

/// Exceção, mensagem e nível de barulho.
const ERROS: [(&str, &str, i64); 12] = [
    ("Illuminate\\Database\\QueryException", "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'plano_id' in 'where clause' (Connection: mysql, Host: 10.0.0.9, Port: 3306, Database: exemplo, SQL: select * from `assinaturas` where `plano_id` = 12)", 40),
    ("ErrorException", "Undefined array key \"cpf\"", 7),
    ("java.net.SocketTimeoutException", "Falha ao enviar notificação: Read timed out", 180),
    ("", "Integração de pagamentos respondeu 502 para a fatura 8841", 22),
    ("GuzzleHttp\\Exception\\ConnectException", "cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received", 64),
    ("TypeError", "calcularDesconto(): Argument #2 ($percentual) must be of type float, null given", 3),
    ("Symfony\\Component\\Mailer\\Exception\\TransportException", "Connection could not be established with host smtp.exemplo.com.br", 15),
    ("PDOException", "SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction (Connection: mysql, SQL: update `caixas` set `saldo` = 10 where `id` = 4)", 11),
    ("", "Webhook sem assinatura recusado", 310),
    ("RuntimeException", "Arquivo de retorno do banco com 0 linhas\nEsperado: 240 posições por linha\nRecebido: arquivo vazio", 2),
    ("Illuminate\\Queue\\MaxAttemptsExceededException", "App\\Jobs\\GerarBoleto has been attempted too many times", 9),
    ("ParseError", "syntax error, unexpected token \";\", expecting \")\"", 1),
];
const COMPRIDA: &str = "Falha_ao_processar_o_lote_de_sincronizacao_das_matriculas_transferidas_entre_unidades_com_responsavel_financeiro_diferente_do_responsavel_pedagogico_sem_nenhum_espaco_para_quebrar_a_linha_no_meio_do_caminho";

fn regras() -> [Regra; 4] {
    [
        Regra::nova(1, None, "Webhook sem assinatura".into()),
        Regra::nova(2, None, "/^ParseError: /".into()),
        Regra::nova(3, Some(2), "/cURL error 28.*(timed out|timeout)/".into()),
        Regra::nova(4, Some(5), "Este erro já não acontece mais".into()),
    ]
}

fn meia_noite(em: Instante) -> Instante {
    let dia = Sao_Paulo.timestamp_opt(em, 0).unwrap().date_naive();
    Sao_Paulo.from_local_datetime(&dia.and_time(Default::default())).unwrap().timestamp()
}

fn todos(agora: Instante, pior: bool) -> Vec<Erro> {
    let regras = regras();
    // Cinco sistemas com erro, o Matriz com o vigia ligado e em paz; no pior caso, todos cheios.
    let quantos = if pior { 260 } else { 34 };
    (0..quantos)
        .map(|i| {
            let sistema = [1, 2, 2, 3, 1, 5, 7, 2][i % 8] as Id;
            let (excecao, mensagem, barulho) = ERROS[(i * 5 + i / 12) % ERROS.len()];
            let mensagem = if pior && i % 6 == 1 { COMPRIDA.to_owned() } else { mensagem.to_owned() };
            let n = |k: usize| ((i * 37 + k * 23) % 11) as i64;
            let ultima = agora - 7 * MIN - (i as i64) * (if pior { 40 * MIN } else { 5 * HORA }) - n(1) * MIN;
            let parado = (agora - ultima) / DIA;
            let mut dias = [0; DIAS];
            for (d, total) in dias.iter_mut().enumerate() {
                if DIAS as i64 - 1 - d as i64 >= parado {
                    *total = barulho * n(d + 2) / 6;
                }
            }
            let pico = i % 9 == 2 && parado < 5;
            if pico {
                dias[5 - parado as usize] = barulho * 14 + 20;
            }
            let da_semana: i64 = dias.iter().sum();
            let maior = dias.iter().copied().enumerate().max_by_key(|(_, v)| *v).filter(|(_, v)| *v > 0);
            let alvo = Alvo::novo(sistema, &mensagem, Some(excecao), &mensagem, None);
            let regra = quem_cala(&regras, &alvo).map(|r| r.id);
            let exagero = if pior && i % 5 == 0 { 1_234_567 } else { 0 };
            Erro {
                id: i as Id + 1,
                sistema,
                ambiente: if i % 7 == 3 { "staging" } else { "producao" }.into(),
                excecao: Some(excecao.to_owned()).filter(|e| !e.is_empty()),
                mensagem,
                total: da_semana + barulho * n(9) + 1 + exagero,
                primeira_vez: Some(ultima - DIA * (1 + n(4) * 6) - n(5) * HORA),
                ultima_vez: Some(ultima),
                ignorado: regra.is_some(),
                regra,
                pico_em: pico.then_some(ultima - HORA),
                hora_mais_cheia: maior.map(|(d, v)| HoraCheia {
                    total: v / 2 + 1,
                    em: (meia_noite(agora) - (DIAS as i64 - 1 - d as i64) * DIA + (8 + n(6)) * HORA).min(agora - agora % HORA),
                }),
                dias,
                tarefa: (regra.is_none() && i % 5 != 4).then(|| {
                    let (etapa, tom) = [("Em andamento", Some("brand")), ("Backlog", Some("brand")), ("Concluída", Some("good")), ("Cancelada", None)][i % 4];
                    DaTarefa { id: 600 + i as Id, titulo: "Erro no log".into(), etapa: etapa.into(), tom, excluida: i % 13 == 6 }
                }),
            }
        })
        .collect()
}

pub fn erros(r: &Recorte, agora: Instante, pior: bool) -> Erros {
    let todos = todos(agora, pior);
    let base = regras().map(|r| {
        let calados = todos.iter().filter(|e| r.cala(&Alvo::novo(e.sistema, &e.mensagem, e.excecao.as_deref(), &e.mensagem, None))).count();
        RegraNaTela { id: r.id, sistema: r.sistema, regex: eh_regex(&r.padrao), padrao: r.padrao, calados }
    });
    let ignorados = todos.iter().filter(|e| e.ignorado).count() as i64;
    let numeros = Numeros {
        vigiados: todos.len() as i64 - ignorados,
        vezes_24h: todos.iter().map(|e| e.dias[DIAS - 1]).sum(),
        picos: todos.iter().filter(|e| e.pico_em.is_some()).count() as i64,
        ignorados,
    };
    let no_recorte: Vec<Erro> = todos
        .into_iter()
        .filter(|e| r.ambiente().is_none_or(|a| a == e.ambiente) && r.ignorados().is_none_or(|i| i == e.ignorado))
        .collect();
    let sistemas = [1, 2, 3, 5, 6, 7].map(|id| NoSistema { id, quantos: no_recorte.iter().filter(|e| e.sistema == id).count() as i64 });
    let mut erros: Vec<Erro> = no_recorte.into_iter().filter(|e| r.sistema().is_none_or(|s| s == e.sistema)).collect();
    let cortou = erros.len() > LIMITE;
    erros.truncate(LIMITE);
    Erros { numeros, sistemas: sistemas.into(), erros, cortou, regras: base.into() }
}

const TITULOS: [&str; 6] = [
    "Cobrança por Pix e correções no caixa",
    "Relatório de acessos mais rápido",
    "Tela de clientes redesenhada",
    "Avisos por e-mail quando a mensalidade vence",
    "Correção na baixa de boletos",
    "Agenda com arrastar e duplicar",
];

pub fn atualizacoes(r: &Recorte, agora: Instante, pior: bool) -> Atualizacoes {
    let hoje = Sao_Paulo.timestamp_opt(agora, 0).unwrap().date_naive();
    let todas: Vec<Atualizacao> = (0..if pior { 640 } else { 38 })
        .map(|i: usize| {
            let sistema = [6, 1, 2, 5, 6, 3, 7][i % 7] as Id;
            let data = hoje - chrono::Days::new(i as u64 * 2);
            let importado = i >= 24;
            let titulo = if pior && i % 4 == 1 { COMPRIDA.replace('_', " ") } else { TITULOS[i % TITULOS.len()].to_owned() };
            let endereco = r#"<a href="https://exemplo.com.br/ajuda">central de ajuda</a>"#;
            let mut partes = vec![format!(
                "<b>📋 Sistema — Changelog {}</b>\n\n<b>✨ Novidades</b>\n• {titulo}: o que levava <b>três cliques</b> agora leva um.\n• O filtro por período vale em todas as telas. Mais na {endereco}.\n\n<b>🐛 Correções</b>\n• Valor maior que R$ 1.000 &amp; menor que R$ 2.000 saía sem centavos.\n• <code>GET /clientes?ativo=1</code> trazia os inativos.\n\n<i>AlfaTecnologia</i>",
                data.format("%d/%m/%Y")
            )];
            if i.is_multiple_of(3) {
                partes.push("<b>Parte 2</b>\n\n• O que mudou no aplicativo entra na próxima versão da loja.".into());
            }
            Atualizacao {
                id: 700 - i as Id,
                sistema,
                data,
                hora: (!importado && i % 5 != 4).then(|| format!("{:02}:{:02}", 9 + i % 9, i * 7 % 60)),
                versao: (i % 6 != 5).then(|| format!("v{}.{}", data.format("%Y.%m.%d"), 1 + i % 3)),
                titulo: Some(titulo),
                importado,
                arquivo: importado.then(|| format!("{data}-exemplo.txt")),
                por: (!importado).then(|| "Rita Sampaio".into()),
                registrada_em: Some(agora - i as i64 * 2 * DIA),
                partes,
                tarefas: (0..if pior && i.is_multiple_of(3) { 34 } else { i % 5 })
                    .map(|t| DaTarefa {
                        id: 300 + (i * 5 + t) as Id,
                        titulo: "Ajustar o relatório".into(),
                        etapa: "Concluída".into(),
                        tom: Some("good"),
                        excluida: t == 3,
                    })
                    .collect(),
            }
        })
        .collect();
    let sistemas = [1, 2, 3, 5, 6, 7].map(|id| NoSistema { id, quantos: todas.iter().filter(|a| a.sistema == id).count() as i64 });
    let todas: Vec<Atualizacao> = todas.into_iter().filter(|a| r.sistema().is_none_or(|s| s == a.sistema)).collect();
    let total = todas.len() as i64;
    let pagina = r.pagina.parse().unwrap_or(1).clamp(1, ((total + POR_PAGINA - 1) / POR_PAGINA).max(1));
    let lista = todas.into_iter().skip(((pagina - 1) * POR_PAGINA) as usize).take(POR_PAGINA as usize).collect();
    Atualizacoes { sistemas: sistemas.into(), total, pagina, por: POR_PAGINA, lista }
}

pub fn programadas(agora: Instante, pior: bool) -> Vec<Programada> {
    let no_dia = |dias: i64, hora: i64| meia_noite(agora) + dias * DIA + hora * HORA;
    let tarefa = |id: Id| Some(DaTarefa { id, titulo: "Trocar o servidor de banco".into(), etapa: "Backlog".into(), tom: Some("brand"), excluida: false });
    let nova = |id: Id, titulo: &str, descricao: Option<&str>, inicio: Instante, horas: i64, sistema: Option<Id>, tarefa: Option<DaTarefa>, pessoas: &[&str]| Programada {
        id,
        titulo: titulo.into(),
        descricao: descricao.map(Into::into),
        inicio,
        fim: inicio + horas * HORA,
        sistema,
        tarefa,
        pessoas: pessoas.iter().map(|p| (*p).to_owned()).collect(),
    };
    let mut lista = vec![
        nova(1, "Atualização do banco de dados", Some("O sistema fica fora por uns dez minutos. Avisar as academias de manhã."), agora - HORA, 2, Some(2), tarefa(412), &["Caio Menezes", "Rita Sampaio"]),
        nova(2, "Troca do servidor", None, no_dia(2, 23), 3, Some(1), tarefa(431), &["Otávio Brandt"]),
        nova(3, "Publicação da versão nova", Some("Depois do fechamento do caixa."), no_dia(4, 21), 1, Some(2), None, &[]),
        nova(4, "Limpeza de arquivos antigos", None, no_dia(9, 6), 1, None, None, &["Davi Albuquerque"]),
    ];
    if pior {
        let todos = ["Rita Sampaio", "Otávio Brandt", "Lívia Queirós", "Caio Menezes", "Teresa Falcão", "Davi Albuquerque"];
        lista.push(nova(5, COMPRIDA, Some(&"Detalhe da janela. ".repeat(60)), no_dia(400, 22), 60, Some(5), tarefa(99_999), &todos));
    }
    lista
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn os_numeros_batem_com_a_lista() {
        let agora = 1_798_200_000;
        for pior in [false, true] {
            let e = erros(&Recorte { situacao: "todos".into(), ..Default::default() }, agora, pior);
            assert_eq!(e.sistemas.iter().map(|s| s.quantos).sum::<i64>(), e.numeros.vigiados + e.numeros.ignorados);
            assert_eq!(e.cortou, pior);
            assert!(e.erros.iter().any(|x| x.regra == Some(3)) && e.numeros.picos > 0);
            assert!(programadas(agora, pior).iter().all(|p| p.fim >= agora));
        }
        let a = atualizacoes(&Recorte { pagina: "99".into(), ..Default::default() }, agora, false);
        assert_eq!((a.pagina, a.lista.len()), (3, 8));
        assert_eq!(a.lista[0].data, chrono::NaiveDate::from_ymd_opt(2026, 12, 25).unwrap() - chrono::Days::new(60));
    }
}
