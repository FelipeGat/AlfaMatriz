//! As regras do quadro.
//!
//! Espelham `app/Models/Tarefa.php` e `TarefaController::ordenarColuna`. Etapa, tipo e
//! prioridade são tipos fechados de propósito: uma etapa nova que alguém esqueça de tratar
//! não compila, em vez de aparecer sem nome na tela.

use std::cmp::Reverse;
use std::collections::BTreeMap;

use chrono::NaiveDate;
use serde::Serialize;

pub type Id = u64;
/// Instante em segundos desde 1970. A tela faz a conta do "há 3h" com ele.
pub type Instante = i64;

macro_rules! chaves {
    ($nome:ident { $($variante:ident => $chave:literal, $rotulo:literal;)+ }) => {
        #[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, PartialOrd, Ord, Serialize)]
        pub enum $nome { $(#[serde(rename = $chave)] $variante,)+ }

        impl $nome {
            pub const TODAS: &'static [$nome] = &[$($nome::$variante,)+];

            /// A chave como está gravada no banco.
            pub fn chave(self) -> &'static str {
                match self { $($nome::$variante => $chave,)+ }
            }

            pub fn rotulo(self) -> &'static str {
                match self { $($nome::$variante => $rotulo,)+ }
            }

            pub fn da_chave(chave: &str) -> Option<Self> {
                match chave { $($chave => Some($nome::$variante),)+ _ => None }
            }
        }
    };
}

chaves!(Etapa {
    Aberta => "aberta", "Aberta";
    Backlog => "backlog", "Backlog";
    EmAndamento => "em_desenvolvimento", "Em andamento";
    EmRevisao => "em_revisao", "Em revisão";
    EmStaging => "em_staging", "Em staging";
    EmProducao => "em_producao", "Em produção";
    Concluida => "concluida", "Concluída";
    Cancelada => "cancelada", "Cancelada";
});

chaves!(Prioridade {
    Critica => "critica", "Crítica";
    Alta => "alta", "Alta";
    Media => "media", "Média";
    Baixa => "baixa", "Baixa";
    NaoDefinida => "nao_definida", "A definir";
});

chaves!(Tipo {
    Desenvolvimento => "desenvolvimento", "Desenvolvimento";
    Bug => "bug", "Bug";
    Operacional => "operacional", "Operacional";
});

impl Etapa {
    /// As colunas do quadro, na ordem da esteira.
    pub const EM_CURSO: &'static [Etapa] = &[
        Etapa::Aberta,
        Etapa::Backlog,
        Etapa::EmAndamento,
        Etapa::EmRevisao,
        Etapa::EmStaging,
        Etapa::EmProducao,
    ];

    pub fn encerrada(self) -> bool {
        matches!(self, Etapa::Concluida | Etapa::Cancelada)
    }

    pub fn cor(self) -> &'static str {
        match self {
            Etapa::Aberta | Etapa::Backlog => "accent",
            Etapa::EmAndamento | Etapa::EmRevisao | Etapa::EmStaging | Etapa::EmProducao => "brand",
            Etapa::Concluida => "good",
            Etapa::Cancelada => "line",
        }
    }

    /// Quantas tarefas ANDANDO cabem. Fila não tem limite.
    pub fn limite(self) -> Option<u32> {
        match self {
            Etapa::EmAndamento | Etapa::EmRevisao | Etapa::EmStaging => Some(3),
            Etapa::Aberta | Etapa::Backlog | Etapa::EmProducao | Etapa::Concluida | Etapa::Cancelada => None,
        }
    }

    /// A partir de quantas horas parada a tarefa vira aviso. No Backlog, esperar é o normal.
    pub fn horas_ate_envelhecer(self) -> Option<u32> {
        match self {
            Etapa::Backlog | Etapa::Concluida | Etapa::Cancelada => None,
            Etapa::EmAndamento => Some(72),
            Etapa::Aberta | Etapa::EmRevisao | Etapa::EmStaging | Etapa::EmProducao => Some(24),
        }
    }

    pub fn portao(self) -> Option<&'static str> {
        match self {
            Etapa::EmRevisao => Some("PR · admin analisa"),
            Etapa::EmStaging => Some("na main · dev valida, e espera a tag"),
            Etapa::EmProducao => Some("no ar · aguardando validação"),
            Etapa::Aberta | Etapa::Backlog | Etapa::EmAndamento | Etapa::Concluida | Etapa::Cancelada => None,
        }
    }

    pub fn vazio(self) -> &'static str {
        match self {
            Etapa::Aberta => "Fila de triagem vazia",
            Etapa::Backlog => "Nada priorizado",
            Etapa::EmAndamento => "Ninguém tocando nada",
            Etapa::EmRevisao => "Nenhum PR aberto",
            Etapa::EmStaging => "Nada em staging",
            Etapa::EmProducao => "Nada no ar esperando conferência",
            Etapa::Concluida | Etapa::Cancelada => "",
        }
    }

    /// Etapas em que alguém registra aprovado ou reprovado.
    pub fn tem_veredito(self) -> bool {
        matches!(self, Etapa::EmStaging | Etapa::EmProducao)
    }

    pub fn e_portao(self) -> bool {
        matches!(self, Etapa::EmRevisao | Etapa::EmStaging | Etapa::EmProducao)
    }
}

impl Tipo {
    pub fn passa_pelos_portoes(self) -> bool {
        match self {
            Tipo::Desenvolvimento | Tipo::Bug => true,
            Tipo::Operacional => false,
        }
    }
}

/// De onde a tarefa voltou. Texto, e não `Etapa`: o histórico guarda etapas aposentadas.
pub fn rotulo_do_retorno(origem: &str, tipo: Tipo) -> String {
    match origem {
        "em_revisao" => "Voltou da revisão".into(),
        "em_staging" => "Voltou do staging".into(),
        "pronta_producao" => "Voltou da porta da produção".into(),
        "em_producao" => "Reprovou em produção".into(),
        "concluida" if tipo.passa_pelos_portoes() => "Voltou da produção".into(),
        "concluida" => "Reaberta".into(),
        outra => format!("Voltou de {}", rotulo_da_etapa(outra)),
    }
}

/// O nome de uma etapa, inclusive das encerradas e das que já saíram do fluxo.
pub fn rotulo_da_etapa(chave: &str) -> &str {
    match chave {
        "bloqueada" => "Bloqueada",
        "em_testes" => "Em testes",
        "ajustes_necessarios" => "Ajustes necessários",
        "pronta_producao" => "Pronta p/ produção",
        outra => match Etapa::da_chave(outra) {
            Some(etapa) => etapa.rotulo(),
            None => chave,
        },
    }
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Pessoa {
    pub id: Id,
    pub nome: String,
    /// Conta que ainda entra no sistema.
    pub ativa: bool,
    /// Aparece nas listas de escolha; as outras só dão nome ao que já fizeram.
    pub escolhivel: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Sistema {
    pub id: Id,
    pub nome: String,
    pub slug: String,
    pub ativo: bool,
    pub natureza: String,
    /// Há um ícone enviado pela tela de Sistemas; vale mais que o que vem no programa. É quando ele mudou.
    pub marca: Option<i64>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Arquivo {
    pub em: Instante,
    pub por: Option<Id>,
    pub motivo: Option<String>,
    pub rotulo: String,
    pub nota: Option<String>,
}

/// Por que uma tarefa sai do quadro sem ser encerrada.
pub const MOTIVOS_DO_ARQUIVO: [(&str, &str); 3] =
    [("depois", "Fica para depois"), ("sem_retorno", "Sem retorno"), ("nao_confirmado", "Não confirmado")];

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Bloqueio {
    pub em: Instante,
    pub motivo: String,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Retorno {
    pub rotulo: String,
    pub motivo: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Pergunta {
    pub em: Instante,
    pub para: Option<Id>,
    pub rodada: u32,
    pub texto: Option<String>,
    pub de: Option<Id>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Veredito {
    pub aprovado: bool,
    pub por: Option<Id>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Mae {
    pub id: Id,
    pub titulo: String,
}

#[derive(Debug, Clone, Copy, PartialEq, Serialize)]
pub struct Progresso {
    pub feitos: u32,
    pub total: u32,
}

/// Um card. É também o que viaja para a tela; campo vazio não ocupa bytes.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Tarefa {
    pub id: Id,
    pub titulo: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub resumo: Option<String>,
    pub tipo: Tipo,
    pub prioridade: Prioridade,
    pub etapa: Etapa,
    #[serde(skip)]
    pub ordem: Option<i64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sistema: Option<Id>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub responsavel: Option<Id>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub criada_por: Option<Id>,
    /// Aberta pelo vigia de logs, e não por uma pessoa.
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub do_vigia: bool,
    pub criada_em: Instante,
    pub entrou_em: Instante,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub prazo: Option<NaiveDate>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub combinado_para: Option<NaiveDate>,
    pub tem_cliente: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub bloqueio: Option<Bloqueio>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub retorno: Option<Retorno>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub pergunta: Option<Pergunta>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub mae: Option<Mae>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub subtarefas: Option<Progresso>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub itens: Option<Progresso>,
    pub comentarios: u32,
    pub anexos: u32,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub apontado: Option<Id>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub versao: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub veredito: Option<Veredito>,
    #[serde(skip)]
    pub ultima_atividade: Instante,
    /// A última gravação na própria tarefa.
    #[serde(skip)]
    pub mexida_em: Instante,
    /// Parada tempo demais: candidata ao arquivo.
    pub parada: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub interlocutor: Option<Id>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub arquivada: Option<Arquivo>,
    /// Muda quando muda algo que o card não mostra: um comentário corrigido, um item trocado.
    /// É o que faz o painel aberto se atualizar.
    pub marca: u64,
}

const DIA: i64 = 86_400;

impl Tarefa {
    pub fn nova(id: Id, titulo: impl Into<String>, etapa: Etapa, em: Instante) -> Self {
        Tarefa {
            id,
            titulo: titulo.into(),
            resumo: None,
            tipo: Tipo::Desenvolvimento,
            prioridade: Prioridade::Media,
            etapa,
            ordem: None,
            sistema: None,
            responsavel: None,
            criada_por: None,
            do_vigia: false,
            criada_em: em,
            entrou_em: em,
            prazo: None,
            combinado_para: None,
            tem_cliente: false,
            bloqueio: None,
            retorno: None,
            pergunta: None,
            mae: None,
            subtarefas: None,
            itens: None,
            comentarios: 0,
            anexos: 0,
            apontado: None,
            versao: None,
            veredito: None,
            ultima_atividade: em,
            mexida_em: em,
            parada: false,
            interlocutor: None,
            arquivada: None,
            marca: 0,
        }
    }

    /// `lugar` separa as fontes: um comentário 7 e um item 7 não podem dar a mesma marca.
    pub fn juntar_marca(&mut self, lugar: u64, marca: u64) {
        let m = self.marca.rotate_left(7) ^ marca.wrapping_mul(0x9E37_79B9_7F4A_7C15).wrapping_add(lugar);
        // A tela lê número até 2^53.
        self.marca = m & 0x1F_FFFF_FFFF_FFFF;
    }

    /// 30 dias sem ninguém mexer, ou 15 se travada ou esperando resposta.
    fn esta_parada(&self, agora: Instante) -> bool {
        let sem_mexer = agora - self.ultima_atividade;
        let esperando = self.bloqueio.is_some() || self.pergunta.is_some();
        sem_mexer > 30 * DIA || (esperando && sem_mexer > 15 * DIA)
    }

    /// Coluna arrumada à mão fica como foi arrumada, e o que chegou depois vai para o fim.
    /// Fora isso: a mais grave primeiro, a devolvida antes das irmãs, a mais antiga na etapa.
    fn chave_de_ordem(&self) -> impl Ord + use<> {
        (
            self.ordem.is_none(),
            self.ordem.unwrap_or(0),
            self.prioridade,
            self.retorno.is_none(),
            self.entrou_em,
            Reverse(self.criada_em),
            // Criadas no mesmo segundo: a de número menor em cima, como na tela em PHP.
            self.id,
        )
    }
}

/// O quadro num instante. Quem está ligado guarda o último que recebeu e só ganha a diferença.
#[derive(Debug, Clone, PartialEq, Default)]
pub struct Quadro {
    pub versao: String,
    pub tarefas: BTreeMap<Id, Tarefa>,
    /// Os cards de cada coluna, já ordenados: a tela não repete a regra.
    pub ordem: BTreeMap<Etapa, Vec<Id>>,
    pub pessoas: Vec<Pessoa>,
    pub sistemas: Vec<Sistema>,
    /// Quantas foram concluídas hoje.
    pub hoje: u32,
}

impl Quadro {
    pub fn montar(
        tarefas: Vec<Tarefa>,
        pessoas: Vec<Pessoa>,
        sistemas: Vec<Sistema>,
        hoje: u32,
        agora: Instante,
    ) -> Self {
        let mut tarefas = tarefas;
        tarefas.sort_by_cached_key(Tarefa::chave_de_ordem);

        let mut ordem: BTreeMap<Etapa, Vec<Id>> =
            Etapa::EM_CURSO.iter().map(|&e| (e, vec![])).collect();
        for tarefa in &mut tarefas {
            ordem.entry(tarefa.etapa).or_default().push(tarefa.id);
            tarefa.parada = tarefa.esta_parada(agora);
        }

        Quadro {
            versao: String::new(),
            tarefas: tarefas.into_iter().map(|t| (t.id, t)).collect(),
            ordem,
            pessoas,
            sistemas,
            hoje,
        }
    }

    pub fn mesmo_conteudo(&self, outro: &Quadro) -> bool {
        self.tarefas == outro.tarefas
            && self.ordem == outro.ordem
            && self.pessoas == outro.pessoas
            && self.sistemas == outro.sistemas
            && self.hoje == outro.hoje
    }
}

#[derive(Debug, Serialize)]
pub struct EtapaNaTela {
    pub chave: Etapa,
    pub rotulo: &'static str,
    pub cor: &'static str,
    pub limite: Option<u32>,
    pub horas_ate_envelhecer: Option<u32>,
    pub portao: Option<&'static str>,
    pub vazio: &'static str,
    pub tem_veredito: bool,
    pub e_portao: bool,
    pub encerrada: bool,
}

pub fn etapas() -> Vec<EtapaNaTela> {
    Etapa::TODAS
        .iter()
        .map(|&e| EtapaNaTela {
            chave: e,
            rotulo: e.rotulo(),
            cor: e.cor(),
            limite: e.limite(),
            horas_ate_envelhecer: e.horas_ate_envelhecer(),
            portao: e.portao(),
            vazio: e.vazio(),
            tem_veredito: e.tem_veredito(),
            e_portao: e.e_portao(),
            encerrada: e.encerrada(),
        })
        .collect()
}

/// Só o que mudou desde o último envio.
#[derive(Debug, Serialize)]
pub struct Mudanca<'a> {
    pub versao: &'a str,
    pub agora: Instante,
    pub tarefas: Vec<&'a Tarefa>,
    pub sairam: Vec<Id>,
    /// Só as colunas em que a ordem mudou.
    pub ordem: BTreeMap<Etapa, &'a [Id]>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub pessoas: Option<&'a [Pessoa]>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sistemas: Option<&'a [Sistema]>,
    pub hoje: u32,
}

impl<'a> Mudanca<'a> {
    pub fn entre(antes: &Quadro, depois: &'a Quadro, agora: Instante) -> Self {
        Mudanca {
            versao: &depois.versao,
            agora,
            tarefas: depois
                .tarefas
                .values()
                .filter(|t| antes.tarefas.get(&t.id) != Some(t))
                .collect(),
            sairam: antes
                .tarefas
                .keys()
                .filter(|id| !depois.tarefas.contains_key(id))
                .copied()
                .collect(),
            ordem: depois
                .ordem
                .iter()
                .filter(|(etapa, ids)| antes.ordem.get(etapa) != Some(ids))
                .map(|(etapa, ids)| (*etapa, ids.as_slice()))
                .collect(),
            pessoas: (antes.pessoas != depois.pessoas).then_some(&depois.pessoas),
            sistemas: (antes.sistemas != depois.sistemas).then_some(&depois.sistemas),
            hoje: depois.hoje,
        }
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    const AGORA: Instante = 1_800_000_000;

    fn coluna(tarefas: Vec<Tarefa>) -> Vec<Id> {
        let q = Quadro::montar(tarefas, vec![], vec![], 0, AGORA);
        q.ordem[&Etapa::Backlog].clone()
    }

    fn com(id: Id, prioridade: Prioridade, entrou_em: Instante) -> Tarefa {
        Tarefa { prioridade, entrou_em, ..Tarefa::nova(id, "t", Etapa::Backlog, AGORA) }
    }

    #[test]
    fn a_mais_grave_vem_primeiro_e_a_definir_fecha_a_lista() {
        assert_eq!(
            coluna(vec![
                com(1, Prioridade::NaoDefinida, 0),
                com(2, Prioridade::Baixa, 0),
                com(3, Prioridade::Critica, 9),
                com(4, Prioridade::Media, 0),
                com(5, Prioridade::Alta, 0),
            ]),
            [3, 5, 4, 2, 1]
        );
    }

    #[test]
    fn na_mesma_prioridade_a_devolvida_passa_na_frente_da_mais_antiga() {
        let mut devolvida = com(1, Prioridade::Media, 500);
        devolvida.retorno = Some(Retorno { rotulo: "Voltou da revisão".into(), motivo: None });
        assert_eq!(
            coluna(vec![com(2, Prioridade::Media, 200), com(3, Prioridade::Media, 100), devolvida]),
            [1, 3, 2]
        );
    }

    #[test]
    fn coluna_arrumada_a_mao_fica_como_esta_e_o_que_chega_vai_para_o_fim() {
        let mut a = com(1, Prioridade::Baixa, 0);
        a.ordem = Some(0);
        let mut b = com(2, Prioridade::Media, 0);
        b.ordem = Some(1);
        assert_eq!(coluna(vec![com(3, Prioridade::Critica, 0), b, a]), [1, 2, 3]);
    }

    #[test]
    fn parada_um_mes_ou_quinze_dias_se_estiver_esperando() {
        let com_idade = |dias: i64, travada: bool| {
            let mut t = Tarefa::nova(1, "t", Etapa::Backlog, AGORA - dias * DIA);
            if travada {
                t.bloqueio = Some(Bloqueio { em: AGORA, motivo: "x".into() });
            }
            t.esta_parada(AGORA)
        };
        assert!(!com_idade(20, false));
        assert!(com_idade(31, false));
        assert!(com_idade(20, true));
        assert!(!com_idade(14, true));
    }

    #[test]
    fn a_mudanca_leva_so_o_que_mudou() {
        let monta = |titulo: &str, ids: &[Id]| {
            let t = ids.iter().map(|&i| {
                let nome = if i == 2 { titulo } else { "igual" };
                Tarefa::nova(i, nome, Etapa::Backlog, AGORA)
            });
            Quadro::montar(t.collect(), vec![], vec![], 0, AGORA)
        };
        let (antes, depois) = (monta("antes", &[1, 2, 3]), monta("depois", &[1, 2]));
        let m = Mudanca::entre(&antes, &depois, AGORA);
        assert_eq!(m.tarefas.iter().map(|t| t.id).collect::<Vec<_>>(), [2]);
        assert_eq!(m.ordem.keys().collect::<Vec<_>>(), [&Etapa::Backlog]);
        assert_eq!(m.sairam, [3]);
        assert!(m.pessoas.is_none());

        let nada = Mudanca::entre(&depois, &depois, AGORA);
        assert!(nada.tarefas.is_empty() && nada.sairam.is_empty() && nada.ordem.is_empty());
    }

    #[test]
    fn o_retorno_diz_de_onde_voltou_ate_de_etapa_aposentada() {
        assert_eq!(rotulo_do_retorno("em_staging", Tipo::Bug), "Voltou do staging");
        assert_eq!(rotulo_do_retorno("concluida", Tipo::Operacional), "Reaberta");
        assert_eq!(rotulo_do_retorno("concluida", Tipo::Bug), "Voltou da produção");
        assert_eq!(rotulo_do_retorno("em_testes", Tipo::Bug), "Voltou de Em testes");
    }

    #[test]
    fn empate_no_mesmo_segundo_fica_na_ordem_do_numero() {
        let nova = |id| Tarefa::nova(id, "x", Etapa::Aberta, AGORA);
        let q = Quadro::montar(vec![nova(43), nova(42)], vec![], vec![], 0, AGORA);
        assert_eq!(q.ordem[&Etapa::Aberta], [42, 43]);
    }

    #[test]
    fn toda_chave_vai_e_volta() {
        for &e in Etapa::TODAS {
            assert_eq!(Etapa::da_chave(e.chave()), Some(e));
        }
        assert_eq!(Etapa::da_chave("em_testes"), None);
    }
}
