<script lang="ts">
    import Icone from '../Icone.svelte';
    import MenuDoFiltro from '../MenuDoFiltro.svelte';
    import { quadro } from '../quadro.svelte';
    import { diaIso } from '../texto';
    import { funil, TEMPERATURAS, type Temperatura } from './estado.svelte';

    let { campo = $bindable() }: { campo?: HTMLInputElement } = $props();
    let aberto = $state('');
    let revenda = $derived(funil.daRevenda.valores.find((v) => v.valor === funil.pedido.revenda));
    let ligadosNoMais = $derived(funil.outros.filter((r) => r.escolhidos.length).length);
    let periodo = $derived(funil.periodo ? funil.doPeriodo.valores.find((v) => v.valor === funil.periodo)!.rotulo : null);
    const botao = 'h-9 max-md:h-11 px-3 max-md:px-2.5 flex items-center gap-2 rounded-control border text-[13px] font-medium whitespace-nowrap transition';
    const estado = (ligado: boolean) => (ligado ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink');
    const abrir = (qual: string) => (aberto = aberto === qual ? '' : qual);
</script>

{#snippet data(rotulo: string, chave: 'periodo_de' | 'periodo_ate', valor: string)}
    <!-- O ano pela metade ("0002") chega como mudança a cada tecla: só vale data de verdade. -->
    <input type="date" aria-label={rotulo} value={valor} max={diaIso(quadro.agora)} onchange={(e) => { if (e.currentTarget.value > '2000') funil.filtrar({ [chave]: e.currentTarget.value }); }}
           class="h-9 max-md:h-11 min-w-0 max-md:flex-1 rounded-control border-line bg-input px-2.5 py-0 text-[13px] max-md:text-[16px]">
{/snippet}

<div data-filtros-do-funil class="shrink-0 flex flex-wrap items-center gap-2">
    <label class="group flex-1 min-w-[180px] max-md:min-w-full md:max-w-[300px] flex items-center gap-2 h-9 max-md:h-11 pl-3 pr-1.5 rounded-control bg-input border text-ink-faint focus-within:border-brand transition {funil.termo ? 'border-brand' : 'border-btn-line'}">
        <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
        <!-- O campo guarda o digitado, com os espaços; quem procura é `funil.termo`, sem eles. -->
        <input type="search" bind:this={campo} value={funil.pedido.busca ?? ''} oninput={(e) => funil.filtrar({ busca: e.currentTarget.value || undefined })} aria-label="Buscar leads" placeholder="Buscar lead" autocomplete="off"
               onkeydown={(e) => { if (e.key === 'Escape' && funil.pedido.busca) { e.preventDefault(); e.stopPropagation(); funil.filtrar({ busca: undefined }); } }}
               class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[14px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
        {#if funil.pedido.busca}<button type="button" onclick={() => { funil.filtrar({ busca: undefined }); campo?.focus(); }} aria-label="Limpar a busca" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
    </label>

    <div role="group" aria-label="Há quanto tempo está parado" class="flex max-md:w-full rounded-control border border-line bg-input p-[3px] gap-[2px]">
        {#each Object.entries(TEMPERATURAS) as [chave, t] (chave)}
            {const ligada = $derived(funil.temperatura === chave)}
            <button type="button" aria-pressed={ligada} title={t.dica} onclick={() => funil.filtrar({ temperatura: ligada ? undefined : chave })}
                    class="h-[28px] max-md:h-10 max-md:flex-1 px-2.5 flex items-center justify-center gap-1.5 rounded-[5px] whitespace-nowrap text-[12.5px] font-medium transition {ligada ? 'text-ink' : 'text-ink-dim hover:bg-chip hover:text-ink'}"
                    style={ligada ? `background: rgb(var(--${t.cor}) / 0.22); box-shadow: inset 0 0 0 1px rgb(var(--${t.cor}) / 0.75)` : ''}>
                <span class="h-2.5 w-2.5 rounded-[3px]" style="background: rgb(var(--{t.cor}))"></span>{t.rotulo}<span class="tabular font-normal text-ink-mute">{funil.porTemperatura[chave as Temperatura]}</span></button>
        {/each}
    </div>

    <div class="relative">
        <button type="button" data-filtro="periodo" onclick={() => abrir('periodo')} aria-expanded={aberto === 'periodo'} class="{botao} {estado(!!periodo)}">
            <span class="h-4 w-4 text-ink-mute"><Icone nome="calendario" peso={1.6} /></span>{funil.periodo === 'personalizado' ? 'Entraram entre' : periodo ?? 'Período'}<span class="h-2.5 w-2.5 text-ink-mute"><Icone nome="seta" peso={2.2} /></span></button>
        {#if aberto === 'periodo'}<MenuDoFiltro recortes={[funil.doPeriodo]} fechar={() => (aberto = '')} />{/if}
    </div>
    {#if funil.periodo === 'personalizado' && funil.faixa}
        <div class="flex items-center gap-1.5 max-md:order-last max-md:w-full text-[13px] text-ink-mute">{@render data('Entraram de', 'periodo_de', funil.faixa[0])}e{@render data('Entraram até', 'periodo_ate', funil.faixa[1])}</div>
    {/if}
    <div class="relative min-w-0">
        <button type="button" data-filtro="revenda" onclick={() => abrir('revenda')} aria-expanded={aberto === 'revenda'} class="{botao} max-w-[220px] {estado(!!revenda)}">
            <span class="min-w-0 truncate">{revenda?.rotulo ?? 'Revenda'}</span><span class="h-2.5 w-2.5 shrink-0 text-ink-mute"><Icone nome="seta" peso={2.2} /></span></button>
        {#if aberto === 'revenda'}<MenuDoFiltro recortes={[funil.daRevenda]} fechar={() => (aberto = '')} />{/if}
    </div>
    <div class="relative">
        <button type="button" data-filtro="mais" onclick={() => abrir('mais')} aria-expanded={aberto === 'mais'} class="{botao} {estado(!!ligadosNoMais)}">
            <span class="h-4 w-4 text-ink-mute"><Icone nome="funil" peso={1.6} /></span>Mais{#if ligadosNoMais}<span class="tabular text-brand-text">{ligadosNoMais}</span>{/if}</button>
        {#if aberto === 'mais'}<MenuDoFiltro recortes={funil.outros} fechar={() => (aberto = '')} />{/if}
    </div>
    {#if funil.quantos}<button type="button" onclick={funil.limpar} class="h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Limpar</button>{/if}
    <div class="ml-auto empty:hidden flex items-center gap-2">
        {#if !quadro.ligado}<span role="status" class="text-[12px] text-warn">Sem conexão. Religando…</span>{/if}
        <button type="button" onclick={() => funil.trocarTelaCheia()} aria-pressed={funil.telaCheia} aria-label="Tela cheia" title={funil.telaCheia ? 'Sair da tela cheia · Esc' : 'Ver só o funil, na tela inteira'}
                class="{funil.telaCheia ? '' : 'max-lg:hidden'} h-9 w-9 max-md:h-11 max-md:w-11 rounded-control border border-btn-line flex items-center justify-center text-ink-mute transition hover:text-brand hover:border-brand"><span class="h-4 w-4"><Icone nome={funil.telaCheia ? 'encolher' : 'expandir'} /></span></button>
    </div>
</div>
