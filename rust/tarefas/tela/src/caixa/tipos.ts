import type { ComHistorico, DoPeriodo } from '../financeiro/tipos';

/** Dinheiro sempre em centavos; datas como "AAAA-MM-DD". */
export interface Conta {
    id: number;
    nome: string;
    tipo: 'corrente' | 'poupanca' | 'cartao' | 'caixa';
    banco: string | null;
    agencia: string | null;
    numero: string | null;
    ativa: boolean;
    saldo: number;
    lancamentos: number;
    /** Alguém já disse quanto havia nela. */
    acertada: boolean;
}
export interface Movimento {
    id: number;
    conta: number;
    tipo: 'entrada' | 'saida' | 'transferencia' | 'ajuste';
    descricao: string;
    /** O que sai é negativo. */
    valor: number;
    /** O da conta, depois dele. */
    saldo: number;
    data: string;
    /** `nome`: o cliente, a revenda ou o fornecedor. */
    origem: { tela: 'receitas' | 'despesas'; id: number; nome: string | null } | null;
}
export interface DoCaixa extends DoPeriodo<Movimento> {
    contas: Conta[];
    /** Quanto o saldo de cada conta mudou em cada dia, desde o começo. */
    dias: { dia: string; conta: number; valor: number }[];
    adiante: { ate: string; a_receber: number; a_pagar: number; gasto_por_mes: number };
}
export interface Ficha extends ComHistorico {
    conta: Conta;
    criada_em: number | null;
    /** O que está em aberto ou ativo e aponta para ela. */
    usos: { receitas: number; despesas: number; recorrentes: number; revendas: number };
}
