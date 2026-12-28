import { movimento } from './movimento.svelte';
import { quadro } from './quadro.svelte';
import { destinos } from './regras';
import { rolarNaBorda } from './rolagem';
import type { Etapa, Tarefa } from './tipos';

/** Onde o card vai cair: antes de outro, ou no fim (`null`). */
interface Vao { faixa: string; etapa: Etapa; antes: number | null }

class Arrasto {
    tarefa = $state.raw<Tarefa | null>(null);
    vao = $state.raw<Vao | null>(null);
    /** A coluna debaixo do ponteiro. */
    mirada = $state.raw<{ faixa: string; etapa: Etapa } | null>(null);
    altura = 0;
    #faixa = '';
    #aceitas: Etapa[] = [];
    #ponteiro: { x: number; y: number } | null = null;
    #quadroDeAnimacao = 0;
    #acabou = 0;

    pegar(t: Tarefa, faixa: string, cards: Tarefa[], el: HTMLElement) {
        this.altura = el.offsetHeight;
        this.#faixa = faixa;
        this.#aceitas = destinos(t);
        // Esconder o card no mesmo instante faria o navegador desistir do arrasto.
        requestAnimationFrame(() => {
            this.tarefa = t;
            // Só quem tria decide a ordem. Para os outros, o card cai no topo e nenhum vão promete outra coisa.
            if (quadro.eu.triar) {
                const i = cards.findIndex((c) => c.id === t.id);
                this.vao = { faixa, etapa: t.etapa, antes: cards[i + 1]?.id ?? null };
            }
        });
    }

    aceita(faixa: string, etapa: Etapa): boolean {
        return !this.tarefa || (faixa === this.#faixa && (etapa === this.tarefa.etapa || this.#aceitas.includes(etapa)));
    }

    /**
     * O ponteiro está em cima de uma coluna. Vale também para a entrada em cada elemento: o vão que abre muda o que
     * está sob o ponteiro, e sem aceitar ali o navegador recusa quem solta naquele instante.
     */
    passar(e: DragEvent, faixa: string, etapa: Etapa, cards: Tarefa[]) {
        const t = this.tarefa;
        if (!t || !this.aceita(faixa, etapa)) return;
        e.preventDefault();
        this.mirada = { faixa, etapa };
        this.#ponteiro = { x: e.clientX, y: e.clientY };
        this.#quadroDeAnimacao ||= requestAnimationFrame(() => this.#rolar());
        if (!quadro.eu.triar) return;

        const alvo = (e.target as Element).closest<HTMLElement>('[data-linha]');
        const id = Number(alvo?.dataset.linha);
        if (!alvo || !id) {
            // No vazio da coluna, o card cai no topo; se já há um vão aqui, ele fica onde está.
            if (!alvo && this.vao?.etapa !== etapa) this.#abrir({ faixa, etapa, antes: cards.find((c) => c.id !== t.id)?.id ?? null });
            return;
        }
        const r = alvo.getBoundingClientRect();
        const outros = cards.filter((c) => c.id !== t.id);
        const depois = outros[outros.findIndex((c) => c.id === id) + 1]?.id ?? null;
        this.#abrir({ faixa, etapa, antes: e.clientY < r.top + r.height / 2 ? id : depois });
    }

    #abrir(v: Vao) {
        if (this.vao?.antes !== v.antes || this.vao.etapa !== v.etapa) this.vao = v;
    }

    sairDe(faixa: string, etapa: Etapa) {
        if (this.mirada?.etapa === etapa && this.mirada.faixa === faixa) this.mirada = null;
    }

    soltar(faixa: string, etapa: Etapa, cards: Tarefa[]) {
        const { tarefa: t, vao } = this;
        const pode = this.aceita(faixa, etapa);
        this.largar();
        if (!t || !pode) return;
        let ordem: number[] = [];
        if (vao?.etapa === etapa) {
            ordem = cards.map((c) => c.id).filter((id) => id !== t.id);
            ordem.splice(vao.antes === null ? ordem.length : ordem.indexOf(vao.antes), 0, t.id);
        }
        if (etapa !== t.etapa) movimento.pedir(t, etapa, ordem);
        else if (ordem.length && ordem.some((id, i) => cards[i]?.id !== id)) movimento.ordenar(t.id, etapa, ordem);
    }

    largar() {
        if (this.tarefa) this.#acabou = Date.now();
        cancelAnimationFrame(this.#quadroDeAnimacao);
        this.#quadroDeAnimacao = 0;
        this.tarefa = this.vao = this.mirada = this.#ponteiro = null;
    }

    /** O navegador às vezes manda um clique logo depois de soltar. */
    get acabouDeSoltar() {
        return Date.now() - this.#acabou < 300;
    }

    #rolar() {
        this.#quadroDeAnimacao = 0;
        if (!this.tarefa || !this.#ponteiro) return;
        rolarNaBorda(this.#ponteiro.x, this.#ponteiro.y);
        this.#quadroDeAnimacao = requestAnimationFrame(() => this.#rolar());
    }
}

export const arrasto = new Arrasto();
