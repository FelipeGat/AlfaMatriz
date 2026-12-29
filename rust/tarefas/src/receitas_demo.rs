//! Receitas de mentira, para a demonstração. Nenhuma empresa, cobrança ou valor daqui existe.

use chrono::{Days, Months, NaiveDate, NaiveDateTime};

use crate::banco::instante;
use crate::dominio::Id;
use crate::faturamento::{Linha, Mes};
use crate::historia::{Evento, Mudou};
use crate::receitas::*;

const COMPRIDO: &str = "Associação Beneficente dos Proprietários e Moradores do Loteamento Residencial Parque das Palmeiras Imperiais do Sul";
/// Os números são os mesmos de Revendas e clientes.
const REVENDAS: [&str; 5] = ["Conecta Sistemas", "Grupo Integra", "Parceria Norte", "Revenda Litoral", "Soluções do Vale"];
const CLIENTES: [&str; 6] = [
    "Academia Passo Firme", "Condomínio Jardim das Acácias", "Escola Caminho Aberto", "Padaria Trigo Dourado", "Residencial Mirante da Serra",
    "Transportadora Rota Leste",
];

#[derive(Clone, Copy)]
enum De {
    Revenda(usize),
    Cliente(usize),
    Ninguem,
}
struct Molde {
    de: De,
    descricao: &'static str,
    tipo: &'static str,
    valor: i64,
    /// Dias a partir de hoje.
    vence: i64,
    /// Há quantos dias entrou, e quanto.
    pago: Option<(u64, i64)>,
    boleto: Option<&'static str>,
    cancelada: bool,
}

fn moldes() -> Vec<Molde> {
    let m = |de, descricao, tipo, valor, vence| Molde { de, descricao, tipo, valor, vence, pago: None, boleto: None, cancelada: false };
    vec![
        Molde { boleto: Some("cancelled"), ..m(De::Revenda(2), "Licenciamento", "locacao_sistema", 199_800, -48) },
        m(De::Cliente(1), "Locação AlfaControl", "locacao_cliente", 48_000, -21),
        Molde { boleto: Some("rejected"), ..m(De::Revenda(0), "Licenciamento", "locacao_sistema", 89_700, -18) },
        m(De::Cliente(3), "Relatório sob medida", "avulsa", 35_050, -6),
        Molde { boleto: Some("pending"), ..m(De::Revenda(4), "Licenciamento", "locacao_sistema", 29_500, 0) },
        m(De::Cliente(4), "Locação AlfaControl", "locacao_cliente", 52_000, 1),
        Molde { boleto: Some("in_process"), ..m(De::Revenda(3), "Licenciamento", "locacao_sistema", 24_900, 2) },
        Molde { pago: Some((3, 118_000)), boleto: Some("approved"), ..m(De::Revenda(0), "Licenciamento", "locacao_sistema", 118_000, -4) },
        Molde { pago: Some((8, 40_000)), ..m(De::Cliente(0), "Implantação e treinamento", "direta", 45_000, -9) },
        Molde { pago: Some((12, 31_000)), ..m(De::Cliente(2), "Locação AlfaHome", "locacao_cliente", 31_000, -12) },
        Molde { pago: Some((14, 12_000)), ..m(De::Ninguem, "Venda de equipamento usado", "avulsa", 12_000, -14) },
        Molde { cancelada: true, ..m(De::Cliente(5), "Horas de suporte presencial", "avulsa", 60_000, -10) },
        Molde { pago: Some((36, 96_300)), ..m(De::Revenda(1), "Licenciamento", "locacao_sistema", 96_300, -40) },
    ]
}

fn todas(hoje: NaiveDate, pior: bool) -> Vec<Receita> {
    let dia = |n: i64| if n < 0 { hoje - Days::new(n.unsigned_abs()) } else { hoje + Days::new(n.unsigned_abs()) };
    let nome = |id: usize, lista: &[&str], comprido: bool| Some(Nome { id: id as Id + 1, nome: if comprido { COMPRIDO.into() } else { lista[id].into() } });
    let voltas = if pior { 9 } else { 1 };
    (0..voltas)
        .flat_map(|v| moldes().into_iter().enumerate().map(move |(i, m)| (v, i, m)))
        .map(|(v, i, m)| {
            let comprido = pior && (i + v) % 3 == 0;
            let vezes = if comprido { 100_000 } else { 1 };
            let vencimento = dia(m.vence - v as i64 * 3);
            let mes = Mes::de(vencimento - Months::new(1));
            Receita {
                id: (400 + v * 20 + i) as Id,
                descricao: if comprido { format!("{} {COMPRIDO}", m.descricao) } else { format!("{} {}", m.descricao, mes.comeco().format("%m/%Y")) },
                tipo: m.tipo.into(),
                status: if m.cancelada { "cancelado" } else if m.pago.is_some() { "pago" } else { "pendente" }.into(),
                valor: m.valor * vezes,
                vencimento,
                pago_em: m.pago.map(|p| hoje - Days::new(p.0)),
                valor_pago: m.pago.map(|p| p.1 * vezes),
                competencia: m.tipo.starts_with("locacao").then(|| mes.chave()),
                forma: m.boleto.map(|_| "boleto".into()),
                conta: (i % 4 != 1).then_some(1),
                documento: Some("11222333000181".into()),
                sistema: matches!(m.de, De::Cliente(1 | 4)).then_some(1),
                boleto: m.boleto.map(|s| Boleto { status: Some(s.into()), url: Some("https://exemplo.invalid/boleto".into()) }),
                anexos: i64::from(i % 5 == 2),
                revenda: match m.de {
                    De::Revenda(r) => nome(r, &REVENDAS, comprido),
                    De::Cliente(c) => nome(c % 5, &REVENDAS, comprido),
                    De::Ninguem => None,
                },
                cliente: match m.de {
                    De::Cliente(c) => nome(c, &CLIENTES, comprido),
                    _ => None,
                },
            }
        })
        .collect()
}

fn contas(pior: bool) -> Vec<Conta> {
    let conta = |id, nome: &str, ativa| Conta { id, nome: nome.into(), ativa };
    vec![conta(1, "Banco da Alfa", true), conta(2, if pior { COMPRIDO } else { "Caixa do escritório" }, true), conta(3, "Conta antiga", false)]
}

pub fn receitas(periodo: Periodo, hoje: NaiveDate, pior: bool) -> Receitas {
    let dentro = |d: NaiveDate| periodo.de.is_none_or(|de| d >= de) && periodo.ate.is_none_or(|ate| d <= ate);
    let mut itens = todas(hoje, pior);
    itens.retain(|r| r.status == "pendente" || dentro(r.vencimento) || r.pago_em.is_some_and(dentro));
    itens.sort_by_key(|r| std::cmp::Reverse((r.vencimento, r.id)));
    // Do mês passado ficou uma sem cobrar; dos próximos, ainda não chegou a hora de nenhuma.
    let mut previstas: Vec<_> = [(0, 1, 96_300, None), (1, 0, 109_700, None), (1, 2, 199_800, Some(11)), (1, 3, 24_900, None), (2, 0, 109_700, None), (2, 2, 199_800, Some(11))]
        .into_iter()
        .map(|(n, r, valor, dia)| {
            let mes = Mes::de(Mes::de(hoje - Months::new(1)).comeco() + Months::new(n));
            Prevista {
                revenda: Nome { id: r as Id + 1, nome: if pior && r == 2 { COMPRIDO.into() } else { REVENDAS[r].into() } },
                competencia: mes.chave(),
                vencimento: mes.vencimento(dia),
                valor,
            }
        })
        .filter(|p| dentro(p.vencimento))
        .collect();
    previstas.sort_by_key(|p: &Prevista| p.vencimento);
    Receitas { marca: "demo".into(), hoje, periodo, itens, cortada: pior, previstas, contas: contas(pior) }
}

pub fn ficha(id: Id, agora: NaiveDateTime, pior: bool) -> Option<Ficha> {
    let receita = todas(agora.date(), pior).into_iter().find(|r| r.id == id)?;
    let passou = |h: i64| agora - chrono::Duration::hours(h);
    let licenca = receita.tipo == "locacao_sistema";
    let linha = |nome: &str, slug: &str, quantos: i64, valor: i64| Linha { nome: nome.into(), slug: slug.into(), quantos, valor, licenca: valor, ..Linha::default() };
    let parte = receita.valor / 3;
    let evento = |acao: &str, h: i64, mudou: Vec<Mudou>| Evento { acao: acao.into(), por: "Marina Prado".into(), em: passou(h), arquivo: None, mudou };
    let mudou = |campo: &str, de: Option<&str>, para: &str| Mudou { campo: campo.into(), de: de.map(Into::into), para: Some(para.into()) };
    let mut historico = vec![];
    if receita.status == "pago" {
        historico.push(evento("alterou", 30, vec![mudou("Situação", Some("Em aberto"), "Recebida"), mudou("Conta", None, "Banco da Alfa")]));
    }
    if receita.anexos > 0 {
        historico.push(Evento { arquivo: Some("nota-fiscal.pdf".into()), ..evento("baixou", 52, vec![]) });
    }
    historico.push(evento("alterou", 200, vec![mudou("Vencimento", Some("01/12/2026"), "05/12/2026")]));
    historico.push(evento("criou", 720, vec![]));
    let vale = receita.boleto.as_ref().is_some_and(|b| b.status.as_deref() != Some("rejected"));
    Some(Ficha {
        criada_em: Some(instante(passou(720))),
        linha_digitavel: vale.then(|| "00000.00000 00000.000000 00000.000000 0 00000000000000".into()),
        boleto_emitido_em: receita.boleto.as_ref().map(|_| instante(passou(700))),
        boleto_conferido_em: receita.boleto.as_ref().map(|_| instante(passou(1))),
        boleto_erro: None,
        boleto_automatico: receita.revenda.as_ref().is_some_and(|r| r.id == 3) && licenca,
        linhas: if licenca {
            vec![linha(if pior { COMPRIDO } else { "AlfaControl" }, "alfacontrol", 14, receita.valor - parte), linha("AlfaGym", "alfagym", 9, parte)]
        } else {
            vec![]
        },
        anexos: (0..receita.anexos)
            .map(|i| Anexo {
                id: i as Id + 1,
                tipo: "nf".into(),
                nome: if pior { format!("{COMPRIDO}.pdf") } else { "nota-fiscal.pdf".into() },
                tamanho: 184_320,
                em: Some(instante(passou(60))),
            })
            .collect(),
        historico: Some(historico),
        mais_historico: false,
        receita,
    })
}

pub fn listas(pior: bool) -> Listas {
    let uma = |i: usize, nome: &str, revenda| DaRevenda {
        id: i as Id + 1,
        nome: if pior && i == 0 { COMPRIDO.into() } else { nome.into() },
        revenda,
        conta: (i == 0).then_some(1),
    };
    Listas {
        revendas: REVENDAS.iter().enumerate().map(|(i, n)| uma(i, n, None)).collect(),
        clientes: CLIENTES.iter().enumerate().map(|(i, n)| uma(i, n, Some(i as Id % 5 + 1))).collect(),
        sistemas: ["AlfaControl", "AlfaGym", "AlfaHealth"].iter().enumerate().map(|(i, n)| Nome { id: i as Id + 1, nome: (*n).into() }).collect(),
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn a_demonstracao_mostra_todos_os_estados() {
        // Também no dia 1º e no fim do mês, quando quase tudo cai fora do mês de hoje.
        for hoje in ["2026-12-29", "2027-01-01", "2027-02-28"].map(|d| d.parse::<NaiveDate>().unwrap()) {
            let r = receitas(Quando::default().periodo(hoje), hoje, false);
            assert!(r.itens.iter().any(|x| x.status == "pendente" && x.vencimento < hoje) && !r.previstas.is_empty());
            assert!(r.itens.iter().all(|x| ficha(x.id, hoje.and_hms_opt(10, 0, 0).unwrap(), false).is_some()));
            assert_eq!(receitas(Periodo { de: None, ate: None }, hoje, false).itens.len(), moldes().len());
        }
    }
}
