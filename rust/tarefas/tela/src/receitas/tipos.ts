import type { Linha } from '../faturamento/tipos';

export interface Nome { id: number; nome: string }
export interface Conta extends Nome { ativa: boolean }
export type Tipo = 'locacao_sistema' | 'locacao_cliente' | 'avulsa' | 'direta';

/** Dinheiro sempre em centavos; datas como "AAAA-MM-DD". */
export interface Receita {
    id: number;
    descricao: string;
    tipo: Tipo;
    status: 'pendente' | 'pago' | 'cancelado';
    valor: number;
    vencimento: string;
    pago_em: string | null;
    valor_pago: number | null;
    competencia: string | null;
    forma: string | null;
    conta: number | null;
    revenda: Nome | null;
    cliente: Nome | null;
    documento: string | null;
    sistema: number | null;
    boleto: { status: string | null; url: string | null } | null;
    anexos: number;
}
/** O que o fechamento do mês ainda vai cobrar. */
export interface Prevista { revenda: Nome; competencia: string; vencimento: string; valor: number }
export interface Completo {
    marca: string;
    hoje: string;
    /** Sem as pontas, são todos os meses. */
    periodo: { de: string | null; ate: string | null };
    itens: Receita[];
    cortada: boolean;
    previstas: Prevista[];
    contas: Conta[];
}

export interface Anexo { id: number; tipo: 'nf' | 'boleto'; nome: string; tamanho: number; em: number | null }
export interface Evento { acao: string; por: string; em: string; arquivo: string | null; mudou: { campo: string; de: string | null; para: string | null }[] }
export interface Ficha {
    receita: Receita;
    criada_em: number | null;
    linha_digitavel: string | null;
    boleto_emitido_em: number | null;
    boleto_conferido_em: number | null;
    boleto_erro: string | null;
    boleto_automatico: boolean;
    linhas: Linha[];
    anexos: Anexo[];
    /** Vazio para quem não vê a Auditoria. */
    historico: Evento[] | null;
    mais_historico: boolean;
}
export interface DaLista extends Nome { revenda: number | null; conta: number | null }
export interface Listas { revendas: DaLista[]; clientes: DaLista[]; sistemas: Nome[] }

/** O que o formulário de receita nova já traz. */
export type Rascunho = Partial<Pick<Receita, 'descricao' | 'tipo' | 'valor' | 'competencia' | 'conta' | 'forma' | 'sistema'>> & { revenda?: number; cliente?: number };
