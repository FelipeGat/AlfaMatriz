export interface Cliente { id: number | null; nome: string; fora?: 'nao_cobrado' | 'contrato' }
export interface Modulo { codigo: string; nome: string; clientes: number; valor: number }
export type Situacao = 'cobra' | 'sem_preco' | 'sem_cliente' | 'ja_fechada';
/** Um produto na conta de uma revenda. Dinheiro sempre em centavos. */
export interface Linha {
    sistema: number | null;
    nome: string;
    slug: string;
    marca: number | null;
    unidade: string | null;
    situacao: Situacao;
    /** Quantos clientes entram na conta. */
    quantos: number;
    clientes: Cliente[];
    preco: string | null;
    calculo: string | null;
    licenca: number;
    modulos: Modulo[];
    valor_modulos: number;
    valor: number;
}
export interface Cobranca {
    id: number;
    valor: number;
    status: 'pendente' | 'pago' | 'cancelado';
    vencimento: string;
    pago_em: string | null;
    criada_em: string | null;
    boleto: boolean;
}
/** O que um produto custou na cobrança e custaria agora: antes e depois. */
export interface Mudou { nome: string; clientes: [number, number]; valor: [number, number] }
export interface Revenda {
    id: number | null;
    nome: string;
    por_cliente: boolean;
    vencimento: string;
    /** Cobrada, são as linhas da cobrança. Sem cobrança, a conta de agora. */
    linhas: Linha[];
    total: number;
    cobranca: Cobranca | null;
    hoje: { total: number; mudou: Mudou[] } | null;
}
export interface Ciclo {
    marca: string;
    competencia: string;
    /** O mês de hoje. */
    atual: string;
    revendas: Revenda[];
    sem_clientes: string[];
    meses: { competencia: string; valor: number; cobrancas: number }[];
}
