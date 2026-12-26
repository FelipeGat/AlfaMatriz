//! Revendas e clientes de mentira, para a demonstração. Nenhum nome, documento ou valor daqui existe.

use chrono::{Days, NaiveDate};

use crate::clientes::*;
use crate::dominio::Id;
use crate::funil::Opcao;

const REVENDAS: [&str; 6] =
    ["Parceria Norte", "Conecta Sistemas", "Revenda Litoral", "Grupo Integra", "Soluções do Vale", "Alfa Direto"];
const CONTATOS: [&str; 6] = ["Rita Sampaio", "Otávio Brandt", "Lívia Queirós", "Caio Menezes", "Teresa Falcão", "Davi Albuquerque"];
const CLIENTES: [&str; 34] = [
    "Academia Passo Firme", "Condomínio Jardim das Acácias", "Clínica Boa Medida", "Mercearia do Porto", "Escola Caminho Aberto",
    "Studio Corpo em Dia", "Padaria Trigo Dourado", "Residencial Mirante da Serra", "Oficina Dois Irmãos", "Transportadora Rota Leste",
    "Colégio Semente Nova", "Box Maré Alta", "Construtora Pedra Lavrada", "Farmácia Vale Verde", "Instituto Horizonte de Fisioterapia",
    "Panificadora Bom Dia", "Edifício Solar dos Ipês", "Centro de Treinamento Impulso", "Pousada Recanto do Rio", "Laboratório Precisa",
    "Supermercado Economia Certa", "Escritório Lemos e Prado", "Creche Pequenos Passos", "Condomínio Vila das Flores", "Metalúrgica Forja Sul",
    "Ótica Olhar Claro", "Arena Beira Mar", "Cooperativa Campo Fértil", "Auto Escola Direção Segura", "Residencial Bosque Sereno",
    "Academia Ponto de Equilíbrio", "Hotel Estação Central", "Distribuidora Norte Forte", "Clube Recreativo Primavera",
];
const CIDADES: [(&str, &str); 6] =
    [("Serra", "ES"), ("Vitória", "ES"), ("Campinas", "SP"), ("Niterói", "RJ"), ("Contagem", "MG"), ("Feira de Santana", "BA")];
/// Os produtos da demonstração, e o que cada um conta.
const PRODUTOS: [(Id, Option<&str>); 5] =
    [(1, Some("unidade")), (2, Some("academia")), (3, None), (4, None), (5, Some("funcionário"))];
const COMPRIDO: &str = "Associação Beneficente dos Proprietários e Moradores do Loteamento Residencial Parque das Palmeiras Imperiais do Sul";
const SEM_ESPACO: &str = "financeirocontasapagarerecebermatrizefiliais@associacaodosproprietariosemoradoresdoparque.exemplo.com.br";

pub fn carteira(hoje: NaiveDate, pior: bool) -> Carteira {
    let clientes = clientes(hoje, pior);
    let mut revendas: Vec<Revenda> = (0..if pior { 48 } else { REVENDAS.len() })
        .map(|i| {
            let grande = pior && i % 5 == 0;
            Revenda {
                id: i as Id + 1,
                nome: if grande { COMPRIDO.into() } else { REVENDAS[i % 6].into() },
                cnpj: (i % 4 != 3).then(|| format!("00.000.000/{:04}-00", i + 1)),
                contato: (i % 5 != 4).then(|| CONTATOS[i % 6].into()),
                email: if grande { Some(SEM_ESPACO.into()) } else { (i % 5 != 4).then(|| format!("contato{}@exemplo.com.br", i + 1)) },
                telefone: (i % 3 != 2).then(|| "(00) 90000-0000".into()),
                ativo: i % 6 != 4,
                desde: Some(hoje - Days::new(200 + i as u64 * 97)),
                mensal: if grande { 123_456_789_050 } else { [189_000, 124_500, 0, 76_000, 0, 41_900][i % 6] },
                mensal_antes: if grande { 100 } else { [174_000, 131_000, 0, 76_000, 22_000, 0][i % 6] },
                em_atraso: if grande { 128 } else { i64::from(i % 6 == 1) * 2 },
                provisionada: i % 3 != 2,
                ..Revenda::default()
            }
        })
        .collect();
    contar_clientes(&mut revendas, &clientes);
    Carteira {
        marca: "demo".into(),
        escolhiveis: revendas.iter().filter(|r| r.ativo).map(|r| Opcao { id: r.id, nome: r.nome.clone() }).collect(),
        base: clientes.iter().filter(|c| c.ativo).count() as i64,
        mensal: revendas.iter().map(|r| r.mensal).sum::<i64>() + 158_000,
        provisionador: Some(Opcao { id: 2, nome: "AlfaGym".into() }),
        produtos: PRODUTOS
            .iter()
            .map(|(id, unidade)| Produto {
                id: *id,
                unidade: unidade.map(Into::into),
                licencas: *id != 4,
                cria_cliente: *id == 2,
                pede_admin: *id == 2,
            })
            .collect(),
        revendas,
        clientes,
    }
}

fn uso(sistema: Id, licenca: Licenca, n: usize, hoje: NaiveDate) -> Uso {
    let tem = !matches!(licenca, Licenca::SemLicenca | Licenca::Pendente);
    let fim = match licenca {
        Licenca::Vencida => Some(hoje - Days::new(3 + n as u64 % 40)),
        Licenca::Vencendo => Some(hoje + Days::new(n as u64 % 15)),
        Licenca::Ativa if n.is_multiple_of(5) => None,
        Licenca::Ativa | Licenca::Suspensa => Some(hoje + Days::new(40 + n as u64)),
        _ => None,
    };
    let anual = n.is_multiple_of(4);
    Uso {
        sistema,
        ativo: licenca != Licenca::Pendente,
        licenca,
        plano: tem.then(|| if anual { "anual" } else { "mensal" }.into()),
        inicio: tem.then(|| hoje - Days::new(if anual { 300 } else { 20 })),
        fim,
        valor: (licenca != Licenca::Suspensa && tem && !n.is_multiple_of(3)).then(|| (n as i64 % 9 + 2) * 14_900),
        tem_licenca: tem,
        desde: Some(hoje - Days::new(90 + n as u64 * 3)),
        saiu: None,
        modulos: if tem { n as i64 % 4 } else { 0 },
        medido: (PRODUTOS[sistema as usize - 1].1.is_some() && tem).then_some(n as i64 % 7 * 6 + 1),
    }
}

fn clientes(hoje: NaiveDate, pior: bool) -> Vec<Cliente> {
    use Licenca::*;
    const ESTADOS: [Licenca; 12] =
        [Ativa, Ativa, Vencendo, Ativa, SemLicenca, Ativa, Pendente, Ativa, Vencida, Ativa, Ativa, Suspensa];
    let mut lista: Vec<Cliente> = (0..CLIENTES.len() * if pior { 12 } else { 1 })
        .map(|i| {
            let n = |k: usize| (i * 31 + k * 17 + i / 7) % 97;
            let grande = pior && i % 5 == 0;
            let nome: &str = if grande { COMPRIDO } else { CLIENTES[i % CLIENTES.len()] };
            let quantos = if grande { 5 } else { [1, 1, 2, 1, 0, 1, 3][n(1) % 7] };
            let primeiro = n(2) % PRODUTOS.len();
            let mut sistemas: Vec<Uso> = (0..quantos)
                .map(|k| uso(PRODUTOS[(primeiro + k) % PRODUTOS.len()].0, ESTADOS[n(3 + k) % ESTADOS.len()], n(7 + k), hoje))
                .collect();
            sistemas.sort_by_key(|u| u.licenca);
            let fisica = i % 11 == 7;
            let contrato = n(4) % 3 != 0;
            let (cidade, uf) = CIDADES[n(5) % 6];
            let pagamento = [Pagamento::EmDia, Pagamento::EmDia, Pagamento::SemCobranca, Pagamento::Atrasado, Pagamento::EmDia][n(6) % 5];
            let sem_revenda = i % 17 == 16;
            Cliente {
                id: i as Id + 1,
                nome: nome.into(),
                razao_social: Some(if fisica || grande { nome.into() } else { format!("{nome} Ltda") }),
                fantasia: (!fisica).then(|| nome.into()),
                documento: (n(8) % 5 != 0).then(|| if fisica { "00000000000".into() } else { format!("0000000000{:04}", i % 9999) }),
                pessoa_fisica: fisica,
                ativo: i % 13 != 12,
                revenda: Some(n(9) as Id % REVENDAS.len() as Id + 1),
                revenda_nome: (!sem_revenda).then(|| if pior && n(9).is_multiple_of(6) { COMPRIDO.into() } else { REVENDAS[n(9) % 6].into() }),
                cidade: (n(10) % 6 != 0).then(|| cidade.into()),
                uf: (n(10) % 6 != 0).then(|| uf.into()),
                contrato,
                valor: contrato.then_some(if grande { 9_999_999_999 } else { (n(11) as i64 % 12 + 1) * 9_900 }),
                vence_dia: contrato.then_some(n(12) as i64 % 28 + 1),
                email: if grande { Some(SEM_ESPACO.into()) } else { (n(13) % 4 != 0).then(|| format!("cliente{}@exemplo.com.br", i + 1)) },
                telefone: (n(14) % 3 != 0).then(|| "(00) 90000-0000".into()),
                sistemas,
                pagamento,
                dias_de_atraso: if pagamento == Pagamento::Atrasado { n(15) as i64 + 1 } else { 0 },
            }
        })
        .collect();
    lista.sort_by(|a, b| a.nome.cmp(&b.nome).then(a.id.cmp(&b.id)));
    lista
}

pub fn ficha(id: Id, hoje: NaiveDate, pior: bool) -> Option<Ficha> {
    let c = clientes(hoje, pior).into_iter().find(|c| c.id == id)?;
    let grande = c.nome == COMPRIDO;
    let n = id as usize;
    Some(Ficha {
        desde: Some(hoje - Days::new(120 + n as u64 * 9)),
        cep: c.cidade.as_ref().map(|_| "00000-000".into()),
        logradouro: c.cidade.as_ref().map(|_| if grande { COMPRIDO.into() } else { "Rua das Palmeiras".into() }),
        numero: c.cidade.as_ref().map(|_| (n * 7).to_string()),
        complemento: n.is_multiple_of(3).then(|| "Sala 2".into()),
        bairro: c.cidade.as_ref().map(|_| "Centro".into()),
        inscricao_estadual: n.is_multiple_of(4).then(|| "000.000.000".into()),
        inscricao_municipal: None,
        nota_fiscal: n.is_multiple_of(2),
        boleto: !n.is_multiple_of(3),
        observacoes: n.is_multiple_of(2).then(|| {
            if grande { SEM_ESPACO.repeat(3) } else { "Prefere falar na parte da tarde.\nPediu a nota separada por unidade.".into() }
        }),
        emails: c
            .email
            .iter()
            .map(|e| Email { email: e.clone(), principal: true, financeiro: false })
            .chain((0..if grande { 8 } else { n % 2 }).map(|k| Email {
                email: format!("financeiro{k}@exemplo.com.br"),
                principal: false,
                financeiro: true,
            }))
            .collect(),
        telefones: c.telefone.iter().map(|t| Telefone { telefone: t.clone(), principal: true }).collect(),
        modulos: c
            .sistemas
            .iter()
            .flat_map(|u| {
                (0..u.modulos).map(|k| Modulo {
                    nome: ["Financeiro", "Portaria", "Avaliação física"][k as usize % 3].into(),
                    sistema: u.sistema,
                    estado: if k == 2 { "cancelado" } else { "ativo" }.into(),
                    valor: Some(4_900 * (k + 1)),
                    fim: (k == 2).then(|| hoje + Days::new(12)),
                })
            })
            .collect(),
        cobrancas: if c.pagamento == Pagamento::SemCobranca { 0 } else { 6 },
        em_aberto: match c.pagamento {
            Pagamento::SemCobranca => 0,
            Pagamento::EmDia => 1,
            Pagamento::Atrasado => 2,
        },
        valor_em_aberto: match c.pagamento {
            Pagamento::SemCobranca => 0,
            Pagamento::EmDia => 19_900,
            Pagamento::Atrasado => 39_800,
        },
    })
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn a_demonstracao_mostra_todos_os_estados() {
        let hoje = "2026-12-25".parse().unwrap();
        for pior in [false, true] {
            let c = carteira(hoje, pior);
            for l in [
                Licenca::Suspensa, Licenca::Vencida, Licenca::Vencendo, Licenca::Pendente, Licenca::Ativa, Licenca::SemLicenca,
            ] {
                assert!(c.clientes.iter().any(|x| x.sistemas.iter().any(|u| u.licenca == l)), "{l:?} {pior}");
            }
            assert!(c.clientes.iter().any(|x| x.sistemas.is_empty()));
            assert!(c.clientes.iter().any(|x| x.revenda_nome.is_none()));
            assert!(c.clientes.iter().all(|x| ficha(x.id, hoje, pior).is_some()));
        }
    }
}
