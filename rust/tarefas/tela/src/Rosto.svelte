<script lang="ts">
    import { quadro } from './quadro.svelte';
    import type { Valor } from './recortes.svelte';
    import Sinal from './Sinal.svelte';
    /** Uma pessoa que se liga e desliga no filtro. O nome aparece ao passar por cima. */
    let { v, ligada, apagado, alternar }: { v: Valor; ligada: boolean; apagado: boolean; alternar: () => void } = $props();
</script>

<button type="button" aria-pressed={ligada} aria-label={v.rotulo} onclick={alternar}
        class="group relative rounded-full transition-[transform,opacity] duration-150 hover:z-20 hover:-translate-y-0.5 focus-visible:z-20 {ligada ? 'z-10' : apagado ? 'opacity-45 hover:opacity-100' : ''}"
        style="box-shadow: 0 0 0 2px rgb(var(--canvas)){ligada ? ', 0 0 0 4px rgb(var(--brand))' : ''}">
    <Sinal {v} tamanho={34} />
    <span class="pointer-events-none absolute left-1/2 top-[calc(100%+8px)] z-30 -translate-x-1/2 whitespace-nowrap rounded-tile bg-ink px-2 py-1 text-[12px] font-medium opacity-0 transition-opacity delay-150 group-hover:opacity-100 group-focus-visible:opacity-100" style="color: rgb(var(--canvas))">{v.pessoa?.id === quadro.eu.id ? 'Você' : v.rotulo}{v.n === null ? '' : ` · ${v.n}`}</span>
</button>
