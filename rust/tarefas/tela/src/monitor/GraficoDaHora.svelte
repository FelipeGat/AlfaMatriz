<script lang="ts">
    import { hora } from '../texto';
    import { instante, pct } from './formato';
    import type { Amostra } from './tipos';

    let { pontos }: { pontos: Amostra[] } = $props();

    // Escala fixa de 0 a 100%: se ela se ajustasse ao maior valor, um servidor parado pareceria no limite.
    const SERIES = [['cpu', 'CPU', 'accent'], ['mem', 'Memória', 'amber']] as const;
    const [ALTURA, ESQUERDA, DIREITA, TOPO, BASE] = [220, 42, 8, 10, 26];
    let largura = $state(720);
    let em = $state<number | null>(null);
    let n = $derived(pontos.length);
    let x = $derived((i: number) => ESQUERDA + (n > 1 ? ((largura - ESQUERDA - DIREITA) * i) / (n - 1) : 0));
    const y = (v: number) => TOPO + (ALTURA - TOPO - BASE) * (1 - Math.max(0, Math.min(100, v)) / 100);
    let marcas = $derived(n > 1 ? [...new Set([0, 1, 2, 3, 4].map((k) => Math.round(((n - 1) * k) / 4)))] : []);
    const aHora = (p: Amostra | undefined) => { const t = instante(p?.t); return t === null ? '' : hora(t); };
    let olhado = $derived(em === null ? null : pontos[Math.min(em, n - 1)] ?? null);

    function apontar(e: PointerEvent) {
        const r = (e.currentTarget as Element).getBoundingClientRect();
        em = Math.max(0, Math.min(n - 1, Math.round(((e.clientX - r.left - ESQUERDA) / (largura - ESQUERDA - DIREITA)) * (n - 1))));
    }
</script>

{#if !n}
    <p class="py-6 text-center text-[13px] text-ink-mute">Sem amostras na última hora.</p>
{:else}
    <div class="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[12px] text-ink-dim">
        {#each SERIES as [chave, nome, cor] (chave)}
            <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-badge" style="background: rgb(var(--{cor}))"></span>{nome}{#if olhado}<strong class="tabular text-ink">{pct(olhado[chave])}</strong>{/if}</span>
        {/each}
        <span class="ml-auto tabular text-ink-mute">{olhado ? aHora(olhado) : ''}</span>
    </div>
    <div bind:clientWidth={largura}>
        <!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
        <svg width={largura} height={ALTURA} role="img" aria-label="CPU e memória na última hora" class="block touch-pan-y" onpointermove={apontar} onpointerleave={() => (em = null)}>
            {#each [0, 25, 50, 75, 100] as v (v)}
                <line x1={ESQUERDA} x2={largura - DIREITA} y1={y(v)} y2={y(v)} stroke="rgb(var(--ink-faint) / {v ? 0.18 : 0.32})" />
                <text x={ESQUERDA - 8} y={y(v) + 4} text-anchor="end" class="tabular" fill="rgb(var(--ink-mute))" font-size="11">{v}%</text>
            {/each}
            {#each SERIES as [chave, , cor] (chave)}
                <polyline points={pontos.flatMap((p, i) => (typeof p[chave] === 'number' ? [`${x(i).toFixed(1)},${y(p[chave]).toFixed(1)}`] : [])).join(' ')} fill="none" stroke="rgb(var(--{cor}))" stroke-width="1.75" stroke-linejoin="round" stroke-linecap="round" />
            {/each}
            {#if em !== null && olhado}
                <line x1={x(em)} x2={x(em)} y1={TOPO} y2={ALTURA - BASE} stroke="rgb(var(--ink-mute))" stroke-dasharray="3 3" />
                {#each SERIES as [chave, , cor] (chave)}{#if typeof olhado[chave] === 'number'}<circle cx={x(em)} cy={y(olhado[chave])} r="3.5" fill="rgb(var(--{cor}))" stroke="rgb(var(--canvas))" stroke-width="1.5" />{/if}{/each}
            {/if}
            {#each marcas as i (i)}<text x={x(i)} y={ALTURA - 6} text-anchor={i === 0 ? 'start' : i === n - 1 ? 'end' : 'middle'} class="tabular" fill="rgb(var(--ink-mute))" font-size="11">{aHora(pontos[i])}</text>{/each}
        </svg>
    </div>
{/if}
