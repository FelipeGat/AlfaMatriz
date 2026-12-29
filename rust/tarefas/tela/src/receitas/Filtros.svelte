<script lang="ts">
    import { outroMes } from '../faturamento/estado.svelte';
    import Icone from '../Icone.svelte';
    import MenuDoFiltro from '../MenuDoFiltro.svelte';
    import type { Recorte } from '../recortes.svelte';
    import { nomeDoMes, receitas, SITUACOES, type Situacao } from './estado.svelte';

    let aberto = $state('');
    let campo = $state<HTMLInputElement>();
    /** De quatro meses à frente a um ano atrás, e o que a pessoa já escolheu. */
    let meses = $derived([...new Set([receitas.mes, ...Array.from({ length: 17 }, (_, i) => outroMes(receitas.atual, 4 - i))])].sort().reverse());
    function trocar(v: string) {
        if (v === 'datas') receitas.escolherDatas();
        else receitas.trocarMes(v);
    }
    const trocarData = (qual: 'de' | 'ate', v: string) => { if (v > '2000' && v < '2100') receitas.filtrar({ [qual]: v, ...(qual === 'de' ? v > receitas.pedido.ate! && { ate: v } : v < receitas.pedido.de! && { de: v }) }); };
    const redondo = 'shrink-0 h-9 w-9 max-md:h-11 max-md:w-11 rounded-control border border-btn-line flex items-center justify-center text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-40 disabled:pointer-events-none';
    const botao = 'h-9 max-md:h-11 px-3 max-md:px-2.5 flex items-center gap-2 rounded-control border text-[13px] font-medium whitespace-nowrap transition';
    const estado = (ligado: boolean) => (ligado ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink');
    const data = 'h-9 max-md:h-11 px-2 py-0 rounded-control border border-line bg-input text-[13px] max-md:text-[16px] max-md:flex-1 min-w-0';
    const dica = 'Buscar cliente, descrição ou valor';
</script>

{#snippet lista(r: Recorte)}
    {const escolhido = $derived(r.valores.find((v) => r.escolhidos.includes(v.valor)))}
    <div class="relative min-w-0">
        <button type="button" data-filtro={r.chave} onclick={() => (aberto = aberto === r.chave ? '' : r.chave)} aria-expanded={aberto === r.chave} class="{botao} max-w-[210px] {estado(!!escolhido)}">
            <span class="min-w-0 truncate">{escolhido?.rotulo ?? r.rotulo}</span><span class="h-2.5 w-2.5 shrink-0 text-ink-mute"><Icone nome="seta" peso={2.2} /></span></button>
        {#if aberto === r.chave}<MenuDoFiltro recortes={[r]} fechar={() => (aberto = '')} />{/if}
    </div>
{/snippet}

<div data-filtros-das-receitas class="shrink-0 flex flex-wrap items-center gap-2">
    <div role="group" aria-label="Período" class="flex max-md:w-full flex-wrap items-center gap-1.5">
        <button type="button" onclick={() => receitas.trocarMes(outroMes(receitas.mes, -1))} disabled={receitas.todos || receitas.porDatas} aria-label="Mês anterior" title="Mês anterior" class={redondo}><span class="h-4 w-4"><Icone nome="anterior" /></span></button>
        <select aria-label="Mês das receitas" value={receitas.porDatas ? 'datas' : receitas.todos ? 'todos' : receitas.mes} onchange={(e) => trocar(e.currentTarget.value)}
                class="h-9 max-md:h-11 w-[184px] max-md:w-auto max-md:flex-1 py-0 pl-3 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] font-medium text-ellipsis">
            <option value="todos">Todos os meses</option><option value="datas">Escolher as datas…</option>
            {#each meses as m (m)}<option value={m}>{nomeDoMes(m)}</option>{/each}
        </select>
        <button type="button" onclick={() => receitas.trocarMes(outroMes(receitas.mes, 1))} disabled={receitas.todos || receitas.porDatas} aria-label="Mês seguinte" title="Mês seguinte" class={redondo}><span class="h-4 w-4"><Icone nome="proxima" /></span></button>
        {#if receitas.porDatas}<div class="flex max-md:w-full items-center gap-1.5 text-[12.5px] text-ink-mute">
            <input type="date" aria-label="De" value={receitas.pedido.de} onchange={(e) => trocarData('de', e.currentTarget.value)} class={data}>a
            <input type="date" aria-label="Até" value={receitas.pedido.ate} onchange={(e) => trocarData('ate', e.currentTarget.value)} class={data}></div>{/if}
    </div>
    <label class="flex-1 min-w-[220px] max-md:min-w-full md:max-w-[300px] flex items-center gap-2 h-9 max-md:h-11 pl-3 pr-1.5 rounded-control bg-input border text-ink-faint focus-within:border-brand transition {receitas.termo ? 'border-brand' : 'border-btn-line'}">
        <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
        <input type="search" bind:this={campo} value={receitas.pedido.busca ?? ''} oninput={(e) => receitas.filtrar({ busca: e.currentTarget.value || undefined })} aria-label={dica} placeholder={dica} autocomplete="off"
               onkeydown={(e) => { if (e.key === 'Escape' && receitas.pedido.busca) { e.preventDefault(); e.stopPropagation(); receitas.filtrar({ busca: undefined }); } }}
               class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[14px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
        {#if receitas.pedido.busca}<button type="button" onclick={() => { receitas.filtrar({ busca: undefined }); campo?.focus(); }} aria-label="Limpar a busca" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
    </label>
    <select aria-label="Situação" value={receitas.situacao ?? ''} onchange={(e) => receitas.filtrar({ situacao: (e.currentTarget.value as Situacao) || undefined })} class="{botao} py-0 !pr-8 {estado(!!receitas.situacao)}">
        <option value="">Situação: todas</option>{#each Object.entries(SITUACOES) as [v, nome] (v)}<option value={v}>{nome}</option>{/each}
    </select>
    {@render lista(receitas.daRevenda)}
    {@render lista(receitas.doTipo)}
    {#if receitas.clienteEscolhido}<button type="button" onclick={() => receitas.filtrar({ cliente: undefined })} title="Tirar o filtro de cliente" class="{botao} max-w-[260px] {estado(true)}"><span class="min-w-0 truncate">{receitas.clienteEscolhido}</span><span class="h-3 w-3 shrink-0 text-ink-mute"><Icone nome="fechar" peso={2} /></span></button>{/if}
    {#if receitas.filtrando}<button type="button" onclick={receitas.limpar} class="h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Limpar</button>{/if}
</div>
