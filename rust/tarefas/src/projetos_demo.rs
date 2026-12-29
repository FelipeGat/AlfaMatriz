//! O passado dos projetos de mentira, para a demonstração. O que está em curso vem do quadro dela.

use chrono::{Days, NaiveDate, NaiveTime, TimeZone};
use chrono_tz::America::Sao_Paulo;

use crate::agenda::Compromisso;
use crate::dominio::{Id, Quadro};
use crate::projetos::*;

/// O ritmo de cada um: quem corre, quem parou e quem nunca concluiu nada.
const RITMOS: [[i64; SEMANAS]; 7] = [
    [3, 1, 2, 1, 2, 2, 0, 9],
    [2, 3, 6, 5, 19, 4, 27, 34],
    [0, 0, 8, 11, 3, 0, 0, 0],
    [2, 0, 0, 0, 0, 0, 0, 0],
    [2, 4, 2, 10, 3, 0, 4, 1],
    [3, 3, 2, 5, 2, 0, 0, 1],
    [0; SEMANAS],
];
const NO_AR: [(u64, Option<&str>); 6] =
    [(0, Some("v2026.12.24.4")), (0, Some("v2026.12.24.7")), (17, Some("sha-e290aa1")), (54, None), (4, Some("v2026.12.20")), (1, None)];
const FEITAS: [&str; 6] = [
    "Corrigir o recibo que saía sem o desconto",
    "Mostrar o total do mês no topo do relatório",
    "Aviso de vencimento com o nome do plano",
    "Exportar a lista de visitantes",
    "Busca por CPF com pontuação",
    "Foto que não abria no detalhe",
];
const NOVIDADES: [&str; 4] =
    ["Recibo com a hora certa e relatório mais rápido", "Lista de visitantes em planilha", "Correções no fechamento do caixa", "Avisos novos para o cliente"];

fn no_lugar<T: Copy>(lista: &[T], id: Id) -> Option<T> {
    lista.get(id.checked_sub(1)? as usize).copied()
}

pub fn projetos(q: &Quadro, hoje: NaiveDate, pior: bool) -> Projetos {
    let projetos = q
        .sistemas
        .iter()
        .filter(|s| s.ativo && s.natureza != "vixcard")
        .map(|s| {
            let vezes = if pior { 137 } else { 1 };
            let semanas = no_lugar(&RITMOS, s.id).unwrap_or_default().map(|n| n * vezes);
            let no_ar = no_lugar(&NO_AR, s.id).map(|(dias, versao)| NoAr { data: hoje - Days::new(dias), versao: versao.map(Into::into) });
            let url = (s.id % 2 == 0).then(|| format!("https://{}.exemplo.test", s.slug));
            Projeto { id: s.id, url, concluidas: semanas.iter().sum::<i64>() * 3, semanas, no_ar }
        })
        .collect();
    Projetos { hoje, projetos }
}

pub fn historia(q: &Quadro, id: Id, hoje: NaiveDate, pior: bool) -> Option<Historia> {
    let p = projetos(q, hoje, pior).projetos.into_iter().find(|p| p.id == id)?;
    let as_nove = |dia: NaiveDate| Sao_Paulo.from_local_datetime(&dia.and_time(NaiveTime::from_hms_opt(9, 0, 0).unwrap_or_default())).earliest().map(|h| h.timestamp());
    let comprido = |t: &str, i: usize| if pior && i.is_multiple_of(2) { t.replace(' ', "").repeat(6) } else { t.to_owned() };
    let concluidas = FEITAS
        .iter()
        .enumerate()
        .take(if p.concluidas > 0 { 6 } else { 0 })
        .map(|(i, t)| Concluida { id: 9000 + id * 10 + i as Id, titulo: comprido(t, i), em: as_nove(hoje - Days::new(i as u64 * 2)), responsavel: Some(1 + i as Id % 6) })
        .collect();
    let publicadas = p.no_ar.iter().flat_map(|n| {
        NOVIDADES.iter().enumerate().map(|(i, t)| Publicada {
            id: id * 10 + i as Id,
            data: n.data - Days::new(i as u64 * 3),
            versao: n.versao.clone().filter(|_| i != 1),
            titulo: (i != 2).then(|| comprido(t, i)),
        })
    });
    let dia = hoje + Days::new(2);
    let compromissos = (id == 2)
        .then(|| Compromisso {
            id: 900,
            titulo: comprido("Mostrar o relatório novo ao cliente", 0),
            categoria: "cliente".into(),
            data: dia,
            hora: "10:00".into(),
            data_fim: dia,
            hora_fim: "11:00".into(),
            sistema: Some(id),
            pessoas: vec![1, 3],
            criado_por: 1,
            ..Compromisso::default()
        })
        .into_iter()
        .collect();
    let reunioes = (id == 2)
        .then(|| Reuniao { id: 1, titulo: "Alinhamento do relatório".into(), resumo: Some("Combinado o que entra no primeiro envio.".into()), em: as_nove(hoje - Days::new(3)) })
        .into_iter()
        .collect();
    Some(Historia { concluidas, publicadas: publicadas.collect(), compromissos, reunioes })
}
