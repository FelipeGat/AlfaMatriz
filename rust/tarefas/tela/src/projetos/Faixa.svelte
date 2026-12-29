<script lang="ts">
    import { CASAS, nomeCurtoDaCasa, projetos, type Casa, type Linha } from './estado.svelte';

    /** As cinco etapas lado a lado. Com `escolher`, cada uma leva às tarefas dela. */
    let { l, escolher }: { l: Linha; escolher?: (c: Casa) => void } = $props();
</script>

{#snippet miolo(c: Casa, n: number)}
    <span class="block font-display tabular text-[19px] font-semibold leading-none {n ? 'text-ink' : 'text-ink-mute'}">{n}</span>
    <span class="mt-1.5 block text-[11.5px] max-md:text-[11px] leading-[1.2] {n ? 'text-ink-dim' : 'text-ink-mute'}">{nomeCurtoDaCasa(c)}</span>
{/snippet}

<div data-faixa class="grid grid-cols-5 gap-1">
    {#each CASAS as c (c)}
        {const n = $derived(l.casas[c].length)}
        {#if escolher && n}<button type="button" onclick={() => escolher(c)} class="min-w-0 rounded-tile px-0.5 py-2.5 text-center transition hover:brightness-125" style="background: {projetos.fundo(c, n)}">{@render miolo(c, n)}</button>
        {:else}<div class="min-w-0 rounded-tile px-0.5 py-2.5 text-center" style="background: {projetos.fundo(c, n) ?? 'var(--chip)'}">{@render miolo(c, n)}</div>{/if}
    {/each}
</div>
