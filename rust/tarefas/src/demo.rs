//! Dados fictícios, no volume da produção em 24/12/2026: 123 tarefas, 70 delas no Backlog.

use std::sync::Mutex;

use chrono::{Datelike, Days, NaiveDate, TimeDelta, TimeZone};
use chrono_tz::America::Sao_Paulo;

use crate::agenda::{Compromisso, Faixa};
use crate::ao_vivo::Publicador;
use crate::banco::Achado;
use crate::detalhe::{Comentario, Detalhe, Evento, Item};
use crate::dominio::*;
use crate::sessao::{EmClientes, EmDespesas, EmProdutos, EmRevendas, NaAgenda, EmBoletos, EmReceitas, NaManutencao, NoCaixa, NoFaturamento, NoFunil, NoMonitor, Quem};

/// Quem está olhando a tela na demonstração.
pub const EU: Id = 1;

/// Pode tudo na tela, para ela aparecer inteira; nenhuma porta de gravar funciona aqui.
pub fn quem() -> Quem {
    Quem {
        id: EU,
        nome: PESSOAS[0].into(),
        ler: true,
        incluir: true,
        editar: true,
        excluir: true,
        triar: true,
        admin: true,
        agenda: NaAgenda { ler: true, incluir: true, editar: true },
        monitor: NoMonitor { ler: true, exportar: true, hostinger: true },
        manutencao: NaManutencao { ler: true, editar: true },
        funil: NoFunil { ler: true, incluir: true, editar: true, excluir: true, so_os_meus: false },
        revendas: EmRevendas { ler: true, incluir: true, editar: true, excluir: true },
        clientes: EmClientes { ler: true, incluir: true, editar: true, excluir: true, liberar: true, suspender: true },
        produtos: EmProdutos { ler: true, incluir: true, editar: true, excluir: true, historico: true },
        faturamento: NoFaturamento { ler: true, gerar: true, exportar: true, cobrancas: true, regras: true },
        despesas: EmDespesas { ler: true, incluir: true, editar: true, excluir: true, baixar: true, historico: true },
        boletos: EmBoletos { ler: true, editar: true, emitir: true },
        caixa: NoCaixa { ler: true, incluir: true, editar: true, excluir: true, historico: true },
        receitas: EmReceitas { ler: true, incluir: true, editar: true, excluir: true, baixar: true, historico: true, boletos: true },
        ..Quem::default()
    }
}

const HORA: i64 = 3600;
const PESSOAS: [&str; 6] =
    ["Rita Sampaio", "Otávio Brandt", "Lívia Queirós", "Caio Menezes", "Teresa Falcão", "Davi Albuquerque"];
const SISTEMAS: [(&str, &str); 7] = [
    ("AlfaControl", "alfacontrol"),
    ("AlfaGym", "alfagym"),
    ("AlfaHealth", "alfamed"),
    ("AlfaHome", "alfahome"),
    ("AlfaJornada", "alfajornada"),
    ("AlfaMatriz", "alfamatriz"),
    ("Gestor", "gestor"),
];
const VOLUME: [(Etapa, usize); 6] = [
    (Etapa::Aberta, 6),
    (Etapa::Backlog, 70),
    (Etapa::EmAndamento, 24),
    (Etapa::EmRevisao, 7),
    (Etapa::EmStaging, 12),
    (Etapa::EmProducao, 4),
];
const ACOES: [&str; 12] = [
    "Corrigir", "Rever", "Mostrar", "Exportar", "Agrupar", "Validar", "Simplificar", "Acelerar", "Testar",
    "Ajustar", "Separar", "Conferir",
];
const ASSUNTOS: [&str; 17] = [
    "o filtro por período no relatório de acessos",
    "a importação da planilha de moradores",
    "o recibo que sai sem o desconto",
    "a agenda de avaliações da semana",
    "o aviso de vencimento do contrato",
    "a segunda via do boleto",
    "o cadastro de visitante pelo celular",
    "a ordem das colunas na lista de clientes",
    "o cálculo de horas no feriado",
    "a troca de senha no primeiro acesso",
    "o gráfico de entradas do mês",
    "a foto que não abre no detalhe",
    "o e-mail de boas-vindas",
    "a permissão de quem só consulta",
    "o histórico de alterações do plano",
    "a busca por CPF com pontuação",
    "o fechamento do caixa em duas unidades",
];
const RESUMOS: [&str; 6] = [
    "Pedido do cliente depois da última atualização.",
    "Acontece só com mais de uma unidade cadastrada.",
    "O time de suporte recebeu três relatos nesta semana.",
    "Precisa funcionar também no celular.",
    "Falta combinar o texto que aparece na tela.",
    "Hoje isso é feito à mão numa planilha.",
];
const COMENTARIOS: [&str; 6] = [
    "Consegui repetir o erro com os dados de teste.",
    "Deixei a primeira parte pronta, falta o caso com desconto.",
    "O cliente confirmou que o formato novo atende.",
    "Subi a correção, pode olhar quando der.",
    "Vale conferir também na tela de relatórios.",
    "Combinado, sigo por esse caminho.",
];
const PERGUNTAS: [&str; 3] = [
    "O relatório deve considerar também os contratos já encerrados?",
    "Posso trocar a ordem dos campos ou o cliente já se acostumou assim?",
    "Esse aviso vai para todo mundo ou só para quem administra?",
];
const PASSOS: [&str; 5] =
    ["Repetir o problema", "Corrigir o cálculo", "Cobrir com teste", "Conferir no celular", "Avisar o suporte"];

/// Sorteio que dá sempre o mesmo resultado: a demonstração nasce igual toda vez.
struct Sorteio(u64);

impl Sorteio {
    fn ate(&mut self, n: u64) -> u64 {
        self.0 ^= self.0 << 13;
        self.0 ^= self.0 >> 7;
        self.0 ^= self.0 << 17;
        self.0 % n
    }

    fn em_cem(&mut self, chance: u64) -> bool {
        self.ate(100) < chance
    }

    fn um<'a, T>(&mut self, lista: &'a [T]) -> &'a T {
        &lista[self.ate(lista.len() as u64) as usize]
    }

    fn pessoa(&mut self) -> Id {
        1 + self.ate(PESSOAS.len() as u64)
    }
}

struct Ficha {
    tarefa: Tarefa,
    detalhe: Detalhe,
}

struct Dados {
    fichas: Vec<Ficha>,
    sorteio: Sorteio,
    hoje: u32,
    compromissos: Vec<Compromisso>,
}

/// O segundo é se mostra o pior caso.
pub struct Demo(Mutex<Dados>, pub bool);

fn evento(etapa: Etapa, em: Instante, por: Id) -> Evento {
    Evento { etapa: etapa.rotulo().into(), em, por: Some(por), motivo: None, volta: false }
}

fn comentario(d: &mut Detalhe, autor: Id, texto: &str, em: Instante, pergunta: bool) {
    let id = d.comentarios.len() as Id + 1;
    d.comentarios.push(Comentario { id, autor: Some(autor), texto: texto.into(), em, pergunta, editado: false });
}

/// "Corrigir" + "o recibo…". Todas as combinações antes de repetir uma.
fn titulo(n: usize) -> String {
    format!("{} {}", ACOES[n % ACOES.len()], ASSUNTOS[n % ASSUNTOS.len()])
}

impl Demo {
    pub fn novo(agora: Instante, pior_caso: bool) -> Self {
        let mut s = Sorteio(0x9E37_79B9_7F4A_7C15);
        let mut fichas = Vec::new();
        let hoje = Sao_Paulo.timestamp_opt(agora, 0).unwrap().date_naive();

        for (etapa, quantas) in VOLUME {
            for _ in 0..quantas {
                let n = fichas.len();
                let horas = match etapa {
                    Etapa::Backlog => 20 + s.ate(900),
                    Etapa::EmAndamento => s.ate(110),
                    _ => s.ate(60),
                } as i64;
                let entrou = agora - horas * HORA - s.ate(HORA as u64) as i64;
                let criada = entrou - (2 + s.ate(200) as i64) * HORA;
                let mut t = Tarefa::nova(300 + n as Id * 3 + s.ate(3), titulo(n), etapa, criada);
                let mut d = Detalhe::default();
                t.entrou_em = entrou;
                t.ultima_atividade = entrou;
                t.criada_por = Some(s.pessoa());
                t.sistema = (!s.em_cem(6)).then(|| 1 + s.ate(SISTEMAS.len() as u64));
                t.responsavel = (etapa != Etapa::Aberta && !s.em_cem(4)).then(|| s.pessoa());
                t.tipo = [Tipo::Desenvolvimento, Tipo::Desenvolvimento, Tipo::Bug][s.ate(3) as usize];
                if matches!(etapa, Etapa::Backlog | Etapa::EmAndamento) && s.em_cem(12) {
                    t.tipo = Tipo::Operacional;
                }
                t.do_vigia = t.tipo == Tipo::Bug && n % 2 == 0;
                t.prioridade = match s.ate(100) {
                    _ if etapa == Etapa::Aberta => Prioridade::NaoDefinida,
                    0..=3 => Prioridade::Critica,
                    4..=21 => Prioridade::Alta,
                    22..=77 => Prioridade::Media,
                    _ => Prioridade::Baixa,
                };
                if s.em_cem(65) {
                    t.resumo = Some((*s.um(&RESUMOS)).into());
                }
                if s.em_cem(25) {
                    t.prazo = hoje.checked_add_days(Days::new(s.ate(20))).and_then(|d| d.checked_sub_days(Days::new(4)));
                    t.tem_cliente = true;
                    if s.em_cem(60) {
                        t.combinado_para = t.prazo.and_then(|p| p.checked_add_days(Days::new(3)));
                    }
                }

                if s.em_cem(35) {
                    let feitos = s.ate(PASSOS.len() as u64 + 1) as usize;
                    d.itens = PASSOS
                        .iter()
                        .enumerate()
                        .map(|(i, p)| Item { id: i as Id + 1, texto: (*p).into(), feito: i < feitos })
                        .collect();
                }
                for i in 0..s.ate(4) {
                    let em = criada + (i as i64 + 1) * (entrou - criada) / 5;
                    let autor = s.pessoa();
                    comentario(&mut d, autor, s.um(&COMENTARIOS), em, false);
                }
                t.anexos = if s.em_cem(30) { 1 + s.ate(4) as u32 } else { 0 };
                d.detalhes = Some(format!(
                    "{} precisa ficar claro para quem usa a tela todo dia.\n\nTarefa fictícia, criada para a demonstração.",
                    t.titulo
                ));
                if etapa != Etapa::Aberta {
                    d.eventos.push(evento(Etapa::Aberta, criada, t.criada_por.unwrap_or(EU)));
                }
                d.eventos.push(evento(etapa, entrou, t.responsavel.unwrap_or(EU)));

                if etapa.e_portao() {
                    t.apontado = (!s.em_cem(25)).then(|| s.pessoa());
                }
                if etapa.tem_veredito() && t.tipo.passa_pelos_portoes() && s.em_cem(50) {
                    t.veredito = Some(Veredito { aprovado: s.em_cem(85), por: t.apontado.or(Some(s.pessoa())) });
                }
                if etapa == Etapa::EmProducao {
                    t.versao = Some("v2026.12.23.1".into());
                }
                if etapa == Etapa::EmAndamento && s.em_cem(20) {
                    t.retorno = Some(Retorno {
                        rotulo: rotulo_do_retorno(s.um(&["em_revisao", "em_staging"]), t.tipo),
                        motivo: Some("O total não bate quando há desconto na segunda parcela.".into()),
                    });
                }
                if etapa != Etapa::Aberta && s.em_cem(6) {
                    t.bloqueio = Some(Bloqueio {
                        em: entrou + (agora - entrou) / 2,
                        motivo: "Esperando o cliente mandar o modelo da planilha.".into(),
                    });
                }
                if matches!(etapa, Etapa::EmRevisao | Etapa::EmStaging | Etapa::EmAndamento) && s.em_cem(16) {
                    let para = if s.em_cem(50) { EU } else { s.pessoa() };
                    perguntar(&mut t, &mut d, agora - s.ate(20) as i64 * HORA, para, s.um(&PERGUNTAS), 1 + s.ate(3) as u32);
                }
                fichas.push(Ficha { tarefa: t, detalhe: d });
            }
        }

        // Duas filhas da mesma mãe, em colunas diferentes.
        let mae = Mae { id: fichas[80].tarefa.id, titulo: fichas[80].tarefa.titulo.clone() };
        for i in [20, 102] {
            fichas[i].tarefa.mae = Some(mae.clone());
        }
        fichas[80].tarefa.subtarefas = Some(Progresso { feitos: 1, total: 3 });

        if pior_caso {
            piorar(&mut fichas, agora);
        }
        let compromissos = compromissos(hoje, &fichas, pior_caso);
        Demo(Mutex::new(Dados { fichas, sorteio: s, hoje: 3, compromissos }), pior_caso)
    }

    pub fn quadro(&self, agora: Instante) -> Quadro {
        self.0.lock().unwrap().quadro(agora)
    }

    pub fn detalhe(&self, id: Id, quadro: &Quadro) -> Option<Detalhe> {
        let d = self.0.lock().unwrap();
        let achado = d.fichas.iter().find(|f| f.tarefa.id == id)?.detalhe.clone();
        let reunioes = d.compromissos.iter().filter(|c| c.tarefa == Some(id)).cloned().collect();
        Some(Detalhe { tarefa: quadro.tarefas.get(&id).cloned(), conversa: true, reunioes, ..achado })
    }

    pub fn agenda(&self, de: NaiveDate, ate: NaiveDate) -> Faixa {
        let d = self.0.lock().unwrap();
        Faixa {
            marca: "demo".into(),
            compromissos: d.compromissos.iter().filter(|c| c.data <= ate && c.data_fim >= de).cloned().collect(),
            com_reuniao: d.compromissos.iter().filter_map(|c| c.tarefa).collect(),
            equipe: (1..=PESSOAS.len() as Id).collect(),
        }
    }

    pub fn buscar(&self, termo: &str) -> Vec<Achado> {
        let termo = termo.to_lowercase();
        let tem = |texto: &str| texto.to_lowercase().contains(&termo);
        let d = self.0.lock().unwrap();
        d.fichas
            .iter()
            .filter_map(|f| {
                let onde = [
                    ("descricao", f.detalhe.detalhes.as_deref().is_some_and(tem)),
                    ("conversa", f.detalhe.comentarios.iter().any(|c| tem(&c.texto))),
                    ("checklist", f.detalhe.itens.iter().any(|i| tem(&i.texto))),
                    ("bloqueio", f.tarefa.bloqueio.as_ref().is_some_and(|b| tem(&b.motivo))),
                    ("retorno", f.tarefa.retorno.as_ref().and_then(|r| r.motivo.as_deref()).is_some_and(tem)),
                    ("versao", f.tarefa.versao.as_deref().is_some_and(tem)),
                ]
                .into_iter()
                .find(|(_, achou)| *achou)?
                .0;
                Some(Achado { id: f.tarefa.id, onde: onde.into() })
            })
            .collect()
    }

    /// Faz de conta que outra pessoa do time mexeu no quadro, e diz o que ela fez.
    pub fn simular(&self, agora: Instante, publicador: &Publicador) -> String {
        let mut d = self.0.lock().unwrap();
        let frase = d.simular(agora);
        // Publica antes de soltar a trava: dois cliques juntos não saem fora de ordem.
        publicador.publicar(d.quadro(agora));
        frase
    }
}

fn perguntar(t: &mut Tarefa, d: &mut Detalhe, em: Instante, para: Id, texto: &str, rodada: u32) {
    let autor = if para == EU { 3 } else { EU };
    comentario(d, autor, texto, em, true);
    t.interlocutor = Some(para);
    t.pergunta = Some(Pergunta { em, para: Some(para), rodada, texto: Some(texto.into()), de: Some(autor) });
}

impl Dados {
    fn quadro(&self, agora: Instante) -> Quadro {
        let tarefas = self
            .fichas
            .iter()
            .map(|f| {
                let mut t = f.tarefa.clone();
                t.comentarios = f.detalhe.comentarios.len() as u32;
                let feitos = f.detalhe.itens.iter().filter(|i| i.feito).count() as u32;
                let total = f.detalhe.itens.len() as u32;
                t.itens = (total > 0).then_some(Progresso { feitos, total });
                t.marca = (t.ultima_atividade as u64) & 0xFFFF_FFFF;
                t
            })
            .collect();
        let pessoas =
            PESSOAS.iter().zip(1..).map(|(n, id)| Pessoa { id, nome: (*n).into(), ativa: true, escolhivel: true }).collect();
        let sistemas = SISTEMAS
            .iter()
            .zip(1..)
            .map(|((nome, slug), id)| Sistema { id, nome: (*nome).into(), slug: (*slug).into(), ativo: true, natureza: "produto".into(), marca: None })
            .collect();
        Quadro::montar(tarefas, pessoas, sistemas, self.hoje, agora)
    }

    fn simular(&mut self, agora: Instante) -> String {
        let quem = 2 + self.sorteio.ate(PESSOAS.len() as u64 - 1);
        let nome = PESSOAS[quem as usize - 1];
        let acao = self.sorteio.ate(10);

        if acao == 0 || self.fichas.is_empty() {
            let id = self.fichas.iter().map(|f| f.tarefa.id).max().unwrap_or(300) + 1;
            let mut t = Tarefa::nova(id, titulo(id as usize), Etapa::Aberta, agora);
            t.prioridade = Prioridade::NaoDefinida;
            t.criada_por = Some(quem);
            t.sistema = Some(1 + self.sorteio.ate(SISTEMAS.len() as u64));
            let detalhe = Detalhe { eventos: vec![evento(Etapa::Aberta, agora, quem)], ..Detalhe::default() };
            self.fichas.push(Ficha { tarefa: t, detalhe });
            return format!("{nome} abriu a #{id}");
        }

        let i = self.sorteio.ate(self.fichas.len() as u64) as usize;
        let texto = *self.sorteio.um(&COMENTARIOS);
        let Ficha { tarefa: t, detalhe: d } = &mut self.fichas[i];
        t.ultima_atividade = agora;
        let id = t.id;

        match acao {
            1..=3 => {
                comentario(d, quem, texto, agora, false);
                format!("{nome} comentou na #{id}")
            }
            _ if t.bloqueio.take().is_some() => format!("{nome} destravou a #{id}"),
            4 => {
                t.bloqueio = Some(Bloqueio { em: agora, motivo: "Esperando a resposta do fornecedor.".into() });
                format!("{nome} bloqueou a #{id}")
            }
            _ => {
                let destino = match t.etapa {
                    Etapa::Aberta => Some(Etapa::Backlog),
                    Etapa::Backlog => Some(Etapa::EmAndamento),
                    Etapa::EmAndamento if !t.tipo.passa_pelos_portoes() => None,
                    Etapa::EmAndamento => Some(Etapa::EmRevisao),
                    Etapa::EmRevisao => Some(Etapa::EmStaging),
                    Etapa::EmStaging => Some(Etapa::EmProducao),
                    Etapa::EmProducao | Etapa::Concluida | Etapa::Cancelada => None,
                };
                let Some(destino) = destino else {
                    self.fichas.remove(i);
                    self.hoje += 1;
                    return format!("{nome} concluiu a #{id}");
                };
                t.etapa = destino;
                t.entrou_em = agora;
                t.responsavel.get_or_insert(quem);
                if t.prioridade == Prioridade::NaoDefinida {
                    t.prioridade = Prioridade::Media;
                }
                (t.retorno, t.pergunta, t.veredito) = (None, None, None);
                t.apontado = destino.e_portao().then_some(quem);
                if destino == Etapa::EmProducao {
                    t.versao = Some("v2026.12.24.1".into());
                }
                d.eventos.push(evento(destino, agora, quem));
                format!("{nome} moveu a #{id} para {}", destino.rotulo())
            }
        }
    }
}

/// Textos e números feitos para quebrar a tela. Só para teste, nunca na demonstração normal.
/// A semana de hoje cheia, com reunião por cima de reunião, uma que vira a noite e uma de vários dias.
fn compromissos(hoje: NaiveDate, fichas: &[Ficha], pior_caso: bool) -> Vec<Compromisso> {
    let domingo = hoje - TimeDelta::days(hoje.weekday().num_days_from_sunday().into());
    // (título, categoria, dia da semana, início, dia do fim, fim, pessoas)
    type Linha = (&'static str, &'static str, i64, &'static str, i64, &'static str, &'static [Id]);
    const LINHAS: [Linha; 18] = [
        ("Planejamento da semana", "interna", 1, "09:00", 1, "10:00", &[1, 2, 3, 4, 5, 6]),
        ("Mostrar o relatório novo", "cliente", 1, "09:30", 1, "11:00", &[1, 3]),
        ("Conversa com o suporte", "interna", 1, "10:15", 1, "10:45", &[2]),
        ("Dúvidas do contrato", "cliente", 2, "14:00", 2, "15:00", &[1, 5]),
        ("Refazer o cálculo do recibo", "desenvolvimento", 2, "14:30", 2, "17:30", &[4]),
        ("Rever o texto dos avisos", "foco", 2, "08:00", 2, "08:15", &[6]),
        ("Atualização do servidor", "deploy", 3, "22:00", 4, "01:30", &[2, 4]),
        ("Treino da equipe de atendimento", "externo", 3, "13:00", 3, "17:00", &[3, 6]),
        ("Acompanhar a implantação", "cliente", 3, "09:00", 5, "12:00", &[5]),
        ("Revisão de código", "desenvolvimento", 4, "10:00", 4, "11:00", &[1, 4]),
        ("Entrevista", "interna", 4, "15:00", 4, "16:00", &[1, 2]),
        ("Fechamento do mês", "interna", 5, "16:00", 5, "17:00", &[1, 2, 5]),
        ("Escrever a ajuda da tela", "foco", 5, "09:00", 5, "11:30", &[6]),
        ("Feira do setor", "externo", 9, "08:00", 11, "18:00", &[2, 3]),
        ("Demonstração para cliente novo", "cliente", 9, "15:00", 9, "16:00", &[1]),
        ("Combinar o próximo trimestre", "interna", 16, "10:00", 16, "12:00", &[1, 2, 3]),
        ("Visita à unidade nova", "externo", -4, "14:00", -4, "16:00", &[3]),
        ("Rever os chamados", "interna", -5, "09:00", -5, "10:00", &[1, 6]),
    ];
    let mut lista: Vec<Compromisso> = LINHAS
        .iter()
        .enumerate()
        .map(|(i, &(titulo, categoria, dia, hora, dia_fim, hora_fim, pessoas))| Compromisso {
            id: i as Id + 1,
            titulo: titulo.into(),
            descricao: (i % 3 == 0).then(|| "Trazer os números da última semana.\nhttps://exemplo.test/sala/42".into()),
            categoria: categoria.into(),
            data: domingo + TimeDelta::days(dia),
            hora: hora.into(),
            data_fim: domingo + TimeDelta::days(dia_fim),
            hora_fim: hora_fim.into(),
            duracao_modo: dia == dia_fim && hora_fim.ends_with("00") && hora.ends_with("00"),
            duracao_horas: None,
            tarefa: matches!(i, 1 | 4 | 9).then(|| fichas[76 + i].tarefa.id),
            sistema: (categoria == "deploy").then_some(6),
            pessoas: pessoas.to_vec(),
            criado_por: pessoas[0],
        })
        .collect();
    for c in lista.iter_mut().filter(|c| c.duracao_modo) {
        let hora = |h: &str| h[..2].parse::<f64>().unwrap_or(0.0);
        c.duracao_horas = Some(hora(&c.hora_fim) - hora(&c.hora));
    }
    if pior_caso {
        let modelo = lista[0].clone();
        for i in 0..14 {
            let mut c = Compromisso { id: 100 + i, data: hoje, data_fim: hoje, ..modelo.clone() };
            c.titulo = if i % 2 == 0 { "ReuniãoSemNenhumEspaçoNoNome".repeat(6) } else { c.titulo.repeat(8) };
            lista.push(c);
        }
    }
    lista
}

fn piorar(fichas: &mut [Ficha], agora: Instante) {
    let sem_espaco = "SQLSTATE[HY000]_connection_refused_at_vendor/laravel/framework/src/Illuminate/Database/Connection.php:829";
    let longo = "Erro ao sincronizar o cadastro de todas as unidades do cliente quando duas pessoas salvam ao mesmo tempo ";
    for i in [0, 6, 76, 100, 107, 119] {
        let t = &mut fichas[i].tarefa;
        t.titulo = if i % 2 == 0 { longo.repeat(3) } else { sem_espaco.repeat(2) };
        t.resumo = Some(sem_espaco.repeat(3));
        t.prioridade = Prioridade::Critica;
        t.criada_por = None;
        t.anexos = 1284;
        t.subtarefas = Some(Progresso { feitos: 99, total: 128 });
        t.mae = Some(Mae { id: 99_999, titulo: longo.into() });
        t.bloqueio = Some(Bloqueio { em: agora - 400 * 24 * HORA, motivo: longo.repeat(4) });
        t.retorno = Some(Retorno { rotulo: rotulo_do_retorno("pronta_producao", t.tipo), motivo: Some(sem_espaco.repeat(2)) });
        t.versao = Some(sem_espaco.into());
        perguntar(t, &mut fichas[i].detalhe, agora, EU, &longo.repeat(3), 12);
    }
    fichas[1].tarefa.titulo = "Ó".into();
    fichas[2].tarefa.titulo = "<b>negrito</b> & \"aspas\" 🧯 العربية 中文".into();
}

#[cfg(test)]
mod testes {
    use super::*;

    const AGORA: Instante = 1_800_000_000;

    #[test]
    fn nasce_no_volume_da_producao_e_sem_numero_repetido() {
        let q = Demo::novo(AGORA, false).quadro(AGORA);
        assert_eq!(q.tarefas.len(), 123);
        assert_eq!(q.ordem[&Etapa::Backlog].len(), 70);
    }

    #[test]
    fn mil_simulacoes_nao_quebram_e_todas_publicam() {
        let demo = Demo::novo(AGORA, true);
        let p = Publicador::novo(demo.quadro(AGORA));
        for i in 1..=1000 {
            let antes = p.atual().versao.clone();
            let frase = demo.simular(AGORA + i, &p);
            assert_ne!(p.atual().versao, antes, "não publicou: {frase}");
        }
        let q = p.atual();
        assert_eq!(q.ordem.values().map(Vec::len).sum::<usize>(), q.tarefas.len());
    }

    #[test]
    fn busca_acha_o_que_so_esta_no_checklist() {
        let demo = Demo::novo(AGORA, false);
        assert!(!demo.buscar("avisar o SUPORTE").is_empty());
        assert!(demo.buscar("nada disto existe").is_empty());
    }
}
