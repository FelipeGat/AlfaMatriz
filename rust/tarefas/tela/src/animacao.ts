import { cubicOut } from 'svelte/easing';
import { prefersReducedMotion } from 'svelte/motion';
import { crossfade } from 'svelte/transition';
import { arrasto } from './arrasto.svelte';
import { quadro } from './quadro.svelte';

/** Só anda o que alguém mexeu: filtrar e agrupar respondem na hora. No arrasto, os vizinhos abrem espaço. */
export function animar(arrastando: () => boolean, mudou: () => boolean) {
    const parado = () => prefersReducedMotion.current;
    const atravessar = (ms: number) => (parado() || arrastando() || !mudou() ? 0 : ms);
    /** O card que muda de coluna atravessa a tela, em vez de sumir num lugar e aparecer noutro. */
    const [partir, chegar] = crossfade({
        duration: () => atravessar(280),
        easing: cubicOut,
        fallback: () => ({ duration: atravessar(150), css: (t) => `opacity: ${t}` }),
    });
    return { andar: () => (parado() ? 0 : arrastando() ? 150 : mudou() ? 220 : 0), partir, chegar };
}

export const { andar, partir, chegar } = animar(() => !!arrasto.tarefa, () => !!quadro.mudaram.size);
