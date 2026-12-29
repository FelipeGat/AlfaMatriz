import type { Linha } from '../faturamento/tipos';
import type { Anexo, ComHistorico, Lancado, Nome, Pacote } from '../financeiro/tipos';

export type Tipo = 'locacao_sistema' | 'locacao_cliente' | 'avulsa' | 'direta';

export interface Receita extends Lancado {
    tipo: Tipo;
    status: 'pendente' | 'pago' | 'cancelado';
    revenda: Nome | null;
    cliente: Nome | null;
    documento: string | null;
    sistema: number | null;
    boleto: { status: string | null; url: string | null } | null;
}
/** O que o fechamento do mês ainda vai cobrar. */
export interface Prevista { revenda: Nome; competencia: string; vencimento: string; valor: number }
export interface Completo extends Pacote<Receita> { previstas: Prevista[] }

export interface Ficha extends ComHistorico {
    receita: Receita;
    criada_em: number | null;
    linha_digitavel: string | null;
    boleto_emitido_em: number | null;
    boleto_conferido_em: number | null;
    boleto_erro: string | null;
    boleto_automatico: boolean;
    linhas: Linha[];
    anexos: Anexo[];
}
export interface DaLista extends Nome { revenda: number | null; conta: number | null }
export interface Listas { revendas: DaLista[]; clientes: DaLista[]; sistemas: Nome[] }

/** O que o formulário de receita nova já traz. */
export type Rascunho = Partial<Pick<Receita, 'descricao' | 'tipo' | 'valor' | 'competencia' | 'conta' | 'forma' | 'sistema'>> & { revenda?: number; cliente?: number };
