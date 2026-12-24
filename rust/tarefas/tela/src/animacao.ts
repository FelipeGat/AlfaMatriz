import { cubicOut } from 'svelte/easing';
import { prefersReducedMotion } from 'svelte/motion';
import { crossfade } from 'svelte/transition';
import { arrasto } from './arrasto.svelte';
import { quadro } from './quadro.svelte';

const parado = () => prefersReducedMotion.current;

/** Só anda o que alguém mexeu: filtrar e agrupar respondem na hora. No arrasto, os vizinhos abrem espaço. */
export const andar = () => (parado() ? 0 : arrasto.tarefa ? 150 : quadro.mudaram.size ? 220 : 0);
const atravessar = (ms: number) => (parado() || arrasto.tarefa || !quadro.mudaram.size ? 0 : ms);

/** O card que muda de coluna atravessa a tela, em vez de sumir num lugar e aparecer noutro. */
export const [partir, chegar] = crossfade({
    duration: () => atravessar(280),
    easing: cubicOut,
    fallback: () => ({ duration: atravessar(150), css: (t) => `opacity: ${t}` }),
});
