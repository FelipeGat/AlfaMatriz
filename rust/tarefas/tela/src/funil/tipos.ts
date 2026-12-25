export type Estagio = 'lead' | 'qualificacao' | 'proposta' | 'contrato' | 'implantacao' | 'cliente_ativo' | 'perdido';
export interface EstagioNaTela { chave: Estagio; rotulo: string; cor: string }
export interface Lead {
    id: number;
    nome: string;
    cpf_cnpj: string | null;
    email: string | null;
    telefone: string | null;
    revenda: number | null;
    revenda_nome: string | null;
    sistema: number | null;
    interesse: string;
    origem: string | null;
    estagio: Estagio;
    /** Desde quando está neste estágio. */
    desde: number;
    /** Em centavos. */
    valor: number | null;
    motivo_perda: string | null;
    observacoes: string | null;
    proximo_passo: string | null;
    vendedor: string | null;
    /** O cadastro que ele virou. */
    cliente: number | null;
    criado: number;
    comentarios: number;
    anexos: number;
    ultima_conversa: number | null;
}
export interface Completo {
    marca: string;
    leads: Lead[];
    revendas: { id: number; nome: string }[];
    estagios: EstagioNaTela[];
    origens: string[];
    interesses: [string, string][];
    motivos: [string, string][];
}
export interface Comentario { id: number; autor: string | null; texto: string; em: number }
export interface Anexo { id: number; nome: string; imagem: boolean; tamanho: number; autor: string | null; em: number }
export interface Historia { comentarios: Comentario[]; anexos: Anexo[] }
