export interface Nome { id: number; nome: string }
export interface Conta extends Nome { ativa: boolean }

/** O que a receita e a despesa têm em comum. Dinheiro sempre em centavos; datas como "AAAA-MM-DD". */
export interface Lancado {
    id: number;
    descricao: string;
    status: string;
    valor: number;
    vencimento: string;
    pago_em: string | null;
    valor_pago: number | null;
    /** "AAAA-MM" */
    competencia: string | null;
    forma: string | null;
    conta: number | null;
    anexos: number;
}
export interface DoPeriodo<T extends { id: number } = { id: number }> {
    marca: string;
    hoje: string;
    /** Sem as pontas, são todos os meses. */
    periodo: { de: string | null; ate: string | null };
    itens: T[];
    cortada: boolean;
}
export interface Pacote<T extends { id: number }> extends DoPeriodo<T> {
    contas: Conta[];
}
export interface Anexo { id: number; tipo: 'nf' | 'boleto'; nome: string; tamanho: number; em: number | null }
export interface Evento { acao: string; por: string; em: string; arquivo: string | null; mudou: { campo: string; de: string | null; para: string | null }[] }
/** Vazio para quem não vê a Auditoria. */
export interface ComHistorico { historico: Evento[] | null; mais_historico: boolean }
