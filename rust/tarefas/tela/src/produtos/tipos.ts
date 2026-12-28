/** Dinheiro sempre em centavos. */
export interface Preco {
    id: number;
    nome: string;
    /** Vazio é o padrão, que vale para todas. */
    revenda: number | null;
    revenda_nome: string | null;
    base: number;
    inclusas: number | null;
    excedente: number | null;
    limite: number | null;
    ordem: number;
    inicio: string | null;
    fim: string | null;
    vigente: boolean;
}
/** Quanto uma revenda paga por este produto. Sem revenda, é a venda direta. */
export interface Parte { revenda: number | null; nome: string | null; clientes: number; preco: string | null; valor: number }
export interface Produto {
    id: number;
    nome: string;
    slug: string;
    marca: number | null;
    natureza: 'produto' | 'interno' | 'vixcard';
    categoria: 'saas' | 'crm' | null;
    unidade: string | null;
    versao: string | null;
    responsavel: string | null;
    ativo: boolean;
    desde: string | null;
    base_url: string | null;
    url_acesso: string | null;
    tem_chave: boolean;
    capacidades: string[];
    muda_de_lado: boolean;
    clientes: number;
    cancelados: number;
    mensal: number;
    mensal_modulos: number;
    modulos: number;
    sem_preco: boolean;
    tarefas: number;
    precos: Preco[];
    partes: Parte[];
}
export interface Completo { marca: string; sistemas: Produto[]; revendas: { id: number; nome: string }[] }
export interface Evento { acao: string; preco: string | null; por: string; em: string; mudou: { campo: string; de: string | null; para: string | null }[] }
export interface Historico { eventos: Evento[]; mais: boolean }
