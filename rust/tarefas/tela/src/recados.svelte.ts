import { pedir } from './api';

export interface Aviso { id: number; texto: string; erro: boolean }

let numero = 0;
export const avisos = $state<Aviso[]>([]);

export function avisar(texto: string, erro = false) {
    const id = ++numero;
    avisos.push({ id, texto, erro });
    // O erro fica até a pessoa fechar: é a frase que diz o que fazer.
    if (!erro) setTimeout(() => dispensar(id), 5000);
}
export function dispensar(id: number) {
    const i = avisos.findIndex((a) => a.id === id);
    if (i >= 0) avisos.splice(i, 1);
}
export const frase = (e: unknown) => (e instanceof Error ? e.message : 'Algo deu errado.');

/** Pede, mostra o que o servidor respondeu e diz se deu certo. */
export async function fazer(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
    try {
        const { aviso } = await pedir<{ aviso?: string }>(metodo, caminho, corpo);
        if (aviso) avisar(aviso);
        return true;
    } catch (e) {
        avisar(frase(e), true);
        return false;
    }
}
