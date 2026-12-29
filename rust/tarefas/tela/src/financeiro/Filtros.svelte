<script lang="ts">
    import type { Snippet } from 'svelte';
    import { outroMes } from '../faturamento/estado.svelte';
    import Icone from '../Icone.svelte';
    import MenuDoFiltro from '../MenuDoFiltro.svelte';
    import type { Recorte } from '../recortes.svelte';
    import { nomeDoMes, type Lista } from './lancamentos.svelte';

    /** `mais`: o que só uma das telas filtra, com a cara dos outros botões. */
    let { lista, dica, recortes, mais }: { lista: Lista; dica: string; recortes: Recorte[]; mais?: Snippet<[string]> } = $props();
    let aberto = $state('');
    let campo = $state<HTMLInputElement>();
    /** De quatro meses à frente a um ano atrás, e o que a pessoa já escolheu. */
    let meses = $derived([...new Set([lista.mes, ...Array.from({ length: 17 }, (_, i) => outroMes(lista.atual, 4 - i))])].sort().reverse());
    let parado = $derived(lista.todos || lista.porDatas);
    function trocar(v: string) {
        if (v === 'datas') lista.escolherDatas();
        else lista.trocarMes(v);
    }
    const trocarData = (qual: 'de' | 'ate', v: string) => { if (v > '2000' && v < '2100') lista.filtrar({ [qual]: v, ...(qual === 'de' ? v > lista.pedido.ate! && { ate: v } : v < lista.pedido.de! && { de: v }) }); };
    const redondo = 'shrink-0 h-9 w-9 max-md:h-11 max-md:w-11 rounded-control border border-btn-line flex items-center justify-center text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-40 disabled:pointer-events-none';
    const botao = 'h-9 max-md:h-11 px-3 max-md:px-2.5 flex items-center gap-2 rounded-control border text-[13px] font-medium whitespace-nowrap transition';
    const estado = (ligado: boolean) => (ligado ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink');
    const data = 'h-9 max-md:h-11 px-2 py-0 rounded-control border border-line bg-input text-[13px] max-md:text-[16px] max-md:flex-1 min-w-0';
</script>

<div {...{ [`data-filtros-das-${lista.modo.tela}`]: '' }} class="shrink-0 flex flex-wrap items-center gap-2">
    <div role="group" aria-label="Período" class="flex max-md:w-full flex-wrap items-center gap-1.5">
        <button type="button" onclick={() => lista.trocarMes(outroMes(lista.mes, -1))} disabled={parado} aria-label="Mês anterior" title="Mês anterior" class={redondo}><span class="h-4 w-4"><Icone nome="anterior" /></span></button>
        <select aria-label="Mês das {lista.modo.varios}" value={lista.porDatas ? 'datas' : lista.todos ? 'todos' : lista.mes} onchange={(e) => trocar(e.currentTarget.value)}
                class="h-9 max-md:h-11 w-[184px] max-md:w-auto max-md:flex-1 py-0 pl-3 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] font-medium text-ellipsis">
            <option value="todos">Todos os meses</option><option value="datas">Escolher as datas…</option>
            {#each meses as m (m)}<option value={m}>{nomeDoMes(m)}</option>{/each}
        </select>
        <button type="button" onclick={() => lista.trocarMes(outroMes(lista.mes, 1))} disabled={parado} aria-label="Mês seguinte" title="Mês seguinte" class={redondo}><span class="h-4 w-4"><Icone nome="proxima" /></span></button>
        {#if lista.porDatas}<div class="flex max-md:w-full items-center gap-1.5 text-[12.5px] text-ink-mute">
            <input type="date" aria-label="De" value={lista.pedido.de} onchange={(e) => trocarData('de', e.currentTarget.value)} class={data}>a
            <input type="date" aria-label="Até" value={lista.pedido.ate} onchange={(e) => trocarData('ate', e.currentTarget.value)} class={data}></div>{/if}
    </div>
    <label class="flex-1 min-w-[220px] max-md:min-w-full md:max-w-[300px] flex items-center gap-2 h-9 max-md:h-11 pl-3 pr-1.5 rounded-control bg-input border text-ink-faint focus-within:border-brand transition {lista.termo ? 'border-brand' : 'border-btn-line'}">
        <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
        <input type="search" bind:this={campo} value={lista.pedido.busca ?? ''} oninput={(e) => lista.filtrar({ busca: e.currentTarget.value || undefined })} aria-label={dica} placeholder={dica} autocomplete="off"
               onkeydown={(e) => { if (e.key === 'Escape' && lista.pedido.busca) { e.preventDefault(); e.stopPropagation(); lista.filtrar({ busca: undefined }); } }}
               class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[14px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
        {#if lista.pedido.busca}<button type="button" onclick={() => { lista.filtrar({ busca: undefined }); campo?.focus(); }} aria-label="Limpar a busca" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
    </label>
    <select aria-label="Situação" value={lista.situacao ?? ''} onchange={(e) => lista.filtrar({ situacao: e.currentTarget.value || undefined })} class="{botao} py-0 !pr-8 {estado(!!lista.situacao)}">
        <option value="">Situação: todas</option>{#each Object.entries(lista.situacoes) as [v, nome] (v)}<option value={v}>{nome}</option>{/each}
    </select>
    {#each recortes as r (r.chave)}
        {const escolhido = $derived(r.valores.find((v) => r.escolhidos.includes(v.valor)))}
        <div class="relative min-w-0">
            <button type="button" data-filtro={r.chave} onclick={() => (aberto = aberto === r.chave ? '' : r.chave)} aria-expanded={aberto === r.chave} class="{botao} max-w-[210px] {estado(!!escolhido)}">
                <span class="min-w-0 truncate">{escolhido?.rotulo ?? r.rotulo}</span><span class="h-2.5 w-2.5 shrink-0 text-ink-mute"><Icone nome="seta" peso={2.2} /></span></button>
            {#if aberto === r.chave}<MenuDoFiltro recortes={[r]} fechar={() => (aberto = '')} />{/if}
        </div>
    {/each}
    {@render mais?.(`${botao} max-w-[260px] ${estado(true)}`)}
    {#if lista.filtrando}<button type="button" onclick={lista.limpar} class="h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Limpar</button>{/if}
</div>
