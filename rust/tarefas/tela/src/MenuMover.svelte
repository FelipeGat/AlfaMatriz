<script lang="ts">
    import Icone from './Icone.svelte';
    import { movimento, noMenu, type Destino } from './movimento.svelte';
    import { quadro } from './quadro.svelte';
    import { destinos } from './regras';
    import type { Tarefa } from './tipos';

    let { tarefa: t, fechar, comBloqueio = true }: { tarefa: Tarefa; fechar: () => void; comBloqueio?: boolean } = $props();
    let para = $derived(destinos(t));

    function ir(destino: Destino) {
        fechar();
        movimento.pedir(t, destino);
    }
    const linha = 'flex items-center gap-2 w-full h-[30px] max-md:h-11 px-2 rounded-tile border text-[12.5px] text-left transition';
</script>

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
<div data-menu-mover onclick={(e) => e.stopPropagation()} class="mt-[9px] pt-[9px] border-t border-rule flex flex-col gap-1 cursor-default text-left">
    {#if para.length}
        <p class="mb-0.5 font-mono text-[9.5px] uppercase tracking-[0.1em] text-ink-faint">Mover para</p>
        {#each para as destino (destino)}
            {const item = $derived(noMenu(t, destino))}
            <button type="button" onclick={() => ir(destino)} class="{linha} border-btn-line text-ink hover:border-brand/50">
                <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{quadro.etapa(destino).cor}))"></span>
                <span class="flex-1 min-w-0 truncate">{item.rotulo}</span>
                {#if item.dica}<span class="shrink-0 font-mono text-[9px] uppercase tracking-[0.06em] text-ink-faint">{item.dica}</span>{/if}
            </button>
        {/each}
    {/if}
    {#if comBloqueio && !t.bloqueio}
        <button type="button" onclick={() => ir('bloqueio')} class="{linha} font-semibold hover:brightness-110"
                style="border-color: var(--warn-line); background: var(--warn-tint); color: rgb(var(--warn))">
            <span class="h-3 w-3 shrink-0"><Icone nome="cadeado" /></span>Marcar como bloqueada</button>
    {/if}
</div>
