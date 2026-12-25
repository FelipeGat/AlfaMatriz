<script lang="ts">
    import { filtros } from './filtros.svelte';
    import { procura } from './procura.svelte';
    import { quadro } from './quadro.svelte';
    import Realce from './Realce.svelte';
    import { nomeCurto, plural } from './texto';
    import type { Tarefa } from './tipos';
    import { ui, type Aba } from './ui.svelte';

    let { abrir }: { abrir: (id: number) => void } = $props();

    /** Leva a busca para a tela inteira. Os outros filtros saem: o número prometido é sem eles. */
    function levar(aba: Aba) {
        const { termo } = procura;
        procura.limpar();
        filtros.limpar();
        filtros.pagina = 1;
        filtros.busca = termo;
        ui.aba = aba;
    }
    const rodape = 'min-h-[34px] max-md:min-h-11 px-3 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-ink';
</script>

{#snippet linha(t: Tarefa)}
    {const marcada = $derived(procura.marcado === t.id)}
    {const onde = $derived(procura.onde(t))}
    {const etapa = $derived(quadro.etapa(t.etapa))}
    <!-- O teclado é do campo: as setas andam, o Enter abre. -->
    <!-- svelte-ignore a11y_click_events_have_key_events -->
    <div role="option" tabindex="-1" id="achado-{t.id}" data-resultado={t.id} aria-selected={marcada}
         onpointermove={() => procura.marcar(t.id)} onclick={() => abrir(t.id)}
         {@attach (el) => { if (marcada) el.scrollIntoView({ block: 'nearest' }); }}
         class="px-3 py-2 max-md:py-2.5 rounded-control cursor-pointer {marcada ? 'bg-nav-active' : ''}">
        <p class="text-[13.5px] leading-[1.35] text-ink break-words line-clamp-2"><span class="mr-1.5 font-mono text-[11.5px] font-semibold text-ink-dim">#{t.id}</span><Realce texto={t.titulo} termo={procura.termo} /></p>
        <p class="mt-1 flex items-center gap-1.5 min-w-0 text-[12px] text-ink-mute">
            <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{etapa.cor}))"></span>
            <span class="min-w-0 truncate">{etapa.rotulo} · {nomeCurto(quadro.nome(t.responsavel) ?? 'Sem responsável')}{#if onde}{' · '}<span class="text-brand-text">Achado {onde}</span>{/if}</span>
        </p>
    </div>
{/snippet}

<div data-lista-da-busca class="absolute z-50 inset-x-0 md:right-auto md:w-[560px] top-[calc(100%+4px)] max-md:top-12 flex flex-col max-h-[min(70vh,600px)] max-md:max-h-[60dvh] rounded-control border border-btn-line bg-panel shadow-xl">
    <div role="listbox" id="resultados-da-busca" aria-label="Resultados da busca" class="min-h-0 overflow-y-auto overscroll-contain p-1.5">
        {#if procura.emCurso.length}
            <div role="group" aria-labelledby="busca-em-curso">
                <p id="busca-em-curso" class="px-3 pt-1.5 pb-1 text-[12px] font-semibold text-ink-mute">Em curso{procura.todas.length > procura.emCurso.length ? ` (${procura.emCurso.length} de ${procura.todas.length})` : ''}</p>
                {#each procura.emCurso as t (t.id)}{@render linha(t)}{/each}
            </div>
        {/if}
        {#if procura.encerradas.length}
            <div role="group" aria-labelledby="busca-encerradas">
                <p id="busca-encerradas" class="px-3 pt-2.5 pb-1 text-[12px] font-semibold text-ink-mute">Encerradas{procura.totalDeEncerradas > procura.encerradas.length ? ` (${procura.encerradas.length} de ${procura.totalDeEncerradas})` : ''}</p>
                {#each procura.encerradas as t (t.id)}{@render linha(t)}{/each}
            </div>
        {/if}
    </div>
    <div role="status" class="px-[18px] text-[12.5px] text-ink-mute break-words">
        {#if procura.esperando}
            <p class="pb-2.5">Procurando nas conversas e nas encerradas…</p>
        {:else if procura.falhou}
            <p class="pb-2.5 text-warn">Não deu para procurar nas conversas e nas encerradas. Digite de novo para tentar.</p>
        {:else if !procura.lista.length}
            <p class="pb-2.5 text-[13.5px] text-ink-dim">Nada em curso nem encerrado com “{procura.termo}”.</p>
        {/if}
    </div>
    {#if procura.todas.length || procura.totalDeEncerradas || !procura.esperando}
        <div class="shrink-0 flex flex-wrap gap-2 px-3 py-2.5 border-t border-rule">
            {#if procura.todas.length}<button type="button" onclick={() => levar('quadro')} class={rodape}>Mostrar só {procura.todas.length === 1 ? 'esta' : `estas ${procura.todas.length}`} no quadro</button>{/if}
            {#if procura.totalDeEncerradas > procura.encerradas.length}<button type="button" onclick={() => levar('historico')} class={rodape}>Ver {plural(procura.totalDeEncerradas, 'encerrada', 'encerradas')}</button>{/if}
            {#if !procura.lista.length}<button type="button" onclick={() => levar('arquivadas')} class={rodape}>Procurar nas arquivadas</button>{/if}
        </div>
    {/if}
</div>
