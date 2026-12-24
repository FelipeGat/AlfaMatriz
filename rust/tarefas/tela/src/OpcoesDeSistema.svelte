<script lang="ts">
    import { NATUREZAS } from './texto';
    import type { Sistema } from './tipos';
    let { sistemas }: { sistemas: Sistema[] } = $props();
    let grupos = $derived([...Map.groupBy(sistemas, (s) => s.natureza)]);
</script>

{#snippet opcoes(lista: Sistema[])}{#each lista as s (s.id)}<option value={String(s.id)}>{s.nome}</option>{/each}{/snippet}
{#if grupos.length > 1}
    {#each grupos as [natureza, lista] (natureza)}<optgroup label={NATUREZAS[natureza] ?? natureza}>{@render opcoes(lista)}</optgroup>{/each}
{:else}{@render opcoes(sistemas)}{/if}
