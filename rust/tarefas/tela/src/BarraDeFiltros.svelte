<script lang="ts">
    import LinhaDeFiltros from './LinhaDeFiltros.svelte';
    import { filtros } from './filtros.svelte';
    import Icone from './Icone.svelte';
    import ListaDaBusca from './ListaDaBusca.svelte';
    import { procura } from './procura.svelte';
    import { ui } from './ui.svelte';

    let { campoDeBusca = $bindable() }: { campoDeBusca?: HTMLInputElement } = $props();

    // No Quadro, digitar abre a lista. Nas outras duas abas a tela já é uma lista: digitar a recorta.
    let noQuadro = $derived(ui.aba === 'quadro');
    let digitado = $derived(noQuadro ? procura.texto : filtros.busca);
    let listando = $derived(noQuadro && procura.aberta && !!procura.termo);
    function digitar(v: string) {
        if (!noQuadro) return void (filtros.busca = v);
        procura.texto = v;
        procura.aberta = true;
    }

    let busca: HTMLDivElement;

    function abrir(id: number) {
        procura.aberta = false;
        ui.abrir(id);
    }
    function apagar() {
        if (noQuadro) procura.limpar();
        else filtros.busca = '';
        campoDeBusca?.focus();
    }
    function teclar(e: KeyboardEvent) {
        if (!noQuadro || e.isComposing) return;
        if (e.key === 'Escape' && procura.texto) procura.limpar();
        else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            if (procura.aberta) procura.andar(e.key === 'ArrowDown' ? 1 : -1);
            else procura.aberta = !!procura.termo;
        } else if (e.key === 'Enter' && procura.aberta && procura.marcado !== null) abrir(procura.marcado);
        else return;
        e.preventDefault();
    }
</script>

<svelte:window onpointerdown={(e) => {
    if (procura.aberta && !busca?.contains(e.target as Node)) procura.aberta = false;
}} />

<div data-busca-e-filtros class="shrink-0 relative flex flex-wrap items-center gap-2">
    <div bind:this={busca} class="md:relative flex-1 min-w-[calc(100%-7.5rem)] md:min-w-[220px] md:max-w-[320px]"
         onfocusout={(e) => { if (e.relatedTarget && !busca.contains(e.relatedTarget as Node)) procura.aberta = false; }}>
        <label class="group flex items-center gap-2 h-9 max-md:h-11 pl-3 pr-1.5 rounded-control bg-input border text-ink-faint focus-within:border-brand transition {digitado ? 'border-brand' : 'border-btn-line'}">
            <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
            <input type="search" bind:this={campoDeBusca} bind:value={() => digitado, digitar} onkeydown={teclar} onclick={() => { if (noQuadro && procura.termo) procura.aberta = true; }}
                   aria-label="Buscar tarefas" placeholder={noQuadro ? 'Buscar tarefa' : 'Buscar nesta lista'} autocomplete="off"
                   role={noQuadro ? 'combobox' : undefined} aria-expanded={noQuadro ? listando : undefined} aria-controls={listando ? 'resultados-da-busca' : undefined}
                   aria-autocomplete={noQuadro ? 'list' : undefined} aria-activedescendant={listando && procura.marcado !== null ? `achado-${procura.marcado}` : undefined}
                   class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[14px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
            {#if digitado}
                <button type="button" onclick={apagar} aria-label="Limpar a busca" title="Limpar a busca"
                        class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>
            {:else}
                <kbd class="max-md:hidden group-focus-within:hidden shrink-0 mr-1 px-1.5 rounded-badge border border-line font-mono text-[11px] text-ink-mute" title="A tecla / vem direto para cá">/</kbd>
            {/if}
        </label>
        {#if listando}<ListaDaBusca {abrir} />{/if}
    </div>

    <LinhaDeFiltros />
    {#if noQuadro && filtros.termo}
        <span class="h-9 max-md:h-11 flex items-center gap-2 pl-3 rounded-control border border-brand bg-nav-active text-[13px] font-semibold text-ink">“{filtros.termo}”<button type="button" data-tirar-filtro="busca" onclick={() => (filtros.busca = '')} aria-label="Tirar a busca" class="h-full w-8 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3.5 w-3.5"><Icone nome="fechar" peso={1.9} /></span></button></span>
    {/if}
</div>
