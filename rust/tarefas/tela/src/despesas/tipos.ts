import type { Anexo, ComHistorico, Conta, Lancado, Nome, Pacote } from '../financeiro/tipos';

export interface Categoria extends Conta { grupo: string }
export interface Despesa extends Lancado {
    status: 'em_aberto' | 'pago' | 'cancelado';
    fornecedor: Nome | null;
    documento: string | null;
    categoria: number | null;
    centro: number | null;
    /** De qual recorrente nasceu. Vazio também quando ela foi removida. */
    recorrente: number | null;
    repete: boolean;
}
/** O que se repete todo mês. */
export interface Recorrente {
    id: number;
    descricao: string;
    valor: number;
    /** Em mês mais curto, vale o último dia dele. */
    dia: number;
    inicio: string;
    fim: string | null;
    forma: string | null;
    ativa: boolean;
    conta: number | null;
    fornecedor: Nome | null;
    categoria: number | null;
    centro: number | null;
    /** A conta do mês de hoje, se já nasceu. */
    deste_mes: { id: number; status: Despesa['status']; vencimento: string; valor: number } | null;
}
/** A conta de uma recorrente que ainda não nasceu. */
export interface Prevista { recorrente: number; descricao: string; fornecedor: Nome | null; categoria: number | null; centro: number | null; competencia: string; vencimento: string; valor: number }
export interface Completo extends Pacote<Despesa> { previstas: Prevista[]; recorrentes: Recorrente[]; categorias: Categoria[]; centros: Conta[] }

export interface Ficha extends ComHistorico { despesa: Despesa; criada_em: number | null; anexos: Anexo[] }
export interface FichaDaRecorrente extends ComHistorico { recorrente: Recorrente; criada_em: number | null; lancadas: Despesa[] }

/** O que o formulário de despesa nova já traz. */
export type Rascunho = Partial<Pick<Despesa, 'descricao' | 'valor' | 'conta' | 'forma' | 'categoria' | 'centro'>> & { fornecedor?: number; todoMes?: boolean };
