export type Licenca = 'suspensa' | 'vencida' | 'vencendo' | 'pendente' | 'ativa' | 'sem_licenca';
export interface Uso {
    sistema: number;
    ativo: boolean;
    licenca: Licenca;
    plano: string | null;
    inicio: string | null;
    fim: string | null;
    /** Em centavos, como todo dinheiro aqui. */
    valor: number | null;
    /** Há licença do outro lado: só assim dá para renovar ou suspender. */
    tem_licenca: boolean;
    desde: string | null;
    saiu: string | null;
    modulos: number;
    medido: number | null;
}
export interface Cliente {
    id: number;
    nome: string;
    razao_social: string | null;
    fantasia: string | null;
    documento: string | null;
    pessoa_fisica: boolean;
    ativo: boolean;
    revenda: number | null;
    /** Vazio quando a revenda foi removida. */
    revenda_nome: string | null;
    cidade: string | null;
    uf: string | null;
    contrato: boolean;
    valor: number | null;
    vence_dia: number | null;
    email: string | null;
    telefone: string | null;
    sistemas: Uso[];
    pagamento: 'sem_cobranca' | 'em_dia' | 'atrasado';
    dias_de_atraso: number;
}
export interface Revenda {
    id: number;
    nome: string;
    cnpj: string | null;
    contato: string | null;
    email: string | null;
    telefone: string | null;
    ativo: boolean;
    desde: string | null;
    clientes: number;
    inativos: number;
    mensal: number;
    mensal_antes: number;
    sistemas: number[];
    em_atraso: number;
    provisionada: boolean;
}
export interface Produto { id: number; unidade: string | null; licencas: boolean; cria_cliente: boolean; pede_admin: boolean }
export interface Opcao { id: number; nome: string }
export interface Completo {
    marca: string;
    revendas: Revenda[];
    clientes: Cliente[];
    escolhiveis: Opcao[];
    produtos: Produto[];
    provisionador: Opcao | null;
    base: number;
    mensal: number;
}
export interface Email { email: string; principal: boolean; financeiro: boolean }
export interface Telefone { telefone: string; principal: boolean }
export interface Modulo { nome: string; sistema: number; estado: string; valor: number | null; fim: string | null }
export interface Ficha {
    desde: string | null;
    cep: string | null;
    logradouro: string | null;
    numero: string | null;
    complemento: string | null;
    bairro: string | null;
    inscricao_estadual: string | null;
    inscricao_municipal: string | null;
    nota_fiscal: boolean;
    boleto: boolean;
    observacoes: string | null;
    emails: Email[];
    telefones: Telefone[];
    modulos: Modulo[];
    cobrancas: number;
    em_aberto: number;
    valor_em_aberto: number;
}
