<script lang="ts">
    import type { Ficha } from './ficha.svelte';
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import Titulo from './Titulo.svelte';
    import { ui } from './ui.svelte';

    // As subtarefas e o que o GitHub trouxe.
    let { ficha }: { ficha: Ficha } = $props();
    let filhas = $derived(ficha.d?.subtarefas ?? []);
    let fechada = (etapa: (typeof filhas)[number]['etapa']) => quadro.etapa(etapa).encerrada;
    let feitas = $derived(filhas.filter((f) => fechada(f.etapa)).length);
    let referencias = $derived((ficha.d?.referencias ?? []).toSorted((a, b) => Number(b.pr) - Number(a.pr)));
    let todas = $state(false);
    const ESTADOS: Record<string, string> = { mesclado: 'good', aberto: 'brand-text' };
</script>

{#if filhas.length}
    <section>
        <Titulo icone="subtarefa" dica="A subtarefa é tarefa inteira: vai para a fila de triagem com etapa, responsável e anexos próprios. Esta aqui só encerra depois que todas forem concluídas ou canceladas.">
            Subtarefas{#snippet ao_lado()}<span class="tabular text-[11px]" style="color: rgb(var(--{feitas === filhas.length ? 'good' : 'ink-mute'}))">{feitas}/{filhas.length}</span>{/snippet}</Titulo>
        <ul class="mt-2 space-y-1">
            {#each filhas as f (f.id)}
                <li><button type="button" onclick={() => ui.abrir(f.id)} class="group w-full flex items-center gap-2 rounded-control px-1 py-1 max-md:min-h-11 text-left hover:bg-chip transition">
                    <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{quadro.etapa(f.etapa).cor}))"></span>
                    <span class="shrink-0 font-mono text-[11px] text-ink-mute group-hover:text-brand">#{f.id}</span>
                    <span class="min-w-0 flex-1 truncate text-[12.5px] {fechada(f.etapa) ? 'text-ink-mute line-through' : ''}" title={f.titulo}>{f.titulo}</span>
                    <span class="shrink-0 text-[11.5px] text-ink-mute">{quadro.etapa(f.etapa).rotulo}</span></button></li>
            {/each}
        </ul>
        {#if !ficha.encerrada && feitas < filhas.length}
            {const n = $derived(filhas.length - feitas)}
            <p class="mt-1.5 px-1 text-[11.5px] leading-[1.45] text-warn">{n === 1 ? 'Falta encerrar 1 subtarefa' : `Faltam encerrar ${n} subtarefas`} antes desta.</p>
        {/if}
    </section>
{/if}
{#if referencias.length}
    <section>
        <Titulo icone="codigo">Código{#snippet ao_lado()}<span class="tabular text-[11px] text-ink-mute">{referencias.length}</span>{/snippet}</Titulo>
        <ul class="mt-2 space-y-1">
            {#each todas ? referencias : referencias.slice(0, 5) as r, i (i)}
                <li class="flex items-center gap-2 rounded-control px-1 py-1 hover:bg-chip transition">
                    {#if r.url}<a href={r.url} target="_blank" rel="noopener noreferrer" class="shrink-0 font-mono text-[11px] text-brand-text underline hover:text-brand">{r.nome}</a>
                    {:else}<span class="shrink-0 font-mono text-[11px] text-ink-mute">{r.nome}</span>{/if}
                    <span class="min-w-0 flex-1 truncate text-[12.5px]" title={[r.titulo, r.autor, r.branch].filter(Boolean).join(' · ')}>{r.titulo}</span>
                    {#if r.pr && r.estado}<span class="shrink-0 text-[11.5px]" style="color: rgb(var(--{ESTADOS[r.estado.toLowerCase()] ?? 'ink-mute'}))">{r.estado}</span>
                    {:else if r.autor}<span class="shrink-0 max-w-[30%] truncate text-[11.5px] text-ink-faint">{r.autor}</span>{/if}
                </li>
            {/each}
        </ul>
        {#if referencias.length > 5}
            <button type="button" onclick={() => (todas = !todas)} class="mt-1.5 max-md:min-h-11 inline-flex items-center gap-1.5 px-1 text-[12px] font-medium text-ink-dim transition hover:text-ink">
                <span class="h-3 w-3 transition {todas ? 'rotate-180' : ''}"><Icone nome="seta" /></span>{todas ? 'Mostrar menos' : `Ver mais ${referencias.length - 5}`}</button>
        {/if}
    </section>
{/if}
