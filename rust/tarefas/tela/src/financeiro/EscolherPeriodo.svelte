<script lang="ts">
    import { outroMes } from '../faturamento/estado.svelte';
    import Icone from '../Icone.svelte';
    import { nomeDoMes, type PorPeriodo } from './periodo.svelte';

    /** `nome`: como quem não vê a tela ouve a lista de meses. */
    let { lista, nome }: { lista: PorPeriodo<any>; nome: string } = $props();
    /** De quatro meses à frente a um ano atrás, e o que a pessoa já escolheu. */
    let meses = $derived([...new Set([lista.mes, ...Array.from({ length: 17 }, (_, i) => outroMes(lista.atual, 4 - i))])].sort().reverse());
    let parado = $derived(lista.todos || lista.porDatas);
    function trocar(v: string) {
        if (v === 'datas') lista.escolherDatas();
        else lista.trocarMes(v);
    }
    const trocarData = (qual: 'de' | 'ate', v: string) => { if (v > '2000' && v < '2100') lista.filtrar({ [qual]: v, ...(qual === 'de' ? v > lista.pedido.ate! && { ate: v } : v < lista.pedido.de! && { de: v }) }); };
    const redondo = 'shrink-0 h-9 w-9 max-md:h-11 max-md:w-11 rounded-control border border-btn-line flex items-center justify-center text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-40 disabled:pointer-events-none';
    const data = 'h-9 max-md:h-11 px-2 py-0 rounded-control border border-line bg-input text-[13px] max-md:text-[16px] max-md:flex-1 min-w-0';
</script>

<div role="group" aria-label="Período" class="flex max-md:w-full flex-wrap items-center gap-1.5">
    <button type="button" onclick={() => lista.trocarMes(outroMes(lista.mes, -1))} disabled={parado} aria-label="Mês anterior" title="Mês anterior" class={redondo}><span class="h-4 w-4"><Icone nome="anterior" /></span></button>
    <select aria-label="{nome}" value={lista.porDatas ? 'datas' : lista.todos ? 'todos' : lista.mes} onchange={(e) => trocar(e.currentTarget.value)}
            class="h-9 max-md:h-11 w-[184px] max-md:w-auto max-md:flex-1 py-0 pl-3 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] font-medium text-ellipsis">
        <option value="todos">Todos os meses</option><option value="datas">Escolher as datas…</option>
        {#each meses as m (m)}<option value={m}>{nomeDoMes(m)}</option>{/each}
    </select>
    <button type="button" onclick={() => lista.trocarMes(outroMes(lista.mes, 1))} disabled={parado} aria-label="Mês seguinte" title="Mês seguinte" class={redondo}><span class="h-4 w-4"><Icone nome="proxima" /></span></button>
    {#if lista.porDatas}<div class="flex max-md:w-full items-center gap-1.5 text-[12.5px] text-ink-mute">
        <input type="date" aria-label="De" value={lista.pedido.de} onchange={(e) => trocarData('de', e.currentTarget.value)} class={data}>a
        <input type="date" aria-label="Até" value={lista.pedido.ate} onchange={(e) => trocarData('ate', e.currentTarget.value)} class={data}></div>{/if}
</div>
