<script lang="ts">
    import { pct } from './formato';
    import type { Num } from './tipos';

    let { rotulo, valor, detalhe }: { rotulo: string; valor: Num; detalhe?: string } = $props();
    // A cor diz só o quanto está cheio. Quem diz se o servidor vai mal é o selo, que vem do monitor.
    let cheio = $derived(Math.max(0, Math.min(100, valor ?? 0)));
    let cor = $derived(cheio >= 90 ? 'crit' : cheio >= 70 ? 'warn' : 'good');
</script>

<div data-medidor class="min-w-0">
    <p class="flex items-baseline justify-between gap-2"><span class="min-w-0 truncate text-[12.5px] text-ink-dim" title={rotulo}>{rotulo}</span><strong class="tabular text-[13px] font-semibold">{pct(valor)}</strong></p>
    <div class="mt-1.5 h-[6px] overflow-hidden rounded-badge" style="background: rgb(var(--ink-faint) / 0.18)">
        <div class="h-full rounded-badge transition-[width] duration-500 motion-reduce:transition-none" style="width: {cheio}%; background: rgb(var(--{cor}))"></div></div>
    {#if detalhe}<p class="mt-1.5 truncate tabular text-[11.5px] text-ink-mute" title={detalhe}>{detalhe}</p>{/if}
</div>
