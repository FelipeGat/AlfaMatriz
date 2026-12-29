//! Cobrança de revendas de mentira, para a demonstração. Nenhuma empresa, boleto ou valor daqui existe.

use chrono::{Days, Months, NaiveDate, NaiveDateTime};

use crate::banco::instante;
use crate::boletos::*;
use crate::dominio::Id;
use crate::faturamento::Mes;
use crate::receitas::Conta;

const COMPRIDO: &str = "Associação Beneficente dos Proprietários e Moradores do Loteamento Residencial Parque das Palmeiras Imperiais do Sul";
/// Os números são os mesmos de Receitas e Faturamento.
const REVENDAS: [(Id, &str, bool); 5] =
    [(3, "Parceria Norte", true), (5, "Soluções do Vale", true), (1, "Conecta Sistemas", false), (2, "Grupo Integra", false), (4, "Revenda Litoral", false)];
const CLIENTES: [&str; 20] = [
    "Academia Passo Firme", "Arena Beira Mar", "Box Maré Alta", "Centro de Treinamento Impulso", "Clínica Boa Medida", "Clube Recreativo Primavera",
    "Colégio Semente Nova", "Condomínio Jardim das Acácias", "Condomínio Vila das Flores", "Creche Pequenos Passos", "Edifício Solar dos Ipês",
    "Escola Caminho Aberto", "Farmácia Vale Verde", "Hotel Estação Central", "Laboratório Precisa", "Padaria Trigo Dourado", "Pousada Recanto do Rio",
    "Residencial Bosque Sereno", "Residencial Mirante da Serra", "Studio Corpo em Dia",
];

struct Uso {
    sistema: Id,
    nome: &'static str,
    slug: &'static str,
    preco: Option<i64>,
    clientes: usize,
    /// Um a cada tantos é teste ou cortesia.
    livre: usize,
}

fn produtos(revenda: Id, pior: bool) -> Vec<Produto> {
    let u = |sistema, nome, slug, preco, clientes, livre| Uso { sistema, nome, slug, preco, clientes, livre };
    let usos = match revenda {
        3 => vec![u(1, "AlfaControl", "alfacontrol", Some(9_990), 9, 4), u(2, "AlfaGym", "alfagym", Some(7_990), 12, 9), u(5, "AlfaJornada", "alfajornada", Some(9_990), 2, 9)],
        5 => vec![u(2, "AlfaGym", "alfagym", Some(7_990), 3, 9), u(5, "AlfaJornada", "alfajornada", None, 1, 9)],
        1 => vec![u(1, "AlfaControl", "alfacontrol", None, 14, 99)],
        2 => vec![u(2, "AlfaGym", "alfagym", None, 8, 99)],
        _ => vec![],
    };
    usos.into_iter()
        .map(|u| {
            let quantos = if pior { u.clientes * 14 } else { u.clientes };
            let clientes: Vec<Cliente> = (0..quantos)
                .map(|i| Cliente {
                    id: u.sistema * 1000 + i as Id,
                    nome: if pior && i % 6 == 0 { COMPRIDO.into() } else { CLIENTES[(i + u.sistema as usize) % 20].into() },
                    cobra: (i + 1) % u.livre != 0,
                })
                .collect();
            let cobrados = clientes.iter().filter(|c| c.cobra).count() as i64;
            let preco = u.preco.map(|p| if pior { p * 1000 } else { p });
            Produto {
                sistema: u.sistema,
                nome: if pior && u.sistema == 1 { COMPRIDO.into() } else { u.nome.into() },
                slug: u.slug.into(),
                marca: None,
                preco,
                outro_preco: (pior && u.preco.is_none()).then(|| COMPRIDO.into()),
                quantos: cobrados,
                valor: preco.unwrap_or(0) * cobrados,
                fechado: false,
                clientes,
            }
        })
        .collect()
}

fn cobrancas(r: &Revenda, agora: NaiveDateTime, pior: bool) -> Vec<Cobranca> {
    let hoje = agora.date();
    let passou = |h: i64| instante(agora - chrono::Duration::hours(h));
    let dia = |n: i64| if n < 0 { hoje - Days::new(n.unsigned_abs()) } else { hoje + Days::new(n.unsigned_abs()) };
    // Quando vence, quanto, a situação, o boleto e o erro da última tentativa.
    type Molde = (i64, i64, &'static str, Option<(&'static str, &'static str)>, Option<&'static str>);
    let moldes: Vec<Molde> = match r.id {
        3 => vec![
            (12, 206_700, "pendente", Some(("pending", "pending_waiting_payment")), None),
            (-18, 199_800, "pendente", Some(("rejected", "rejected_by_bank")), None),
            (-48, 189_810, "pendente", Some(("cancelled", "expired")), Some("Não consegui conferir o boleto antigo, e não emiti outro. O Mercado Pago não respondeu.")),
            (-79, 179_820, "pago", Some(("approved", "accredited")), None),
            (-109, 169_830, "pago", Some(("approved", "accredited")), None),
            (-140, 159_840, "cancelado", None, None),
        ],
        5 => vec![(9, 23_970, "pendente", None, None), (-21, 23_970, "pago", None, None)],
        1 => vec![(4, 89_700, "pendente", None, None)],
        _ => vec![],
    };
    moldes
        .into_iter()
        .enumerate()
        .map(|(i, (vence, valor, status, boleto, erro))| {
            let vencimento = dia(vence);
            let mes = Mes::de(vencimento - Months::new(1));
            let vivo = boleto.is_some_and(|b| !matches!(b.0, "cancelled" | "rejected"));
            let valor = if pior { valor * 1000 } else { valor };
            let (emitir, impedimento) = o_que_emitir(status, valor, vencimento, boleto.map(|b| Some(b.0)), true, Some(r), hoje);
            Cobranca {
                id: r.id * 100 + i as Id,
                descricao: format!("Licenciamento {}", mes.comeco().format("%m/%Y")),
                competencia: Some(mes.chave()),
                valor,
                status: status.into(),
                vencimento,
                pago_em: (status == "pago").then(|| vencimento - Days::new(1)),
                valor_pago: (status == "pago").then_some(valor),
                boleto: boleto.map(|(status, detalhe)| Boleto {
                    status: Some(status.into()),
                    detalhe: Some(detalhe.into()),
                    url: Some("https://exemplo.invalid/boleto".into()),
                    linha: vivo.then(|| "00000.00000 00000.000000 00000.000000 0 00000000000000".into()),
                    emitido_em: Some(passou(24 * (9 - vence).max(1))),
                    conferido_em: Some(passou(if status == "approved" { 24 * (2 - vence) } else { 1 })),
                }),
                erro: erro.map(Into::into),
                emitir,
                impedimento,
            }
        })
        .collect()
}

fn revenda((id, nome, por_cliente): (Id, &str, bool), agora: NaiveDateTime, pior: bool) -> Revenda {
    let hoje: NaiveDate = agora.date();
    let s = |t: &str| Some(t.to_owned());
    let completa = id == 3;
    let dia = [None, Some(11), Some(20)][if completa { 1 } else if id == 5 { 2 } else { 0 }];
    let produtos = produtos(id, pior);
    // Quem já tem a cobrança deste mês mostra a conta do outro.
    let mes = if por_cliente { Mes::de(hoje).proximo() } else { Mes::de(hoje) };
    let mut r = Revenda {
        id,
        nome: if pior && id != 5 { COMPRIDO.into() } else { nome.into() },
        por_cliente,
        dia,
        cnpj: (id != 4).then(|| "11.222.333/0001-81".into()),
        email: if completa { s(if pior { "financeirocontasapagarerecebermatrizefiliais@associacaodosproprietariosemoradoresdoparque.exemplo.com.br" } else { "financeiro@exemplo.com.br" }) } else { None },
        cep: if completa { s("77000-000") } else { None },
        logradouro: if completa { s("Avenida das Palmeiras") } else { None },
        numero: if completa { s("450") } else { None },
        bairro: if completa { s("Centro") } else { None },
        cidade: if por_cliente { s("Palmas") } else { None },
        uf: if por_cliente { s("TO") } else { None },
        conta: completa.then_some(1),
        conta_vale: completa,
        proximo: Some(Proximo { competencia: mes.chave(), vencimento: mes.vencimento(dia), sai_em: mes.proximo().comeco(), total: produtos.iter().map(|p| p.valor).sum() }),
        produtos,
        ..Revenda::default()
    };
    r.falta = r.faltando();
    r.cobrancas = cobrancas(&r, agora, pior);
    r
}

pub fn boletos(agora: NaiveDateTime, pior: bool) -> Boletos {
    let conta = |id, nome: &str, ativa| Conta { id, nome: nome.into(), ativa };
    Boletos {
        marca: "demo".into(),
        hoje: agora.date(),
        configurado: true,
        revendas: REVENDAS.into_iter().map(|r| revenda(r, agora, pior)).collect(),
        contas: vec![conta(1, "Banco da Alfa", true), conta(2, if pior { COMPRIDO } else { "Caixa do escritório" }, true), conta(3, "Conta antiga", false)],
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn a_demonstracao_mostra_todos_os_estados() {
        for hoje in ["2026-12-29", "2027-01-01", "2027-02-28"].map(|d| d.parse::<NaiveDate>().unwrap()) {
            for pior in [false, true] {
                let b = boletos(hoje.and_hms_opt(10, 0, 0).unwrap(), pior);
                let todas = || b.revendas.iter().flat_map(|r| &r.cobrancas);
                assert!(todas().any(|c| c.emitir == Some(Emitir::ComOutroDia)) && todas().any(|c| c.impedimento.is_some()));
                assert!(b.revendas.iter().any(|r| r.falta.is_empty()) && b.revendas.iter().any(|r| r.por_cliente && !r.falta.is_empty()));
                for r in &b.revendas {
                    assert_eq!(r.proximo.as_ref().unwrap().total, r.produtos.iter().map(|p| p.valor).sum::<i64>());
                }
            }
        }
    }
}
