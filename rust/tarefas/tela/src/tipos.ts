export type EtapaEmCurso = 'aberta' | 'backlog' | 'em_desenvolvimento' | 'em_revisao' | 'em_staging' | 'em_producao';
export type Etapa = EtapaEmCurso | 'concluida' | 'cancelada';
export type Prioridade = 'critica' | 'alta' | 'media' | 'baixa' | 'nao_definida';
export type Tipo = 'desenvolvimento' | 'bug' | 'operacional';

export interface EtapaNaTela {
    chave: Etapa;
    rotulo: string;
    cor: string;
    limite: number | null;
    horas_ate_envelhecer: number | null;
    portao: string | null;
    vazio: string;
    tem_veredito: boolean;
    e_portao: boolean;
    encerrada: boolean;
}
export interface Pessoa { id: number; nome: string; ativa: boolean; escolhivel: boolean }
export interface Sistema { id: number; nome: string; slug: string; ativo: boolean; natureza: string; marca: number | null }
export interface Progresso { feitos: number; total: number }
export interface Eu {
    id: number;
    nome: string;
    email: string;
    /** Vê as tarefas. Quem só tem outra tela entra direto nela. */
    ler: boolean;
    incluir: boolean;
    editar: boolean;
    excluir: boolean;
    triar: boolean;
    admin: boolean;
    exibicao: boolean;
    /** O que pode na Agenda, que tem permissão própria. */
    agenda: { ler: boolean; incluir: boolean; editar: boolean };
    /** Sem o painel financeiro, a pessoa vê só a própria carteira. */
    funil: { ler: boolean; incluir: boolean; editar: boolean; excluir: boolean; so_os_meus: boolean };
    revendas: { ler: boolean; incluir: boolean; editar: boolean; excluir: boolean };
    /** Liberar e renovar licença, e suspender e reativar, são permissões à parte. */
    clientes: { ler: boolean; incluir: boolean; editar: boolean; excluir: boolean; liberar: boolean; suspender: boolean };
    /** Histórico é de quem vê a Auditoria. */
    receitas: { ler: boolean; incluir: boolean; editar: boolean; excluir: boolean; baixar: boolean; historico: boolean; boletos: boolean };
    /** Cobrança de revendas. */
    boletos: { ler: boolean; editar: boolean; emitir: boolean };
    caixa: { ler: boolean; incluir: boolean; editar: boolean; excluir: boolean; historico: boolean };
    despesas: { ler: boolean; incluir: boolean; editar: boolean; excluir: boolean; baixar: boolean; historico: boolean };
    faturamento: { ler: boolean; gerar: boolean; exportar: boolean; cobrancas: boolean; regras: boolean };
    produtos: { ler: boolean; incluir: boolean; editar: boolean; excluir: boolean; historico: boolean };
    monitor: { ler: boolean; exportar: boolean; hostinger: boolean };
    /** Editar é mexer no que o vigia ignora. */
    manutencao: { ler: boolean; editar: boolean };
}

export interface Tarefa {
    id: number;
    titulo: string;
    resumo?: string;
    tipo: Tipo;
    prioridade: Prioridade;
    etapa: Etapa;
    sistema?: number;
    responsavel?: number;
    criada_por?: number;
    /** Aberta pelo vigia de logs. */
    do_vigia?: boolean;
    criada_em: number;
    entrou_em: number;
    prazo?: string;
    combinado_para?: string;
    tem_cliente: boolean;
    bloqueio?: { em: number; motivo: string };
    retorno?: { rotulo: string; motivo: string | null };
    pergunta?: { em: number; para: number | null; de: number | null; rodada: number; texto: string | null };
    mae?: { id: number; titulo: string };
    subtarefas?: Progresso;
    itens?: Progresso;
    comentarios: number;
    anexos: number;
    apontado?: number;
    interlocutor?: number;
    versao?: string;
    veredito?: { aprovado: boolean; por: number | null };
    arquivada?: { em: number; por: number | null; motivo: string | null; rotulo: string; nota: string | null };
    parada: boolean;
    /** Muda quando qualquer coisa da tarefa muda, até o que o card não mostra. */
    marca: number;
}

export type Ordem = Partial<Record<Etapa, number[]>>;

export interface Completo {
    versao: string;
    agora: number;
    eu: Eu;
    token: string;
    casa: string;
    menu: Menu | null;
    minutos: number | null;
    vira_compromisso: boolean;
    demo: boolean;
    etapas: EtapaNaTela[];
    fluxos: Record<Tipo, Record<Etapa, Etapa[]>>;
    motivos_do_arquivo: [string, string][];
    pessoas: Pessoa[];
    sistemas: Sistema[];
    tarefas: Tarefa[];
    ordem: Ordem;
    hoje: number;
}
/** As telas que moram aqui; as outras ainda são páginas do AlfaMatriz. */
export type Tela = 'tarefas' | 'agenda' | 'caixa' | 'cobranca-revendas' | 'despesas' | 'faturamento' | 'funil' | 'manutencao' | 'monitor' | 'produtos' | 'projetos' | 'receitas' | 'revendas';
export interface ItemDoMenu { rotulo: string; caminho?: string; tela?: Tela; icone: string }
export interface Menu {
    grupos: { nome: string; itens: ItemDoMenu[] }[];
    abas: ItemDoMenu[];
    inicio: string | null;
    conta: string;
    rodape: { rotulo: string; caminho: string; conta: boolean } | null;
    sino: boolean;
}
export interface AvisoDoSino {
    id: number;
    icone: string;
    titulo: string;
    meta: string | null;
    tom: 'crit' | 'warn' | 'brand';
    em: number | null;
    lido: boolean;
    /** Aonde leva no AlfaMatriz. Sem ele, o aviso se resolve neste quadro. */
    caminho: string | null;
    tarefa: number | null;
    espera: boolean;
    /** O dia da Agenda de que o aviso fala. */
    dia: string | null;
}
export interface Sino { nao_lidos: number; ultimo: number; ultimo_sonoro: number; avisos: AvisoDoSino[] }

export interface Mudanca {
    versao: string;
    agora: number;
    tarefas: Tarefa[];
    sairam: number[];
    ordem: Ordem;
    pessoas?: Pessoa[];
    sistemas?: Sistema[];
    hoje: number;
}

export interface Resumo { id: number; titulo: string; etapa: Etapa; responsavel: number | null }
export interface Item { id: number; texto: string; feito: boolean }
export interface Anexo { id: number; nome: string; imagem: boolean; miniatura: boolean; tamanho: number; autor: number | null }
export interface Entrega {
    numero: number;
    por: number | null;
    em: number;
    o_que_foi_feito: string;
    como_testar: string;
    pr_commits: string | null;
}
export interface Referencia {
    pr: boolean;
    nome: string;
    titulo: string;
    url: string | null;
    autor: string | null;
    estado: string | null;
    branch: string | null;
}
export interface Teste { aprovado: boolean; por: number | null; em: number; notas: string | null; vale: boolean }
export interface Evento { etapa: string; em: number; por: number | null; motivo: string | null; volta: boolean }
export interface Combinado { em: number; por: string; de: string | null; para: string | null }
export interface Comentario { id: number; autor: number | null; texto: string; em: number; pergunta: boolean; editado: boolean }
export interface Detalhe {
    tarefa: Tarefa | null;
    detalhes: string | null;
    pedido_por: string | null;
    /** Ausente para quem não vê as conversas do T3. */
    conversa_t3?: string;
    defeito_quem: string | null;
    defeito_quando: string | null;
    duplicada_de: Resumo | null;
    duplicadas: Resumo[];
    subtarefas: Resumo[];
    itens: Item[];
    anexos: Anexo[];
    retorno_anexos: number[];
    entregas: Entrega[];
    entrega_atual: number | null;
    referencias: Referencia[];
    testes: Teste[];
    eventos: Evento[];
    combinados: Combinado[];
    conversa: boolean;
    escreve: boolean;
    novas: number;
    comentarios: Comentario[];
    /** Os compromissos ligados a ela, para quem vê a Agenda. */
    reunioes: Compromisso[];
}
export type Categoria = 'interna' | 'cliente' | 'desenvolvimento' | 'deploy' | 'externo' | 'foco';
export interface Compromisso {
    id: number;
    titulo: string;
    descricao: string | null;
    categoria: Categoria;
    data: string;
    hora: string;
    data_fim: string;
    hora_fim: string;
    /** O término saiu da duração, e não de um horário escolhido. */
    duracao_modo: boolean;
    duracao_horas: number | null;
    tarefa: number | null;
    sistema: number | null;
    pessoas: number[];
    criado_por: number;
}
export interface FaixaDaAgenda { marca: string; compromissos: Compromisso[]; com_reuniao: number[]; equipe: number[] }
/** Só para quem vê as conversas do T3. */
export interface T3 { links: Record<number, string>; repositorios: Record<number, string>; ensaio: boolean }

export interface Parecida {
    id: number;
    titulo: string;
    etapa: string;
    prioridade: string;
    sistema: number | null;
    arquivada: boolean;
}

export interface Encerrada extends Tarefa { ciclo: number; encerrada_em: number }
export interface PaginaDoHistorico { tarefas: Encerrada[]; total: number; geral: number; pagina: number; paginas: number }

export interface NaLista {
    tarefa: number;
    titulo: string;
    etapa: Etapa;
    velha: boolean;
    novas: number;
    pergunta_para_voce: boolean;
    autor: number | null;
    previa: string;
    em: number;
}
/** A última mensagem de uma tarefa, para o card. */
export interface Previa { autor: number | null; texto: string; em: number }
export interface Mensagem extends Comentario { nova: boolean; tique: 'enviada' | 'entregue' | 'lida' | null }
export interface SalaDeConversa {
    tarefa: number;
    titulo: string;
    etapa: Etapa;
    espera_voce: boolean;
    espera_de: number | null;
    rodadas: number;
    somente_leitura: boolean;
    pode_perguntar: boolean;
    outro_lado: number | null;
    participantes: number[];
    presenca: { id: number; ligado: boolean; visto_em: number | null }[];
    mensagens: Mensagem[];
}
