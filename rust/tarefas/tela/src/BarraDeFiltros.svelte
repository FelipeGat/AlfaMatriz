<script lang="ts">
    import { filtros, SITUACOES, type Raias } from './filtros.svelte';
    import Icone from './Icone.svelte';
    import OpcoesDeSistema from './OpcoesDeSistema.svelte';
    import { quadro } from './quadro.svelte';
    import { PRIORIDADES, TIPOS } from './texto';
    import type { Prioridade } from './tipos';
    import { ui } from './ui.svelte';

    let { campoDeBusca = $bindable() }: { campoDeBusca?: HTMLInputElement } = $props();

    let prioridadesAbertas = $state(false);
    let menu = $state<HTMLDivElement>();

    // Só quem tem tarefa no quadro: escolher outra pessoa devolveria sempre o vazio.
    let responsaveis = $derived.by(() => {
        if (ui.aba !== 'quadro') return [...quadro.pessoas.values()];
        const ids = new Set([...quadro.tarefas.values()].map((t) => t.responsavel));
        return [...quadro.pessoas.values()].filter((p) => ids.has(p.id) || String(p.id) === filtros.responsavel);
    });
    let escolhidas = $derived(
        (Object.keys(PRIORIDADES) as Prioridade[]).filter((p) => filtros.prioridades.includes(p)).map((p) => PRIORIDADES[p].rotulo).join(', '),
    );
    const RAIAS: [Raias, string][] = [['nenhuma', 'Nenhuma'], ['responsavel', 'Responsável'], ['sistema', 'Sistema']];
    const campo = 'h-[34px] max-md:h-11 py-0 text-[13px] max-md:text-[16px] rounded-control bg-input border-line text-ink-dim max-md:w-full';
</script>

<svelte:window
    onclick={(e) => { if (prioridadesAbertas && !menu?.contains(e.target as Node)) prioridadesAbertas = false; }}
    onkeydown={(e) => { if (e.key === 'Escape' && prioridadesAbertas) { e.preventDefault(); prioridadesAbertas = false; } }} />

<div data-barra-de-filtros data-aberta={ui.filtros ? '' : null} class="shrink-0">
<div class="flex flex-wrap items-center gap-2">
    <label class="flex items-center gap-2 h-[34px] max-md:h-11 flex-1 min-w-[180px] md:max-w-[380px] px-3 rounded-control bg-input border border-line
                  text-ink-faint focus-within:border-brand transition">
        <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
        <input type="search" bind:this={campoDeBusca} bind:value={filtros.busca} aria-label="Buscar tarefas"
               placeholder="Buscar por texto ou número…"
               class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[13px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0">
    </label>

    <button type="button" onclick={() => (ui.filtros = !ui.filtros)} aria-expanded={ui.filtros}
            class="h-[34px] max-md:h-11 px-3 rounded-control border flex items-center gap-1.5 text-[12.5px] font-semibold transition hover:text-brand hover:border-brand
                   {ui.filtros || filtros.quantos ? 'border-brand text-brand-text' : 'border-btn-line text-ink-dim'}">
        <span class="h-3.5 w-3.5"><Icone nome="funil" /></span>Filtros
        {#if filtros.quantos}<span class="tabular text-[11px]">{filtros.quantos}</span>{/if}
    </button>

    {#if filtros.quantos}
        <button type="button" onclick={() => filtros.limpar()}
                class="h-[34px] max-md:h-11 px-2 text-[12.5px] text-ink-mute hover:text-brand transition">Limpar</button>
    {/if}

    {#if ui.aba !== 'historico'}
    <div class="md:ml-auto flex items-center gap-2 max-md:w-full" role="group" aria-label="Raias">
        <span class="text-[12.5px] text-ink-mute">Raias</span>
        <div class="inline-flex items-center gap-1 rounded-control border border-line bg-surface p-1 max-md:flex-1">
            {#each RAIAS as [modo, rotulo] (modo)}
                <button type="button" onclick={() => (filtros.raias = modo)} aria-pressed={filtros.raias === modo}
                        class="h-[26px] max-md:h-9 max-md:flex-1 rounded-[5px] px-3 text-[12.5px] font-semibold whitespace-nowrap transition
                               {filtros.raias === modo ? 'bg-nav-active text-brand-text' : 'text-ink-mute hover:text-ink hover:bg-chip'}">{rotulo}</button>
            {/each}
        </div>
    </div>
    {/if}

    {#if ui.filtros}
        <div class="basis-full flex flex-wrap items-center gap-2">
            <select bind:value={filtros.sistema} aria-label="Sistema" class={campo}>
                <option value="">Todos os sistemas</option>
                <option value="sem">Nenhum sistema</option>
                <OpcoesDeSistema sistemas={[...quadro.sistemas.values()]} />
            </select>
            <select bind:value={filtros.responsavel} aria-label="Responsável" class={campo}>
                <option value="">Todos os responsáveis</option>
                <option value="sem">Nenhum responsável</option>
                {#each responsaveis as p (p.id)}<option value={String(p.id)}>{p.nome}</option>{/each}
            </select>
            <select bind:value={filtros.tipo} aria-label="Tipo" class={campo}>
                <option value="">Todos os tipos</option>
                {#each Object.entries(TIPOS) as [chave, rotulo] (chave)}<option value={chave}>{rotulo}</option>{/each}
            </select>
            <div class="relative max-md:w-full" bind:this={menu}>
                <button type="button" onclick={() => (prioridadesAbertas = !prioridadesAbertas)} aria-expanded={prioridadesAbertas}
                        class="h-[34px] max-md:h-11 px-3 w-[220px] max-md:w-full rounded-control bg-input border flex items-center gap-2 text-[13px] text-ink-dim
                               {prioridadesAbertas ? 'border-brand' : 'border-line'}">
                    <span class="flex-1 min-w-0 truncate text-left">{escolhidas || 'Todas as prioridades'}</span>
                    <span class="h-[11px] w-[11px] shrink-0"><Icone nome="seta" peso={2} /></span>
                </button>
                {#if prioridadesAbertas}
                    <div class="absolute left-0 top-full z-30 mt-1 w-full rounded-control border border-line bg-panel p-1.5 shadow-xl">
                        {#each Object.entries(PRIORIDADES) as [chave, { rotulo }] (chave)}
                            <label class="flex items-center gap-2.5 h-[30px] max-md:h-11 px-2 rounded-tile cursor-pointer hover:bg-chip">
                                <input type="checkbox" value={chave} bind:group={filtros.prioridades}
                                       class="h-4 w-4 rounded border-btn-line text-brand focus:ring-brand">
                                <span class="text-[13px] text-ink-dim">{rotulo}</span>
                            </label>
                        {/each}
                    </div>
                {/if}
            </div>
            {#if ui.aba === 'quadro'}
                <select bind:value={filtros.situacao} aria-label="Situação" class={campo}>
                    <option value="">Qualquer situação</option>
                    {#each Object.entries(SITUACOES) as [chave, rotulo] (chave)}<option value={chave}>{rotulo}</option>{/each}
                </select>
            {:else if ui.aba === 'arquivadas'}
                <select bind:value={filtros.motivo} aria-label="Motivo" class={campo}>
                    <option value="">Qualquer motivo</option>
                    {#each quadro.motivosDoArquivo as [chave, rotulo] (chave)}<option value={chave}>{rotulo}</option>{/each}
                </select>
            {:else if ui.aba === 'historico'}
                <select bind:value={filtros.desfecho} aria-label="Desfecho" class={campo}>
                    <option value="">Todos os desfechos</option><option value="concluida">Concluída</option><option value="cancelada">Cancelada</option>
                </select>
            {/if}
        </div>
    {/if}
</div>
</div>
