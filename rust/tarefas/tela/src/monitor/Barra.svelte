<script lang="ts">
    import { diaEHora, instante } from './formato';
    import type { Historico } from './tipos';

    let { barra }: { barra: Historico | null | undefined } = $props();

    // "Parcial" é no ar, mas lento, ou queda descontada porque a rede inteira caiu. Sem dado não é queda.
    const ESTADOS: Record<string, [string, string]> = { up: ['--good', 'no ar'], parcial: ['--warn', 'lento ou descontado'], down: ['--crit', 'fora'] };
    let pontos = $derived(barra?.pontos ?? []);
    let fora = $derived(pontos.filter((p) => p.estado === 'down').length);
    const cor = (e: string | null | undefined) => (ESTADOS[e ?? ''] ? `rgb(var(${ESTADOS[e ?? '']![0]}))` : 'rgb(var(--ink-faint) / 0.25)');
</script>

{#if pontos.length}
    <div role="img" aria-label="Histórico: {fora} de {pontos.length} checagens fora" class="flex h-4 w-full min-w-[96px] gap-px overflow-hidden rounded-badge">
        {#each pontos as p, i (i)}<span class="min-w-px flex-1" style="background: {cor(p.estado)}" title="{diaEHora(instante(p.inicio))} · {ESTADOS[p.estado ?? '']?.[1] ?? 'sem dado'}"></span>{/each}
    </div>
{:else}<span class="text-[12px] text-ink-mute">sem histórico</span>{/if}
