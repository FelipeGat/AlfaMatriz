import type { Compromisso } from '../tipos';

export interface Projeto {
    id: number;
    url: string | null;
    concluidas: number;
    /** Oito, da mais antiga à que termina hoje. */
    semanas: number[];
    no_ar: { data: string; versao: string | null } | null;
}
export interface Completo { hoje: string; projetos: Projeto[] }
export interface Historia {
    concluidas: { id: number; titulo: string; em: number | null; responsavel: number | null }[];
    publicadas: { id: number; data: string; versao: string | null; titulo: string | null }[];
    compromissos: Compromisso[];
    reunioes: { id: number; titulo: string; resumo: string | null; em: number | null }[];
}
