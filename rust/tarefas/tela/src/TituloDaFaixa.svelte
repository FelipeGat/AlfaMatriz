<script lang="ts">
    import { filtros, type Faixa } from './filtros.svelte';
    import Selo from './Selo.svelte';
    let { faixa, quantas }: { faixa: Faixa; quantas: number } = $props();
</script>

<header class="shrink-0 sticky left-0 flex items-baseline gap-2">
    <h2 class="font-display text-[13.5px] font-semibold">{faixa.titulo}</h2>
    <span class="tabular text-[12px] text-ink-mute">{quantas}</span>
    <button type="button" title="Aplicar o filtro e ver o quadro só com estas tarefas" class="text-[12px] text-ink-mute hover:text-brand transition max-md:min-h-11"
            onclick={() => { if (filtros.raias === 'responsavel') filtros.responsavel = faixa.chave; else filtros.sistema = faixa.chave; }}>ver só estas</button>
    {#if faixa.sobrecarga}<Selo cor="warn" dica="Mais de duas tarefas em andamento ao mesmo tempo">trabalho em paralelo</Selo>{/if}
</header>
