<script lang="ts">
    import { realcar } from './texto';
    /** O texto com o que se procura marcado. */
    let { texto, termo }: { texto: string; termo: string } = $props();
</script>

{#each realcar(texto, termo) as p}{#if p.achou}<mark class="rounded-[3px] bg-brand/30 text-ink">{p.texto}</mark>{:else}{p.texto}{/if}{/each}
