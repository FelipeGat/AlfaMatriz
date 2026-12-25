//! Leads de mentira, para a demonstração. Nenhum nome, contato ou valor daqui existe.

use crate::dominio::{Id, Instante};
use crate::funil::*;

const HORA: i64 = 3600;
const DIA: i64 = 24 * HORA;

const EMPRESAS: [&str; 47] = [
    "Academia Passo Firme", "Condomínio Jardim das Acácias", "Clínica Boa Medida", "Mercearia do Porto", "Escola Caminho Aberto",
    "Studio Corpo em Dia", "Padaria Trigo Dourado", "Residencial Mirante da Serra", "Oficina Dois Irmãos", "Transportadora Rota Leste",
    "Colégio Semente Nova", "Box Maré Alta", "Construtora Pedra Lavrada", "Farmácia Vale Verde", "Associação de Moradores do Lago Azul",
    "Instituto Horizonte de Fisioterapia", "Panificadora Bom Dia", "Edifício Solar dos Ipês", "Centro de Treinamento Impulso", "Pousada Recanto do Rio",
    "Laboratório Precisa", "Supermercado Economia Certa", "Escritório Lemos e Prado", "Creche Pequenos Passos", "Condomínio Vila das Flores",
    "Metalúrgica Forja Sul", "Ótica Olhar Claro", "Arena Beira Mar", "Cooperativa Campo Fértil", "Restaurante Sabor da Terra",
    "Auto Escola Direção Segura", "Residencial Bosque Sereno", "Clínica Sorriso Pleno", "Academia Ponto de Equilíbrio", "Editora Folha Avulsa",
    "Curso Preparatório Meta", "Lavanderia Água Limpa", "Condomínio Torre do Sol", "Hotel Estação Central", "Papelaria Traço Fino",
    "Distribuidora Norte Forte", "Clube Recreativo Primavera", "Consultório Bem Estar", "Serralheria Aço Nobre", "Escola de Idiomas Ponte",
    "Agropecuária Boa Safra", "Estúdio de Dança Compasso",
];
const VOLUME: [(&str, usize); 7] =
    [("lead", 17), ("qualificacao", 5), ("proposta", 4), ("contrato", 2), ("implantacao", 12), (GANHO, 4), (PERDIDO, 3)];
const REVENDAS: [&str; 5] = ["Parceria Norte", "Conecta Sistemas", "Revenda Litoral", "Grupo Integra", "Soluções do Vale"];
const VENDEDORES: [&str; 3] = ["Rita Sampaio", "Otávio Brandt", "Lívia Queirós"];
const PASSOS: [&str; 6] = [
    "Ligar para confirmar a reunião de apresentação",
    "Enviar a proposta com o desconto combinado",
    "Aguardar o retorno do financeiro deles",
    "Mostrar o sistema para a equipe da recepção",
    "Receber a planilha de cadastros para importar",
    "Combinar a data do treinamento",
];
const OBSERVACOES: [&str; 5] = [
    "Usa planilha hoje e quer sair dela antes do fim do ano.",
    "Veio por indicação de um cliente antigo. Pediu para falar só na parte da tarde.",
    "Tem duas unidades. Quer começar pela menor e, dando certo, levar para a outra.",
    "Compara com outro fornecedor. O que pesa é o suporte por telefone.",
    "Precisa de nota fiscal separada por unidade.",
];
const CONVERSA: [&str; 5] = [
    "Liguei e falei com a gerente. Ela gostou da apresentação e vai levar para a diretoria.",
    "Mandei a proposta por e-mail. Pediu até sexta para responder.",
    "Remarcou a reunião para a semana que vem.",
    "Confirmou o número de usuários e pediu o valor do módulo financeiro à parte.",
    "Primeiro contato feito. Quer ver o sistema funcionando antes de falar de preço.",
];
const COMPRIDO: &str = "Associação Beneficente dos Proprietários e Moradores do Loteamento Residencial Parque das Palmeiras Imperiais do Sul";
const SEM_ESPACO: &str = "Contratodeimplantacaocommigracaodebasehistoricaetreinamentopresencialparatodasasunidadesdarede";

pub fn funil(agora: Instante, pior: bool) -> Funil {
    let revendas = REVENDAS.iter().enumerate().map(|(i, n)| Opcao { id: i as Id + 1, nome: (*n).into() }).collect();
    Funil::montar("demo".into(), leads(agora, pior), revendas)
}

fn leads(agora: Instante, pior: bool) -> Vec<Lead> {
    let mut leads = vec![];
    let vezes = if pior { 8 } else { 1 };
    for (estagio, quantos) in VOLUME {
        // No pior caso um estágio fica vazio, e os outros, lotados.
        let quantos = if pior && estagio == "contrato" { 0 } else { quantos * vezes };
        for _ in 0..quantos {
            let i = leads.len();
            let n = |k: usize| (i * 31 + k * 17 + i / 7) % 97;
            let dias = [1, 3, 9, 20, 46, 5, 12, 88, 2, 131][n(1) % 10] as i64;
            let saas = !n(2).is_multiple_of(4);
            let revenda = (!n(3).is_multiple_of(3)).then(|| n(3) % REVENDAS.len());
            let comentarios = if pior { 12 } else { [0, 0, 2, 1, 0, 3][n(4) % 6] };
            let grande = pior && i.is_multiple_of(5);
            leads.push(Lead {
                id: i as Id + 1,
                nome: if grande { COMPRIDO.into() } else { EMPRESAS[i % EMPRESAS.len()].into() },
                cpf_cnpj: n(5).is_multiple_of(4).then(|| "00.000.000/0001-00".into()),
                email: n(6).is_multiple_of(2).then(|| format!("contato{i}@exemplo.com.br")),
                telefone: n(6).is_multiple_of(3).then(|| "(00) 90000-0000".into()),
                revenda: revenda.map(|r| r as Id + 1),
                revenda_nome: revenda.map(|r| REVENDAS[r].into()),
                sistema: saas.then(|| n(7) as Id % 7 + 1),
                interesse: if saas { "saas" } else { INTERESSES[n(8) % 6].0 }.into(),
                origem: (!n(9).is_multiple_of(6)).then(|| ORIGENS[n(9) % 8].into()),
                estagio: estagio.into(),
                desde: agora - dias * DIA - n(1) as i64 * 60,
                valor: match n(10) % 9 {
                    0 => None,
                    1 => Some(6500),
                    _ if grande => Some(123_456_789_050),
                    k => Some(k as i64 * 14_900),
                },
                motivo_perda: (estagio == PERDIDO).then(|| MOTIVOS[n(11) % 6].0.into()),
                observacoes: (!n(12).is_multiple_of(3)).then(|| OBSERVACOES[n(12) % 5].into()),
                proximo_passo: if grande {
                    Some(SEM_ESPACO.into())
                } else {
                    (![GANHO, PERDIDO].contains(&estagio) && !n(13).is_multiple_of(3)).then(|| PASSOS[n(13) % 6].into())
                },
                vendedor: (!n(14).is_multiple_of(4)).then(|| VENDEDORES[n(14) % 3].into()),
                cliente: (estagio == GANHO).then_some(i as Id + 1),
                criado: agora - (dias + 4 + n(15) as i64) * DIA,
                comentarios,
                anexos: if pior { 9 } else { [0, 0, 0, 1, 2][n(16) % 5] },
                ultima_conversa: (comentarios > 0).then_some(agora - (dias * DIA) / 2 - HORA),
            });
        }
    }
    leads.sort_by_key(|l| std::cmp::Reverse(l.criado));
    leads
}

pub fn historia(id: Id, agora: Instante, pior: bool) -> Historia {
    let Some(l) = leads(agora, pior).into_iter().find(|l| l.id == id) else { return Historia::default() };
    let ultima = l.ultima_conversa.unwrap_or(agora);
    let nomes = ["Proposta comercial assinada.pdf", "print da conversa.png", "Cadastros para importar.xlsx"];
    Historia {
        comentarios: (0..l.comentarios)
            .map(|k| Comentario {
                id: k as Id + 1,
                autor: (k != 3).then(|| VENDEDORES[k as usize % 3].into()),
                texto: if pior && k == 1 { SEM_ESPACO.into() } else { CONVERSA[(id as usize + k as usize) % 5].into() },
                em: ultima - k * 2 * DIA,
            })
            .collect(),
        anexos: (0..l.anexos)
            .map(|k| Anexo {
                id: k as Id + 1,
                nome: if pior && k == 0 { format!("{SEM_ESPACO}.pdf") } else { nomes[k as usize % 3].into() },
                imagem: false,
                tamanho: 48_000 * (k + 1),
                autor: Some(VENDEDORES[k as usize % 3].into()),
                em: ultima - k * DIA,
            })
            .collect(),
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn todo_lead_cabe_num_estagio_que_existe() {
        for pior in [false, true] {
            let f = funil(2_000_000_000, pior);
            assert!(f.leads.iter().all(|l| f.estagios.iter().any(|e| e.chave == l.estagio)));
            assert!(f.leads.iter().all(|l| (l.estagio == PERDIDO) == l.motivo_perda.is_some()));
            let l = f.leads.iter().find(|l| l.comentarios > 0 && l.anexos > 0).unwrap();
            let h = historia(l.id, 2_000_000_000, pior);
            assert_eq!((h.comentarios.len() as i64, h.anexos.len() as i64), (l.comentarios, l.anexos));
        }
    }
}
