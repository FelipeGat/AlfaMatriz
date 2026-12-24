<script lang="ts">
    import type { Ficha } from './ficha.svelte';
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import { comLinks, dataEHora } from './texto';
    import type { Entrega } from './tipos';
    import Titulo from './Titulo.svelte';

    let { ficha }: { ficha: Ficha } = $props();
    let aberta = $state(false);
    // Encerrada, valem todas: é o registro. Em curso, a que está sendo examinada vem primeiro.
    let atual = $derived.by(() => {
        const n = ficha.d?.entrega_atual;
        return ficha.d?.entregas.find((e) => e.numero === n) ?? (ficha.encerrada ? ficha.d?.entregas.toSorted((a, b) => b.numero - a.numero)[0] : undefined);
    });
    let anteriores = $derived((ficha.d?.entregas ?? []).filter((e) => atual && e.numero < atual.numero).sort((a, b) => b.numero - a.numero));
    const por = (e: Entrega) => `${e.por ? `${quadro.nome(e.por) ?? 'alguém'} · ` : ''}${dataEHora(e.em)}`;
</script>

{#snippet campos(e: Entrega)}
    <dl class="mt-2 flex flex-col gap-2.5 text-[13px] leading-[1.5] [&_dt]:text-[12px] [&_dt]:font-semibold [&_dt]:text-ink-mute [&_dd]:mt-0.5 [&_dd]:whitespace-pre-wrap [&_dd]:break-words">
        <div><dt>O que foi feito</dt><dd>{e.o_que_foi_feito}</dd></div>
        <div><dt>Como testar</dt><dd>{e.como_testar}</dd></div>
        {#if e.pr_commits}
            <div><dt>PR e commits</dt><dd>{#each comLinks(e.pr_commits) as p}{#if p.url}<a href={p.url} target="_blank" rel="noopener noreferrer" class="text-brand-text underline hover:text-brand">{p.texto}</a>{:else}{p.texto}{/if}{/each}</dd></div>
        {/if}
    </dl>
{/snippet}

{#if atual}
    <section>
        <Titulo icone="enviar">{atual.numero > 1 ? `${atual.numero}ª entrega` : 'Entrega'}{#snippet ao_lado()}<span class="min-w-0 truncate text-[11.5px] text-ink-mute">{por(atual)}</span>{/snippet}</Titulo>
        {@render campos(atual)}
        {#if anteriores.length}
            <button type="button" onclick={() => (aberta = !aberta)} aria-expanded={aberta} class="mt-2 max-md:min-h-11 inline-flex items-center gap-1.5 text-[12px] font-medium text-ink-dim transition hover:text-ink">
                <span class="h-3 w-3 transition {aberta ? 'rotate-180' : ''}"><Icone nome="seta" /></span>
                {anteriores.length === 1 ? 'Ver a entrega anterior' : `Ver as ${anteriores.length} entregas anteriores`}</button>
            {#if aberta}
                {#each anteriores as e (e.numero)}
                    <div class="mt-2 pt-2 border-t border-rule"><p class="text-[11.5px] text-ink-mute">{e.numero}ª entrega · {por(e)}</p>{@render campos(e)}</div>
                {/each}
            {/if}
        {/if}
    </section>
{/if}
