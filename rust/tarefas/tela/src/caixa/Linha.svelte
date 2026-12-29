<script lang="ts">
    import { mesFalado } from '../faturamento/estado.svelte';
    import { diaInteiro } from '../texto';
    import { falado } from './estado.svelte';

    /** O saldo no fim de cada dia. Em degraus: entre um lançamento e outro o dinheiro fica parado. */
    let { pontos }: { pontos: { dia: string; saldo: number }[] } = $props();
    const [ALTURA, TOPO, BASE] = [150, 8, 22];
    let largura = $state(600);
    let em = $state<number | null>(null);
    let maior = $derived(Math.max(0, ...pontos.map((p) => p.saldo)));
    let menor = $derived(Math.min(0, ...pontos.map((p) => p.saldo)));
    let passo = $derived(largura / Math.max(1, pontos.length - 1));
    let y = $derived((v: number) => TOPO + ((maior - v) / (maior - menor || 1)) * (ALTURA - TOPO - BASE));
    let traco = $derived(pontos.map((p, i) => (i ? `H${(i * passo).toFixed(1)}V${y(p.saldo).toFixed(1)}` : `M0 ${y(p.saldo).toFixed(1)}`)).join(''));
    let olhado = $derived(em === null ? undefined : pontos[em]);
    /** Onde cada mês começa. Os que ficariam em cima da borda ou do vizinho não entram. */
    let meses = $derived.by(() => {
        const l = pontos.flatMap((p, i) => (p.dia.endsWith('-01') ? [{ x: i * passo, nome: mesFalado(p.dia.slice(0, 7)).slice(0, 3) }] : [])).filter((m) => m.x > 14 && m.x < largura - 14);
        const cada = Math.max(1, Math.ceil(l.length / Math.max(1, Math.floor(largura / 48))));
        return l.filter((_, i) => i % cada === 0);
    });
    function apontar(e: PointerEvent) {
        const x = e.clientX - (e.currentTarget as Element).getBoundingClientRect().left;
        em = Math.max(0, Math.min(pontos.length - 1, Math.round(x / passo)));
    }
</script>

<div bind:clientWidth={largura} class="min-w-0">
    <p class="h-[18px] text-[12px] tabular text-ink-mute">{#if olhado}{diaInteiro(olhado.dia)} <strong class="ml-1 font-semibold text-ink">{falado(olhado.saldo)}</strong>{:else}Desde {diaInteiro(pontos[0]!.dia)}{/if}</p>
    <!-- svelte-ignore a11y_no_noninteractive_element_interactions -->
    <svg data-linha-do-saldo width={largura} height={ALTURA} role="img" aria-label="Saldo dia a dia: {falado(pontos[0]!.saldo)} em {diaInteiro(pontos[0]!.dia)}, {falado(pontos.at(-1)!.saldo)} em {diaInteiro(pontos.at(-1)!.dia)}" class="mt-1 block touch-pan-y" onpointermove={apontar} onpointerdown={apontar} onpointerleave={() => (em = null)}>
        <path d="{traco}V{y(0)}H0Z" fill="rgb(var(--brand) / 0.12)" />
        <line x1="0" x2={largura} y1={y(0)} y2={y(0)} stroke="rgb(var(--ink-faint) / 0.45)" />
        {#if menor < 0}<text x={largura} y={y(0) + (y(0) > ALTURA / 2 ? -5 : 13)} text-anchor="end" fill="rgb(var(--ink-mute))" font-size="11">zero</text>{/if}
        <path d={traco} fill="none" stroke="rgb(var(--brand))" stroke-width="1.75" stroke-linejoin="round" />
        {#if olhado}<line x1={em! * passo} x2={em! * passo} y1={TOPO} y2={ALTURA - BASE} stroke="rgb(var(--ink-mute) / 0.5)" /><circle cx={em! * passo} cy={y(olhado.saldo)} r="3.5" fill="rgb(var(--brand))" />{/if}
        {#each meses as m (m.x)}<text x={m.x} y={ALTURA - 5} text-anchor="middle" fill="rgb(var(--ink-mute))" font-size="11">{m.nome}</text>{/each}
    </svg>
</div>
