<script lang="ts">
    import { diaEMes, diaIso, plural } from '../texto';
    import { semanaCurta, somarDias } from '../dias';
    import { quadro } from '../quadro.svelte';

    /** Quantas vezes por dia, na última semana. A altura é em relação ao dia mais cheio do próprio erro. */
    let { dias, pico }: { dias: number[]; pico: boolean } = $props();
    let maior = $derived(Math.max(...dias, 1));
    let hoje = $derived(diaIso(quadro.agora));
    const quando = (i: number) => { const d = somarDias(hoje, i - dias.length + 1); return i === dias.length - 1 ? 'hoje' : `${semanaCurta(d).replace('.', '')} ${diaEMes(d)}`; };
</script>

<div role="img" aria-label="Por dia, nos últimos 7 dias: {dias.join(', ')}" class="flex h-7 items-end gap-[3px]">
    {#each dias as n, i (i)}
        <!-- A coluna inteira responde ao ponteiro: a barra de 2 px ninguém acerta. -->
        <span title="{quando(i)}: {plural(n, 'vez', 'vezes')}" class="flex h-full w-[10px] items-end">
            <span class="w-full rounded-[2px]" style="height: {n ? Math.max(12, (n / maior) * 100) : 7}%; background: {n ? `rgb(var(--${pico ? 'crit' : 'brand'}))` : 'var(--line)'}"></span></span>
    {/each}
</div>
