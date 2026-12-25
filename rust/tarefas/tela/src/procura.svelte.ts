import { pedir } from './api';
import { achadoEm, bate } from './filtros.svelte';
import { quadro } from './quadro.svelte';
import { achatar } from './texto';
import type { Encerrada, PaginaDoHistorico, Tarefa } from './tipos';

const EM_CURSO = 8;
const ENCERRADAS = 5;

/**
 * O que a pessoa digita no Quadro. Fica fora dos filtros de propósito: procurar uma tarefa
 * abre uma lista, e o quadro só muda quando ela pede (dono, 24/12/2026).
 */
class Procura {
    texto = $state('');
    aberta = $state(false);
    esperando = $state(false);
    falhou = $state(false);
    termo = $derived(this.texto.trim());
    #doServidor = $state.raw<ReadonlyMap<number, string>>(new Map());
    #historico = $state.raw<{ tarefas: Encerrada[]; total: number }>({ tarefas: [], total: 0 });
    #marcado = $state<number | null>(null);

    /** Todas as que batem, sem olhar os filtros: quem procura uma tarefa quer achá-la. */
    todas = $derived.by(() => {
        if (!this.termo) return [];
        const termo = achatar(this.termo);
        const peso = (t: Tarefa) => (termo.replace('#', '') === String(t.id) ? 0 : achatar(t.titulo).includes(termo) ? 1 : 2);
        return [...quadro.tarefas.values()]
            .filter((t) => bate(t, this.termo, this.#doServidor))
            .sort((a, b) => peso(a) - peso(b) || b.id - a.id);
    });
    emCurso = $derived(this.todas.slice(0, EM_CURSO));
    encerradas = $derived(this.termo.length < 2 ? [] : this.#historico.tarefas.slice(0, ENCERRADAS));
    totalDeEncerradas = $derived(this.termo.length < 2 ? 0 : this.#historico.total);
    lista = $derived<Tarefa[]>([...this.emCurso, ...this.encerradas]);
    /** O item que o Enter abre. Guarda o número, e não a posição: a resposta do servidor muda a ordem. */
    marcado = $derived(this.lista.some((t) => t.id === this.#marcado) ? this.#marcado : this.lista[0]?.id ?? null);

    /** A lista não mostra o resumo, como o card mostra: achado nele, precisa dizer. */
    onde(t: Tarefa): string | null {
        const termo = achatar(this.termo);
        const aVista = achatar(t.titulo).includes(termo) || termo.replace('#', '') === String(t.id);
        if (!aVista && t.resumo && achatar(t.resumo).includes(termo)) return 'no resumo';
        return achadoEm(t, this.termo, this.#doServidor);
    }

    marcar(id: number) {
        this.#marcado = id;
    }
    andar(passo: number) {
        const { lista } = this;
        if (!lista.length) return;
        const aqui = lista.findIndex((t) => t.id === this.marcado);
        this.#marcado = lista.at((aqui + passo) % lista.length)!.id;
    }
    limpar() {
        this.texto = '';
        this.aberta = false;
    }

    /** Espera a pessoa parar de digitar. Devolve como desistir. */
    perguntar(): () => void {
        const { termo } = this;
        this.#doServidor = new Map();
        this.#historico = { tarefas: [], total: 0 };
        this.#marcado = null;
        this.falhou = false;
        this.esperando = termo.length >= 2;
        if (!this.esperando) return () => {};
        const desistir = new AbortController();
        const espera = setTimeout(async () => {
            const q = encodeURIComponent(termo);
            const [achados, historico] = await Promise.allSettled([
                pedir<{ id: number; onde: string }[]>('GET', `api/busca?q=${q}`, undefined, desistir.signal),
                pedir<PaginaDoHistorico>('GET', `api/historico?busca=${q}&pagina=1`, undefined, desistir.signal),
            ]);
            if (desistir.signal.aborted) return;
            if (achados.status === 'fulfilled') this.#doServidor = new Map(achados.value.map((a) => [a.id, a.onde]));
            if (historico.status === 'fulfilled') this.#historico = historico.value;
            this.falhou = achados.status === 'rejected' || historico.status === 'rejected';
            this.esperando = false;
        }, 200);
        return () => {
            clearTimeout(espera);
            desistir.abort();
        };
    }
}

export const procura = new Procura();
