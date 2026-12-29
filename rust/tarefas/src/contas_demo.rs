//! Caixa de mentira, para a demonstração: o que Receitas e Despesas da demonstração já pagaram, e uns meses antes
//! disso. Nenhuma conta ou valor daqui existe.

use std::collections::BTreeMap;

use chrono::{Days, Months, NaiveDate, NaiveDateTime};

use crate::banco::instante;
use crate::contas::*;
use crate::dominio::Id;
use crate::faturamento::Mes;
use crate::historia::{Evento, Mudou};
use crate::receitas::Periodo;
use crate::{despesas_demo, receitas_demo};

const SEMPRE: Periodo = Periodo { de: None, ate: None };

/// Do mais antigo para o mais novo, com o saldo já somado.
fn todos(hoje: NaiveDate, pior: bool) -> Vec<Movimento> {
    let mut m = vec![];
    let mut por = |conta: Id, tipo: &str, descricao: String, valor: i64, data: NaiveDate, origem| {
        m.push(Movimento { id: 0, conta, tipo: tipo.into(), descricao, valor, saldo: 0, data, origem });
    };
    let mes = |atras: u32| Mes::de(Mes::de(hoje).comeco() - Months::new(atras));
    // No pior caso ninguém nunca disse quanto havia, e a conta fica no vermelho.
    if !pior {
        por(1, "ajuste", "Saldo inicial".into(), 842_015, mes(7).comeco(), None);
        por(1, "ajuste", "Acerto de saldo".into(), -1_290, mes(3).fim(), None);
    }
    por(2, "ajuste", "Saldo inicial".into(), 30_000, mes(4).comeco(), None);
    por(3, "ajuste", "Saldo inicial".into(), 51_200, mes(7).comeco(), None);
    por(3, "transferencia", "Encerramento da conta".into(), -51_200, mes(6).comeco(), None);
    for (atras, entrou) in [(7, 402_000), (6, 361_500), (5, 418_900), (4, 297_300), (3, 455_000)] {
        let quando = |d: u64| mes(atras).comeco() + Days::new(d);
        por(1, "entrada", format!("Licenciamentos {}", mes(atras + 1).comeco().format("%m/%Y")), entrou, quando(6), None);
        for (descricao, valor, dia) in [("Aluguel da sala", 185_000, 9), ("Honorários da contabilidade", 65_000, 19), ("Servidores de produção", 48_990, 4), ("Energia elétrica", 23_860, 26)] {
            por(1, "saida", descricao.into(), -valor, quando(dia), None);
        }
    }
    por(2, "saida", "Café e material de limpeza".into(), -8_640, hoje - Days::new(5), None);
    por(2, "saida", "Correio".into(), -3_275, hoje - Days::new(1), None);
    for r in receitas_demo::receitas(SEMPRE, hoje, pior).itens {
        if let (Some(data), Some(valor), Some(conta)) = (r.pago_em, r.valor_pago, r.conta) {
            let nome = r.cliente.or(r.revenda).map(|n| n.nome);
            por(conta, "entrada", r.descricao, valor, data, Some(DeOnde { tela: "receitas", id: r.id, nome }));
        }
    }
    for d in despesas_demo::despesas(SEMPRE, hoje, pior).itens {
        if let (Some(data), Some(valor), Some(conta)) = (d.pago_em, d.valor_pago, d.conta) {
            por(conta, "saida", d.descricao, -valor, data, Some(DeOnde { tela: "despesas", id: d.id, nome: d.fornecedor.map(|n| n.nome) }));
        }
    }
    m.sort_by_key(|x| x.data);
    let mut saldos: BTreeMap<Id, i64> = BTreeMap::new();
    for (i, x) in m.iter_mut().enumerate() {
        let s = saldos.entry(x.conta).or_default();
        *s += x.valor;
        (x.id, x.saldo) = (i as Id + 1, *s);
    }
    m
}

fn contas(tudo: &[Movimento], pior: bool) -> Vec<Conta> {
    let comprido = "Conta conjunta da Associação dos Proprietários e Moradores do Loteamento Residencial Parque das Palmeiras";
    [(1, "Banco da Alfa", "corrente", Some(("077", "0001", "123456-7")), true), (2, if pior { comprido } else { "Caixa do escritório" }, "caixa", None, true), (3, "Conta antiga", "poupanca", Some(("104", "0420", "9988-1")), false)]
        .into_iter()
        .map(|(id, nome, tipo, banco, ativa)| {
            let dela = || tudo.iter().filter(move |m| m.conta == id);
            Conta {
                id,
                nome: nome.into(),
                tipo: tipo.into(),
                banco: banco.map(|b| b.0.into()),
                agencia: banco.map(|b| b.1.into()),
                numero: banco.map(|b| b.2.into()),
                ativa,
                saldo: dela().map(|m| m.valor).sum(),
                lancamentos: dela().count() as i64,
                acertada: dela().any(|m| m.tipo == "ajuste"),
            }
        })
        .collect()
}

pub fn caixa(periodo: Periodo, hoje: NaiveDate, pior: bool) -> Caixa {
    let tudo = todos(hoje, pior);
    let contas = contas(&tudo, pior);
    let mut dias: BTreeMap<(NaiveDate, Id), i64> = BTreeMap::new();
    for m in &tudo {
        *dias.entry((m.data, m.conta)).or_default() += m.valor;
    }
    let ate = Mes::de(hoje).fim();
    let despesas = despesas_demo::despesas(SEMPRE, hoje, pior).itens;
    let tres_meses = despesas.iter().filter(|d| d.status != "cancelado" && d.vencimento >= hoje - Months::new(3) && d.vencimento <= hoje);
    let adiante = Adiante {
        ate,
        a_receber: receitas_demo::receitas(SEMPRE, hoje, pior).itens.iter().filter(|r| r.status == "pendente" && r.vencimento <= ate).map(|r| r.valor).sum(),
        a_pagar: despesas.iter().filter(|d| d.status == "em_aberto" && d.vencimento <= ate).map(|d| d.valor).sum(),
        gasto_por_mes: tres_meses.map(|d| d.valor).sum::<i64>() / 3,
    };
    let itens = tudo.into_iter().rev().filter(|m| periodo.de.is_none_or(|de| m.data >= de) && periodo.ate.is_none_or(|ate| m.data <= ate)).collect();
    Caixa {
        marca: "demo".into(),
        hoje,
        periodo,
        contas,
        itens,
        cortada: pior,
        dias: dias.into_iter().map(|((dia, conta), valor)| NoDia { dia, conta, valor }).collect(),
        adiante,
    }
}

pub fn ficha(id: Id, agora: NaiveDateTime, pior: bool) -> Option<Ficha> {
    let conta = contas(&todos(agora.date(), pior), pior).into_iter().find(|c| c.id == id)?;
    let evento = |acao: &str, h: i64, mudou| Evento { acao: acao.into(), por: "Marina Prado".into(), em: agora - chrono::Duration::hours(h), arquivo: None, mudou };
    let mut historico = vec![evento("criou", 5200, vec![])];
    if !conta.ativa {
        historico.insert(0, evento("alterou", 4300, vec![Mudou { campo: "Situação".into(), de: Some("Ativa".into()), para: Some("Desativada".into()) }]));
    }
    Some(Ficha {
        usos: if id == 1 { Usos { receitas: 5, despesas: 4, recorrentes: 7, revendas: 1 } } else { Usos::default() },
        conta,
        criada_em: Some(instante(agora - chrono::Duration::hours(5200))),
        historico: Some(historico),
        mais_historico: false,
    })
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_extrato_bate_com_o_saldo() {
        for hoje in ["2026-12-29", "2027-01-01", "2027-02-28"].map(|d| d.parse::<NaiveDate>().unwrap()) {
            for pior in [false, true] {
                let c = caixa(SEMPRE, hoje, pior);
                for conta in &c.contas {
                    assert_eq!(c.itens.iter().find(|m| m.conta == conta.id).map(|m| m.saldo), Some(conta.saldo));
                    assert_eq!(c.dias.iter().filter(|d| d.conta == conta.id).map(|d| d.valor).sum::<i64>(), conta.saldo);
                    assert!(ficha(conta.id, hoje.and_hms_opt(10, 0, 0).unwrap(), pior).is_some());
                }
                assert!(c.itens.iter().any(|m| m.origem.is_some()) && c.contas.iter().any(|x| !x.acertada) == pior);
            }
        }
    }
}
