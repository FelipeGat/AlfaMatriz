//! Um fechamento de mentira, para a demonstração. Nenhuma revenda, cliente ou valor daqui existe.

use chrono::{Days, NaiveDate};

use crate::dominio::Id;
use crate::faturamento::*;

const COMPRIDO: &str = "Associação Beneficente dos Proprietários e Moradores do Loteamento Residencial Parque das Palmeiras Imperiais do Sul";
/// Os números são os mesmos da lista de sistemas do quadro.
const PRODUTOS: [(&str, &str, &str); 5] = [
    ("AlfaControl", "alfacontrol", "condomínio ativo"),
    ("AlfaGym", "alfagym", "academia ativa"),
    ("AlfaHealth", "alfamed", "vidas agregadas"),
    ("AlfaHome", "alfahome", "família"),
    ("AlfaJornada", "alfajornada", "funcionário ativo"),
];
const CLIENTES: [&str; 12] = [
    "Academia Passo Firme", "Arena Beira Mar", "Box Maré Alta", "Centro de Treinamento Impulso", "Condomínio Jardim das Acácias",
    "Edifício Solar dos Ipês", "Escola Caminho Aberto", "Padaria Trigo Dourado", "Residencial Bosque Sereno", "Residencial Mirante da Serra",
    "Studio Corpo em Dia", "Transportadora Rota Leste",
];

struct Conta<'a> {
    produto: usize,
    /// Os que contam e os que ficam de fora.
    clientes: (usize, usize),
    fora: Fora,
    preco: Option<(&'a str, &'a str, i64)>,
    modulos: i64,
}

fn linha(c: Conta, pior: bool) -> Linha {
    let (nome, slug, unidade) = PRODUTOS[c.produto];
    let (contam, fora) = c.clientes;
    let clientes = (0..contam + fora)
        .map(|i| Cliente {
            id: Some(i as Id + 1),
            nome: if pior && i % 4 == 1 { COMPRIDO.into() } else { CLIENTES[(i + c.produto * 3) % CLIENTES.len()].into() },
            fora: (i >= contam).then_some(c.fora),
        })
        .collect();
    let licenca = c.preco.map_or(0, |p| p.2);
    Linha {
        sistema: Some(c.produto as Id + 1),
        nome: if pior && c.produto == 0 { COMPRIDO.into() } else { nome.into() },
        slug: slug.into(),
        unidade: Some(if pior { COMPRIDO.into() } else { unidade.into() }),
        situacao: match (contam, &c.preco) {
            (0, _) => Situacao::SemCliente,
            (_, None) => Situacao::SemPreco,
            _ => Situacao::Cobra,
        },
        quantos: contam as i64,
        clientes,
        preco: c.preco.map(|p| p.0.into()),
        calculo: c.preco.map(|p| p.1.into()),
        licenca,
        modulos: if c.modulos > 0 { vec![Modulo { codigo: "portaria".into(), nome: "Portaria remota".into(), clientes: 2, valor: c.modulos }] } else { vec![] },
        valor_modulos: c.modulos,
        valor: licenca + c.modulos,
        ..Linha::default()
    }
}

pub fn ciclo(mes: Mes, hoje: NaiveDate, pior: bool) -> Ciclo {
    let atual = Mes::de(hoje);
    let conta = |produto, clientes, preco, modulos| linha(Conta { produto, clientes, fora: Fora::Contrato, preco, modulos }, pior);
    let livre = |produto, clientes, preco| linha(Conta { produto, clientes, fora: Fora::NaoCobrado, preco, modulos: 0 }, pior);
    let mut n = 0;
    let mut revenda = |nome: &str, por_cliente: bool, dia: Option<u32>, linhas: Vec<Linha>| {
        n += 1;
        Revenda {
            id: Some(n),
            nome: nome.into(),
            por_cliente,
            vencimento: mes.vencimento(dia),
            total: linhas.iter().map(|l| l.valor).sum(),
            linhas,
            ..Revenda::default()
        }
    };
    let mut revendas = vec![
        revenda("Conecta Sistemas", false, None, vec![
            conta(0, (12, 2), Some(("Growth", "R$ 299 fechado, até 20 + módulos R$ 198", 29_900)), 19_800),
            conta(2, (2, 0), Some(("Start", "R$ 400 fechado, até 300", 40_000)), 0),
        ]),
        revenda("Grupo Integra", false, None, vec![
            conta(1, (34, 0), None, 0),
            conta(4, (18, 0), Some(("Único", "18 × R$ 2,50", 4500)), 0),
        ]),
        revenda("Parceria Norte", true, Some(11), vec![
            livre(0, (9, 6), Some(("Por cliente", "9 × R$ 99,90", 89_910))),
            livre(1, (11, 1), Some(("Por cliente", "11 × R$ 99,90", 109_890))),
            livre(4, (0, 3), None),
        ]),
        revenda("Revenda Litoral", false, None, vec![conta(1, (14, 0), Some(("Growth", "R$ 249 fechado, até 30", 24_900)), 0)]),
        revenda("Soluções do Vale", false, Some(20), vec![conta(4, (118, 0), Some(("Único", "118 × R$ 2,50", 29_500)), 0)]),
    ];
    if pior {
        let modelo = revendas.clone();
        for i in 0..9 {
            let mut r = modelo[i % 5].clone();
            r.id = Some(100 + i as Id);
            if i % 3 == 0 {
                r.nome = COMPRIDO.into();
                for l in &mut r.linhas {
                    l.licenca *= 1_000_000;
                    l.valor = l.licenca + l.valor_modulos;
                }
                r.total = r.linhas.iter().map(|l| l.valor).sum();
            }
            revendas.push(r);
        }
    }
    // Mês passado já foi cobrado inteiro; neste, uma revenda já saiu.
    let passado = mes < atual;
    for (i, r) in revendas.iter_mut().enumerate() {
        if !(passado || (mes == atual && i % 5 == 3)) {
            continue;
        }
        r.linhas.retain(|l| l.situacao == Situacao::Cobra);
        for l in &mut r.linhas {
            l.clientes.retain(|c| c.fora.is_none());
            l.clientes.iter_mut().for_each(|c| c.id = None);
            l.calculo = None;
        }
        let status = if !passado { "pendente" } else { ["pago", "pendente", "pago", "cancelado", "pago"][i % 5] };
        r.cobranca = Some(Cobranca {
            id: 400 + i as Id,
            valor: r.total,
            status: status.into(),
            vencimento: r.vencimento,
            pago_em: (status == "pago").then(|| r.vencimento - Days::new(2)),
            criada_em: Some(if passado { r.vencimento - Days::new(6) } else { hoje }),
            boleto: r.por_cliente,
        });
        if !passado {
            r.hoje = Some(Hoje {
                total: r.total + 15_000,
                mudou: vec![Mudou { nome: r.linhas[0].nome.clone(), clientes: (14, 31), valor: (r.total, r.total + 15_000) }],
            });
        }
    }
    let volta = |n: u32| Mes::de(hoje - chrono::Months::new(n)).chave();
    Ciclo {
        marca: "demo".into(),
        competencia: mes.chave(),
        atual: atual.chave(),
        revendas,
        sem_clientes: vec!["Alfa Direto".into()],
        meses: vec![
            Cobrado { competencia: volta(0), valor: 24_900, cobrancas: 1 },
            Cobrado { competencia: volta(1), valor: 323_500, cobrancas: 4 },
            Cobrado { competencia: volta(2), valor: 311_900, cobrancas: 4 },
            Cobrado { competencia: volta(4), valor: 189_000, cobrancas: 2 },
        ],
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn a_demonstracao_mostra_todos_os_estados() {
        let hoje: NaiveDate = "2026-12-28".parse().unwrap();
        for pior in [false, true] {
            let c = ciclo(Mes::de(hoje), hoje, pior).revendas;
            let linhas = || c.iter().flat_map(|r| &r.linhas);
            assert!(linhas().any(|l| l.situacao == Situacao::SemPreco) && linhas().any(|l| l.situacao == Situacao::SemCliente));
            assert!(linhas().any(|l| l.valor_modulos > 0) && linhas().any(|l| l.clientes.iter().any(|c| c.fora.is_some())));
            assert!(c.iter().any(|r| r.hoje.is_some()) && c.iter().any(|r| r.cobranca.is_none()));
            // O total é sempre a soma das linhas.
            assert!(c.iter().all(|r| r.total == r.linhas.iter().map(|l| l.valor).sum::<i64>()));
        }
        assert!(ciclo(Mes::ler("2026-11").unwrap(), hoje, false).revendas.iter().all(|r| r.cobranca.is_some()));
    }
}
