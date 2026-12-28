//! Produtos de mentira, para a demonstração. Nenhum preço ou número daqui existe.

use chrono::{Days, NaiveDate, NaiveDateTime, TimeDelta};

use crate::dominio::Id;
use crate::funil::Opcao;
use crate::produtos::*;

const REVENDAS: [&str; 5] = ["Parceria Norte", "Conecta Sistemas", "Revenda Litoral", "Grupo Integra", "Soluções do Vale"];
const COMPRIDO: &str = "Sistema Integrado de Gestão de Condomínios, Associações e Loteamentos Residenciais do Sul";
const SEM_ESPACO: &str = "https://enderecomuitocompridosemespacoparaquebrar.integracao.exemplo.com.br/api/matriz/versaonova/homologacao";

/// Os números são os mesmos da lista de sistemas do quadro: o ícone e o nome batem.
const SISTEMAS: [(&str, &str, Option<&str>); 9] = [
    ("AlfaControl", "alfacontrol", Some("condomínio ativo")),
    ("AlfaGym", "alfagym", Some("academia ativa")),
    ("AlfaHealth", "alfamed", Some("vidas agregadas")),
    ("AlfaHome", "alfahome", Some("família")),
    ("AlfaJornada", "alfajornada", Some("funcionário ativo")),
    ("AlfaMatriz", "alfamatriz", None),
    ("Gestor", "gestor", Some("usuário")),
    ("Infra", "infra", None),
    ("Site da empresa", "site", None),
];

fn preco(id: Id, nome: &str, revenda: Option<usize>, base: i64, inclusas: Option<i64>, excedente: Option<i64>, limite: Option<i64>, hoje: NaiveDate) -> Preco {
    Preco {
        id,
        nome: nome.into(),
        revenda: revenda.map(|r| r as Id + 1),
        revenda_nome: revenda.map(|r| REVENDAS[r].into()),
        base,
        inclusas,
        excedente,
        limite,
        ordem: if revenda.is_some() { 0 } else { id as i64 },
        inicio: Some(hoje - Days::new(140)),
        fim: None,
        vigente: true,
    }
}

fn parte(revenda: Option<usize>, clientes: i64, preco: Option<&str>, valor: i64) -> Parte {
    Parte { revenda: revenda.map(|r| r as Id + 1), nome: revenda.map(|r| REVENDAS[r].into()), clientes, preco: preco.map(Into::into), valor }
}

pub fn catalogo(hoje: NaiveDate, pior: bool) -> Catalogo {
    let mut sistemas: Vec<Produto> = SISTEMAS
        .iter()
        .enumerate()
        .map(|(i, (nome, slug, unidade))| {
            let grande = pior && i % 3 == 0;
            let id = i as Id + 1;
            let produto = unidade.is_some();
            let f = |id, nome, revenda, base, inclusas, excedente, limite| preco(id, nome, revenda, base, inclusas, excedente, limite, hoje);
            let (precos, partes) = match i {
                0 => (
                    vec![
                        f(1, "Por cliente", Some(0), 0, Some(0), Some(9990), None),
                        f(2, "Start", None, 9900, Some(5), None, Some(5)),
                        f(3, "Growth", None, 29_900, Some(20), None, Some(20)),
                        f(4, "Scale", None, 69_900, None, None, None),
                        Preco { fim: Some(hoje - Days::new(30)), vigente: false, ..f(5, "Lançamento", None, 4900, None, None, None) },
                    ],
                    vec![
                        parte(Some(0), 9, Some("Por cliente"), 89_910),
                        parte(Some(1), 12, Some("Growth"), 29_900),
                        parte(None, 3, Some("Start"), 9900),
                    ],
                ),
                1 => (
                    vec![f(6, "Start", None, 9900, Some(10), None, Some(10)), f(7, "Growth", None, 24_900, Some(30), None, Some(30))],
                    vec![parte(Some(2), 14, Some("Growth"), 24_900), parte(Some(3), 34, None, 0)],
                ),
                2 => (vec![f(8, "Start", None, 40_000, Some(300), None, Some(300))], vec![parte(Some(1), 2, Some("Start"), 40_000)]),
                4 => (vec![f(9, "Único", None, 0, Some(0), Some(250), None)], vec![parte(Some(4), 118, Some("Único"), 29_500)]),
                6 => (vec![f(10, "Único, com todos os módulos", None, 80_000, Some(5), Some(4000), None)], vec![]),
                _ => (vec![], vec![]),
            };
            let mensal_modulos = if i == 0 { 19_800 } else { 0 };
            let vezes = if grande { 100_000 } else { 1 };
            let partes: Vec<Parte> = partes.into_iter().map(|p| Parte { valor: p.valor * vezes, ..p }).collect();
            Produto {
                id,
                nome: if grande { COMPRIDO.into() } else { (*nome).into() },
                slug: (*slug).into(),
                marca: None,
                natureza: if produto { "produto" } else { "interno" }.into(),
                categoria: produto.then(|| if i == 6 { "crm" } else { "saas" }.into()),
                unidade: unidade.map(|u| if grande { COMPRIDO.into() } else { u.into() }),
                versao: (i % 3 != 2).then(|| format!("v2026.12.{}", i + 1)),
                responsavel: (i % 2 == 0).then(|| if grande { COMPRIDO.into() } else { "Rita Sampaio".into() }),
                ativo: i != 6,
                desde: (i % 4 != 3).then(|| hoje - Days::new(300 + i as u64 * 40)),
                base_url: match i {
                    0 if pior => Some(SEM_ESPACO.into()),
                    0 | 1 | 4 => Some(format!("https://{slug}.exemplo.com.br")),
                    _ => None,
                },
                url_acesso: (i < 3).then(|| format!("https://app.{slug}.exemplo.com.br")),
                tem_chave: matches!(i, 0 | 1),
                capacidades: if matches!(i, 0 | 1) { vec!["sincroniza".into(), "gerencia_licenca".into()] } else { vec![] },
                muda_de_lado: precos.is_empty(),
                clientes: partes.iter().map(|p| p.clientes).sum::<i64>() * vezes,
                cancelados: [1, 9, 0, 0, 4, 0, 2, 0, 0][i],
                mensal: partes.iter().map(|p| p.valor).sum::<i64>() + mensal_modulos,
                mensal_modulos,
                modulos: if i == 0 { 3 } else { 0 },
                sem_preco: precos.is_empty(),
                tarefas: [31, 22, 0, 8, 14, 40, 3, 5, 0][i],
                precos,
                partes,
            }
        })
        .collect();
    sistemas.sort_by(|a, b| a.nome.cmp(&b.nome));
    Catalogo {
        marca: "demo".into(),
        sistemas,
        revendas: REVENDAS.iter().zip(1..).map(|(n, id)| Opcao { id, nome: (*n).into() }).collect(),
    }
}

pub fn historico(id: Id, agora: NaiveDateTime, pior: bool) -> Historico {
    let mudou = |campo: &str, de: Option<&str>, para: Option<&str>| Mudou { campo: campo.into(), de: de.map(Into::into), para: para.map(Into::into) };
    let evento = |horas: i64, acao: &str, preco: Option<&str>, por: &str, mudou: Vec<Mudou>| Evento {
        acao: acao.into(),
        preco: preco.map(Into::into),
        por: por.into(),
        em: agora - TimeDelta::hours(horas),
        mudou,
    };
    let mut eventos = vec![
        evento(3, "alterou", None, "Rita Sampaio", vec![mudou("Versão", Some("v2026.11.4"), Some("v2026.12.1")), mudou("Responsável", None, Some("Rita Sampaio"))]),
        evento(29, "excluiu", Some("Promoção de inverno"), "Otávio Brandt", vec![mudou("Preço", Some("R$ 49,00"), None), mudou("Vale desde", Some("01/07/2026"), None)]),
        evento(200, "criou", Some("Growth"), "Otávio Brandt", vec![mudou("Preço", None, Some("R$ 299,00")), mudou("Limite de unidades", None, Some("20"))]),
        evento(3000, "criou", None, "Sistema", vec![mudou("Nome", None, Some(SISTEMAS[(id as usize).clamp(1, 9) - 1].0))]),
    ];
    if pior {
        eventos[0].mudou.push(mudou("Endereço da API", Some(SEM_ESPACO), Some(SEM_ESPACO)));
    }
    Historico { eventos, mais: pior }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn a_demonstracao_mostra_todos_os_estados() {
        let hoje = "2026-12-28".parse().unwrap();
        for pior in [false, true] {
            let c = catalogo(hoje, pior).sistemas;
            let tem = |f: fn(&Produto) -> bool| assert!(c.iter().any(f));
            tem(|p| p.natureza == "interno");
            tem(|p| !p.ativo);
            tem(|p| p.natureza == "produto" && p.sem_preco);
            tem(|p| p.partes.iter().any(|x| x.preco.is_none()));
            tem(|p| p.precos.iter().any(|x| !x.vigente) && p.precos.iter().any(|x| x.revenda.is_some()));
            tem(|p| p.mensal_modulos > 0);
        }
    }
}
