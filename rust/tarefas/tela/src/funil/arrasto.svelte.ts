import { animar } from '../animacao';
import { rolarNaBorda } from '../rolagem';
import { funil } from './estado.svelte';
import type { Estagio, Lead } from './tipos';

/** Puxar um lead de um estágio para outro. A ordem dentro da coluna é a de chegada, e não se escolhe. */
class Arrasto {
    lead = $state.raw<Lead | null>(null);
    /** A coluna debaixo do ponteiro. */
    mirada = $state<Estagio | null>(null);
    #ponteiro = { x: 0, y: 0 };
    #animacao = 0;
    #acabou = 0;

    pegar(l: Lead) {
        // Apagar o card no mesmo instante faria o navegador desistir do arrasto.
        requestAnimationFrame(() => { this.lead = l; funil.menu = null; });
    }
    passar(e: DragEvent, estagio: Estagio) {
        if (!this.lead) return;
        e.preventDefault();
        this.mirada = estagio;
        this.#ponteiro = { x: e.clientX, y: e.clientY };
        this.#animacao ||= requestAnimationFrame(() => this.#rolar());
    }
    soltar(estagio: Estagio) {
        const { lead } = this;
        this.largar();
        if (lead) funil.mover(lead, estagio);
    }
    largar() {
        if (this.lead) this.#acabou = Date.now();
        cancelAnimationFrame(this.#animacao);
        this.#animacao = 0;
        this.lead = this.mirada = null;
    }
    /** O navegador às vezes manda um clique logo depois de soltar. */
    get acabouDeSoltar() {
        return Date.now() - this.#acabou < 300;
    }
    #rolar() {
        this.#animacao = 0;
        if (!this.lead) return;
        rolarNaBorda(this.#ponteiro.x, this.#ponteiro.y);
        this.#animacao = requestAnimationFrame(() => this.#rolar());
    }
}
export const arrasto = new Arrasto();
export const { andar, partir, chegar } = animar(() => !!arrasto.lead, () => !!funil.mudaram.size);
