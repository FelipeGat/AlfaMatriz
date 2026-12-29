export interface Cliente { id: number; nome: string; cobra: boolean }
export interface Produto {
    sistema: number; nome: string; slug: string; marca: number | null;
    /** Quanto ela paga por cliente, em centavos. */
    preco: number | null;
    /** O preço dela é de outro tipo, feito em Produtos. */
    outro_preco: string | null;
    quantos: number; valor: number;
    /** Já entrou num fechamento deste mês. */
    fechado: boolean;
    clientes: Cliente[];
}
export interface Boleto { status: string | null; detalhe: string | null; url: string | null; linha: string | null; emitido_em: number | null; conferido_em: number | null }
export interface Cobranca {
    id: number; descricao: string; competencia: string | null; valor: number; status: 'pendente' | 'pago' | 'cancelado'; vencimento: string;
    pago_em: string | null; valor_pago: number | null; boleto: Boleto | null;
    /** Por que a última tentativa não deu certo. */
    erro: string | null;
    emitir: 'agora' | 'com_outro_dia' | null;
    /** Por que não dá para emitir, quando se esperava que desse. */
    impedimento: string | null;
}
export type Falta = 'cnpj' | 'email' | 'cep' | 'logradouro' | 'cidade' | 'uf' | 'conta';
export interface Revenda {
    id: number; nome: string; por_cliente: boolean; dia: number | null; cnpj: string | null; email: string | null; cep: string | null; logradouro: string | null;
    numero: string | null; bairro: string | null; cidade: string | null; uf: string | null; conta: number | null;
    falta: Falta[];
    proximo: { competencia: string; vencimento: string; sai_em: string; total: number } | null;
    produtos: Produto[];
    cobrancas: Cobranca[];
}
export interface Boletos { marca: string; hoje: string; configurado: boolean; revendas: Revenda[]; contas: { id: number; nome: string; ativa: boolean }[] }
