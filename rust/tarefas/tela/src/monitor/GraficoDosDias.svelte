<script lang="ts">
    import { somarDias } from '../dias';
    import { diaEMes } from '../texto';
    import { inteiro } from './formato';
    import type { Total } from './tipos';

    let { serie, ate }: { serie: ({ dia: string } & Total)[]; ate: string } = $props();

    const [ALTURA, TOPO, BASE] = [220, 10, 26];
    let largura = $state(720);
    let em = $state<number | null>(null);
    // O monitor não manda o dia sem acesso. Ele fica no lugar dele, vazio: sem isso o feriado encostaria no dia seguinte.
    let dias = $derived.by(() => {
        const veio = new Map(serie.map((d) => [d.dia, d]));
        return Array.from({ length: 30 }, (_, i) => { const dia = somarDias(ate, i - 29); return { dia, veio: veio.has(dia), lib: veio.get(dia)?.liberados ?? 0, neg: veio.get(dia)?.negados ?? 0 }; });
    });
    let maior = $derived(Math.max(...dias.map((d) => d.lib + d.neg), 1) * 1.08);
    let passo = $derived(largura / 30);
    let grossura = $derived(Math.max(2, passo * 0.64));
    let alto = $derived((v: number) => (v ? Math.max(1.5, (v / maior) * (ALTURA - TOPO - BASE)) : 0));
    let olhado = $derived(em === null ? null : dias[em]!);
    let cada = $derived(passo < 18 ? 7 : 4);

    function apontar(e: PointerEvent) {
        em = Math.max(0, Math.min(29, Math.floor((e.clientX - (e.currentTarget as Element).getBoundingClientRect().left) / passo)));
    }
</script>

<div class="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[12px] text-ink-dim">
    <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-badge" style="background: rgb(var(--good))"></span>Liberados{#if olhado?.veio}<strong class="tabular text-ink">{inteiro(olhado.lib)}</strong>{/if}</span>
    <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-badge" style="background: rgb(var(--crit))"></span>Negados{#if olhado?.veio}<strong class="tabular text-ink">{inteiro(olhado.neg)}</strong>{/if}</span>
    <span class="ml-auto tabular text-ink-mute">{olhado ? `${diaEMes(olhado.dia)}${olhado.veio ? '' : ' · sem acesso'}` : ''}</span>
</div>
<div bind:clientWidth={largura}>
    <!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
    <svg width={largura} height={ALTURA} role="img" aria-label="Acessos por dia nos últimos 30 dias" class="block touch-pan-y" onpointermove={apontar} onpointerleave={() => (em = null)}>
        {#each [0, 1, 2, 3] as i (i)}{const y = $derived(ALTURA - BASE - ((ALTURA - TOPO - BASE) * i) / 3)}<line x1="0" x2={largura} y1={y} y2={y} stroke="rgb(var(--ink-faint) / {i ? 0.18 : 0.32})" />{/each}
        {#if em !== null}<rect x={em * passo} y={TOPO} width={passo} height={ALTURA - TOPO - BASE} fill="var(--chip)" />{/if}
        {#each dias as d, i (d.dia)}
            {const x = $derived(i * passo + (passo - grossura) / 2)}
            {const base = $derived(ALTURA - BASE)}
            <g data-dia={d.dia} data-liberados={d.lib} data-negados={d.neg}>
                {#if d.lib}<rect {x} y={base - alto(d.lib)} width={grossura} height={alto(d.lib)} fill="rgb(var(--good))" />{/if}
                {#if d.neg}<rect {x} y={base - alto(d.lib) - alto(d.neg)} width={grossura} height={alto(d.neg)} fill="rgb(var(--crit))" />{/if}
            </g>
            {#if (29 - i) % cada === 0}<text x={Math.min(Math.max(x + grossura / 2, 15), largura - 15)} y={ALTURA - 6} text-anchor="middle" class="tabular" fill="rgb(var(--ink-mute))" font-size="11">{diaEMes(d.dia)}</text>{/if}
        {/each}
    </svg>
</div>
