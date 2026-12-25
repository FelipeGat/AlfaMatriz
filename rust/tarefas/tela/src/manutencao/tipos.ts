export interface DaTarefa { id: number; titulo: string; etapa: string; tom: 'good' | 'brand' | null; excluida: boolean }
export interface NoSistema { id: number; quantos: number }
export interface Erro {
    id: number;
    sistema: number;
    ambiente: string;
    mensagem: string;
    excecao: string | null;
    total: number;
    primeira_vez: number | null;
    ultima_vez: number | null;
    ignorado: boolean;
    regra: number | null;
    pico_em: number | null;
    /** Hoje e os seis dias anteriores, do mais antigo ao de hoje. */
    dias: number[];
    hora_mais_cheia: { total: number; em: number } | null;
    tarefa: DaTarefa | null;
}
export interface Regra { id: number; sistema: number | null; padrao: string; regex: boolean; calados: number }
export interface Erros {
    numeros: { vigiados: number; vezes_24h: number; picos: number; ignorados: number };
    sistemas: NoSistema[];
    erros: Erro[];
    cortou: boolean;
    regras: Regra[];
}
export interface Atualizacao {
    id: number;
    sistema: number;
    data: string;
    hora: string | null;
    versao: string | null;
    titulo: string | null;
    importado: boolean;
    arquivo: string | null;
    por: string | null;
    registrada_em: number | null;
    partes: string[];
    tarefas: DaTarefa[];
}
export interface Atualizacoes { sistemas: NoSistema[]; total: number; pagina: number; por: number; lista: Atualizacao[] }
export interface Programada {
    id: number;
    titulo: string;
    descricao: string | null;
    inicio: number;
    fim: number;
    sistema: number | null;
    tarefa: DaTarefa | null;
    pessoas: string[];
}
