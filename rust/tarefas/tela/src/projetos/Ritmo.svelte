<script lang="ts">
    import { plural } from '../texto';
    import { projetos, semana } from './estado.svelte';

    /** As concluídas de cada uma das oito semanas. `grande`: com o número e a data de cada uma. */
    let { semanas, grande = false }: { semanas: number[]; grande?: boolean } = $props();
    // Com um teto mínimo: sem ele, uma entrega sozinha pareceria uma semana cheia.
    let teto = $derived(Math.max(5, ...semanas));
    let hoje = $derived(projetos.dados?.hoje ?? projetos.hoje);
    const altura = (n: number) => (n ? `max(3px, ${(n / teto) * 100}%)` : '2px');
</script>

{#if grande}
    <ol data-ritmo class="grid grid-cols-8 gap-1.5 sm:gap-2.5">
        {#each semanas as n, i (i)}
            {const s = $derived(semana(i, hoje))}
            <li class="flex min-w-0 flex-col items-center" title="{s.de} a {s.ate}: {plural(n, 'concluída', 'concluídas')}">
                <span class="tabular text-[12.5px] leading-none {n ? 'font-semibold text-ink' : 'text-ink-mute'}">{n}</span>
                <span aria-hidden="true" class="mt-1.5 flex h-16 w-full items-end"><span class="w-full rounded-t-[3px]" style="height: {altura(n)}; background: {n ? 'rgb(var(--good))' : 'var(--line)'}"></span></span>
                <span class="mt-1.5 max-w-full tabular text-[11px] leading-[1.2] text-ink-mute"><span class="sr-only">semana até </span>{s.ate}</span>
            </li>
        {/each}
    </ol>
{:else}
    <span data-ritmo role="img" aria-label="Concluídas por semana, da mais antiga à mais nova: {semanas.join(', ')}" title="Por semana, da mais antiga à mais nova: {semanas.join(', ')}" class="flex h-[26px] w-[66px] shrink-0 items-end gap-[2px]">
        {#each semanas as n, i (i)}<span class="flex-1 rounded-t-[2px]" style="height: {altura(n)}; background: {n ? `rgb(var(--good) / ${i === 7 ? 1 : 0.55})` : 'var(--line)'}"></span>{/each}
    </span>
{/if}
