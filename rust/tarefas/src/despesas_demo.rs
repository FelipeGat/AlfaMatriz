//! Despesas de mentira, para a demonstração. Nenhum fornecedor, conta ou valor daqui existe.

use chrono::{Days, Months, NaiveDate, NaiveDateTime};

use crate::banco::instante;
use crate::despesas::*;
use crate::dominio::Id;
use crate::faturamento::Mes;
use crate::historia::{Evento, Mudou};
use crate::receitas::{Anexo, Conta, Nome, Periodo};

const COMPRIDO: &str = "Companhia Metropolitana de Fornecimento de Energia Elétrica e Iluminação Pública dos Municípios do Vale do Sul";
const FORNECEDORES: [&str; 7] =
    ["Nuvem Clara Hospedagem", "Fibra Rápida", "Imobiliária Pátio Central", "Contábil Ponto Certo", "Papelaria Bom Traço", "Energia do Vale", "Oficina do Notebook"];
/// (nome, grupo)
const CATEGORIAS: [(&str, &str); 7] = [
    ("Hospedagem", "Tecnologia › Infraestrutura"),
    ("Assinaturas", "Tecnologia › Programas"),
    ("Internet", "Escritório › Contas do mês"),
    ("Aluguel e condomínio", "Escritório › Imóvel"),
    ("Contabilidade", "Administrativo › Serviços"),
    ("Impostos", "Administrativo › Impostos"),
    ("Equipamentos", "Escritório › Compras"),
];

struct Fixa {
    descricao: &'static str,
    valor: i64,
    dia: u32,
    fornecedor: Option<usize>,
    categoria: usize,
    /// Meses até acabar.
    acaba: Option<u32>,
    ativa: bool,
    forma: &'static str,
}
const FIXAS: [Fixa; 9] = [
    Fixa { descricao: "Servidores de produção", valor: 48_990, dia: 5, fornecedor: Some(0), categoria: 0, acaba: None, ativa: true, forma: "PIX" },
    Fixa { descricao: "Aluguel da sala", valor: 185_000, dia: 10, fornecedor: Some(2), categoria: 3, acaba: Some(14), ativa: true, forma: "boleto" },
    Fixa { descricao: "Internet do escritório", valor: 12_990, dia: 15, fornecedor: Some(1), categoria: 2, acaba: None, ativa: true, forma: "boleto" },
    Fixa { descricao: "Honorários da contabilidade", valor: 65_000, dia: 20, fornecedor: Some(3), categoria: 4, acaba: None, ativa: true, forma: "PIX" },
    Fixa { descricao: "Simples Nacional", valor: 21_475, dia: 20, fornecedor: None, categoria: 5, acaba: None, ativa: true, forma: "boleto" },
    Fixa { descricao: "Notebook, em 10 vezes", valor: 47_580, dia: 22, fornecedor: Some(6), categoria: 6, acaba: Some(2), ativa: true, forma: "cartão" },
    Fixa { descricao: "Energia elétrica", valor: 23_860, dia: 31, fornecedor: Some(5), categoria: 2, acaba: None, ativa: true, forma: "boleto" },
    Fixa { descricao: "Programa de desenho", valor: 22_400, dia: 8, fornecedor: None, categoria: 1, acaba: None, ativa: false, forma: "cartão" },
    Fixa { descricao: "Estacionamento", valor: 18_000, dia: 3, fornecedor: Some(2), categoria: 3, acaba: Some(0), ativa: true, forma: "PIX" },
];

/// (descrição, valor, dias até vencer, dias desde que foi paga, fornecedor, categoria, cancelada)
type Avulsa = (&'static str, i64, i64, Option<u64>, Option<usize>, usize, bool);
const AVULSAS: [Avulsa; 6] = [
    ("Conserto do ar-condicionado", 38_000, -19, None, None, 3, false),
    ("Papel e tinta da impressora", 21_350, 0, None, Some(4), 6, false),
    ("Certificado digital da empresa", 19_900, 2, None, Some(3), 4, false),
    ("Cadeiras para a sala de reunião", 124_000, -6, Some(6), Some(4), 6, false),
    ("Curso de atendimento", 45_000, -11, None, None, 1, true),
    ("Almoço com clientes", 18_740, -2, Some(1), None, 4, false),
];

fn dias(hoje: NaiveDate, n: i64) -> NaiveDate {
    if n < 0 { hoje - Days::new(n.unsigned_abs()) } else { hoje + Days::new(n.unsigned_abs()) }
}
fn fornecedor(i: usize, comprido: bool) -> Nome {
    Nome { id: i as Id + 1, nome: if comprido { COMPRIDO } else { FORNECEDORES[i] }.into() }
}

fn fixas(hoje: NaiveDate, pior: bool) -> Vec<Recorrente> {
    let mes = Mes::de(hoje);
    (0..if pior { 5 } else { 1 })
        .flat_map(|v| FIXAS.iter().enumerate().map(move |(i, f)| (v, i, f)))
        .map(|(v, i, f)| {
            let comprido = pior && (i + v) % 3 == 0;
            Recorrente {
                id: (v * 20 + i) as Id + 1,
                descricao: if comprido { format!("{} {COMPRIDO}", f.descricao) } else { f.descricao.into() },
                valor: f.valor * if comprido { 100_000 } else { 1 },
                dia: f.dia,
                inicio: mes.comeco() - Months::new(8),
                fim: f.acaba.map(|n| if n == 0 { mes.comeco() - Days::new(1) } else { Mes::de(mes.comeco() + Months::new(n)).fim() }),
                forma: Some(f.forma.into()),
                ativa: f.ativa,
                conta: (i != 5).then_some(1),
                fornecedor: f.fornecedor.map(|x| fornecedor(x, comprido)),
                categoria: Some(f.categoria as Id + 1),
                centro: Some(1),
                deste_mes: None,
            }
        })
        .collect()
}

/// As recorrentes dos dois últimos meses e deste, e as avulsas. A energia deste mês ainda não chegou.
fn todas(hoje: NaiveDate, pior: bool) -> Vec<Despesa> {
    let mut saida = vec![];
    for (i, x) in fixas(hoje, pior).iter().enumerate() {
        for atras in 0..3u32 {
            let mes = Mes::de(Mes::de(hoje).comeco() - Months::new(atras));
            if !x.vale_em(mes) || (atras == 0 && i % 9 == 6) {
                continue;
            }
            let vencimento = x.vence_em(mes);
            // Uma ficou para trás no mês passado; as deste mês, só as que já venceram há mais de dois dias.
            let paga = vencimento < hoje - Days::new(2) && !(atras == 1 && i % 9 == 4);
            let cobrado = if i % 9 == 2 { x.valor + 350 } else { x.valor };
            saida.push(Despesa {
                id: 500 + x.id * 10 + Id::from(atras),
                descricao: x.descricao.clone(),
                status: if paga { "pago" } else { "em_aberto" }.into(),
                valor: x.valor,
                vencimento,
                pago_em: paga.then_some(vencimento),
                valor_pago: paga.then_some(cobrado),
                competencia: Some(mes.chave()),
                forma: x.forma.clone(),
                conta: x.conta,
                documento: x.fornecedor.as_ref().map(|_| "11222333000181".into()),
                fornecedor: x.fornecedor.clone(),
                categoria: x.categoria,
                centro: x.centro,
                recorrente: Some(x.id),
                repete: true,
                anexos: i64::from(i % 9 == 1),
            });
        }
    }
    for (i, a) in AVULSAS.iter().enumerate() {
        let comprido = pior && i % 2 == 0;
        saida.push(Despesa {
            id: 401 + i as Id,
            descricao: if comprido { format!("{} {COMPRIDO}", a.0) } else { a.0.into() },
            status: if a.6 { "cancelado" } else if a.3.is_some() { "pago" } else { "em_aberto" }.into(),
            valor: a.1,
            vencimento: dias(hoje, a.2),
            pago_em: a.3.map(|n| hoje - Days::new(n)),
            valor_pago: a.3.map(|_| a.1),
            forma: (i % 2 == 0).then(|| "PIX".into()),
            // Paga por fora: não passou pelo Caixa.
            conta: (i != 0 && i != 5).then_some(1),
            fornecedor: a.4.map(|x| fornecedor(x, comprido)),
            categoria: (i != 5).then_some(a.5 as Id + 1),
            centro: Some(if i == 3 { 2 } else { 1 }),
            anexos: i64::from(i == 1),
            ..Despesa::default()
        });
    }
    saida
}

fn com_o_mes(mut x: Recorrente, tudo: &[Despesa], hoje: NaiveDate) -> Recorrente {
    let chave = Mes::de(hoje).chave();
    x.deste_mes = tudo.iter().find(|d| d.recorrente == Some(x.id) && d.competencia.as_ref() == Some(&chave)).map(|d| DoMes {
        id: d.id,
        status: d.status.clone(),
        vencimento: d.vencimento,
        valor: d.valor_pago.unwrap_or(d.valor),
    });
    x
}

pub fn despesas(periodo: Periodo, hoje: NaiveDate, pior: bool) -> Despesas {
    let dentro = |d: NaiveDate| periodo.de.is_none_or(|de| d >= de) && periodo.ate.is_none_or(|ate| d <= ate);
    let tudo = todas(hoje, pior);
    let recorrentes: Vec<Recorrente> = fixas(hoje, pior).into_iter().map(|x| com_o_mes(x, &tudo, hoje)).collect();
    let lancadas: Vec<(Id, String)> = tudo.iter().filter_map(|d| Some((d.recorrente?, d.competencia.clone()?))).collect();
    let previstas = prever(&recorrentes, &lancadas, periodo, hoje);
    let mut itens = tudo;
    itens.retain(|r| r.status == "em_aberto" || dentro(r.vencimento) || r.pago_em.is_some_and(dentro));
    itens.sort_by_key(|r| std::cmp::Reverse((r.vencimento, r.id)));
    let conta = |id, nome: &str, ativa| Conta { id, nome: nome.into(), ativa };
    Despesas {
        marca: "demo".into(),
        hoje,
        periodo,
        itens,
        cortada: pior,
        previstas,
        recorrentes,
        contas: vec![conta(1, "Banco da Alfa", true), conta(2, if pior { COMPRIDO } else { "Caixa do escritório" }, true), conta(3, "Conta antiga", false)],
        categorias: CATEGORIAS
            .iter()
            .enumerate()
            .map(|(i, (nome, grupo))| Categoria { id: i as Id + 1, nome: (*nome).into(), grupo: (*grupo).into(), ativa: true })
            .collect(),
        centros: vec![conta(1, "Alfa", true), conta(2, "Suporte", true)],
    }
}

fn passado(agora: NaiveDateTime) -> impl Fn(&str, i64, Vec<Mudou>) -> Evento {
    move |acao, h, mudou| Evento { acao: acao.into(), por: "Marina Prado".into(), em: agora - chrono::Duration::hours(h), arquivo: None, mudou }
}
fn mudou(campo: &str, de: Option<&str>, para: &str) -> Mudou {
    Mudou { campo: campo.into(), de: de.map(Into::into), para: Some(para.into()) }
}

pub fn ficha(id: Id, agora: NaiveDateTime, pior: bool) -> Option<Ficha> {
    let despesa = todas(agora.date(), pior).into_iter().find(|r| r.id == id)?;
    let evento = passado(agora);
    let mut historico = vec![];
    if despesa.status == "pago" {
        historico.push(evento("alterou", 30, vec![mudou("Situação", Some("Em aberto"), "Paga"), mudou("Conta", None, "Banco da Alfa")]));
    }
    if !despesa.repete {
        historico.push(evento("alterou", 200, vec![mudou("Vencimento", Some("01/12/2026"), "05/12/2026")]));
    }
    historico.push(Evento { por: if despesa.repete { "Sistema" } else { "Marina Prado" }.into(), ..evento("criou", 520, vec![]) });
    Some(Ficha {
        criada_em: Some(instante(agora - chrono::Duration::hours(520))),
        anexos: (0..despesa.anexos)
            .map(|i| Anexo {
                id: i as Id + 1,
                tipo: "boleto".into(),
                nome: if pior { format!("{COMPRIDO}.pdf") } else { "boleto.pdf".into() },
                tamanho: 184_320,
                em: Some(instante(agora - chrono::Duration::hours(60))),
            })
            .collect(),
        historico: Some(historico),
        mais_historico: false,
        despesa,
    })
}

pub fn ficha_da_recorrente(id: Id, agora: NaiveDateTime, pior: bool) -> Option<FichaDaRecorrente> {
    let hoje = agora.date();
    let tudo = todas(hoje, pior);
    let recorrente = com_o_mes(fixas(hoje, pior).into_iter().find(|x| x.id == id)?, &tudo, hoje);
    let mut lancadas: Vec<Despesa> = tudo.into_iter().filter(|d| d.recorrente == Some(id)).collect();
    lancadas.sort_by_key(|d| std::cmp::Reverse(d.vencimento));
    let evento = passado(agora);
    Some(FichaDaRecorrente {
        recorrente,
        criada_em: Some(instante(agora - chrono::Duration::days(240))),
        lancadas,
        historico: Some(vec![evento("alterou", 900, vec![mudou("Valor", Some("R$ 119,90"), "R$ 129,90")]), evento("criou", 5760, vec![])]),
        mais_historico: false,
    })
}

pub fn fornecedores(pior: bool) -> Vec<Nome> {
    (0..FORNECEDORES.len()).map(|i| fornecedor(i, pior && i == 0)).collect()
}

#[cfg(test)]
mod testes {
    use super::*;
    use crate::receitas::Quando;

    #[test]
    fn a_demonstracao_mostra_todos_os_estados() {
        // Também no dia 1º e no fim do mês, quando quase tudo cai fora do mês de hoje.
        for hoje in ["2026-12-29", "2027-01-01", "2027-02-28"].map(|d| d.parse::<NaiveDate>().unwrap()) {
            let d = despesas(Quando::default().periodo(hoje), hoje, false);
            assert!(d.itens.iter().any(|x| x.status == "em_aberto" && x.vencimento < hoje));
            assert!(d.previstas.iter().any(|p| p.descricao == "Energia elétrica"));
            assert!(d.recorrentes.iter().any(|x| !x.ativa) && d.recorrentes.iter().any(|x| x.fim.is_some_and(|f| f < hoje)));
            let agora = hoje.and_hms_opt(10, 0, 0).unwrap();
            assert!(d.itens.iter().all(|x| ficha(x.id, agora, false).is_some()));
            assert!(d.recorrentes.iter().all(|x| ficha_da_recorrente(x.id, agora, false).is_some()));
            let mut ids: Vec<Id> = todas(hoje, true).iter().map(|x| x.id).collect();
            ids.sort_unstable();
            ids.dedup();
            assert_eq!(ids.len(), todas(hoje, true).len(), "número repetido");
        }
    }
}
