import { pedir } from './api';

export interface Acao { nome: string; fazer: () => void }
export interface Aviso { id: number; texto: string; erro: boolean; acao?: Acao }

let numero = 0;
export const avisos = $state<Aviso[]>([]);

export function avisar(texto: string, erro = false, acao?: Acao) {
    // Só o último passo se desfaz: dois botões iguais na tela, e o de cima pularia o de baixo.
    if (acao) for (const a of avisos.filter((x) => x.acao)) dispensar(a.id);
    const id = ++numero;
    avisos.push({ id, texto, erro, acao });
    // O erro fica até a pessoa fechar: é a frase que diz o que fazer.
    if (!erro) setTimeout(() => dispensar(id), acao ? 10000 : 5000);
}
export function dispensar(id: number) {
    const i = avisos.findIndex((a) => a.id === id);
    if (i >= 0) avisos.splice(i, 1);
}
/** Tira os de sucesso, que tapariam o que a pessoa foi fazer agora. Os de erro ficam. */
export const limparRecados = () => avisos.filter((a) => !a.erro).forEach((a) => dispensar(a.id));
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
