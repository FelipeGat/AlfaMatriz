import { pedir } from './api';
import { fazer, frase } from './recados.svelte';
import { quadro } from './quadro.svelte';
import type { Detalhe, Tarefa } from './tipos';

/** A tarefa aberta no painel: o que o card não traz, e como gravar. */
export class Ficha {
    d = $state.raw<Detalhe>();
    erro = $state('');
    #pedido: AbortController | undefined;

    constructor(readonly id: number) {}

    t = $derived.by((): Tarefa | undefined => quadro.tarefas.get(this.id) ?? this.d?.tarefa ?? undefined);
    encerrada = $derived(!!this.t && quadro.etapa(this.t.etapa).encerrada);
    /** Dá para mexer nesta tarefa agora? */
    edita = $derived(quadro.eu.editar && !!this.t && !this.encerrada);

    async ler() {
        this.#pedido?.abort();
        const { signal } = (this.#pedido = new AbortController());
        try {
            this.d = await pedir<Detalhe>('GET', `api/tarefas/${this.id}`, undefined, signal);
            this.erro = '';
        } catch (e) {
            if (!signal.aborted) this.erro = frase(e);
        }
    }
    parar() {
        this.#pedido?.abort();
    }

    async fazer(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, caminho, corpo);
        await this.ler();
        return deu;
    }
    /** Grava só o que mudou. */
    salvar(campos: Record<string, unknown>) {
        return this.fazer('PUT', `api/tarefas/${this.id}`, campos);
    }
}
