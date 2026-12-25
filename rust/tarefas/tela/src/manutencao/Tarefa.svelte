<script lang="ts">
    import Selo from '../Selo.svelte';
    import { ui } from '../ui.svelte';
    import type { DaTarefa } from './tipos';

    /** O número da tarefa, que abre ao lado sem sair daqui. Com a etapa ou sem. */
    let { t, etapa = false }: { t: DaTarefa; etapa?: boolean } = $props();

    function abrir(e: MouseEvent) {
        if (e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        ui.abrir(t.id);
    }
    const numero = 'inline-flex items-center rounded-badge bg-chip px-1.5 h-[22px] max-md:h-9 max-md:px-2.5 tabular text-[12px] font-semibold';
</script>

{#if t.excluida}<span title="{t.titulo} (excluída)" class="{numero} text-ink-mute line-through">#{t.id}</span>
{:else}<a href="./?tarefa={t.id}" onclick={abrir} title={t.titulo} class="{numero} text-brand-text transition hover:bg-nav-active hover:underline">#{t.id}</a>{/if}
{#if etapa}<span class="mt-1 block">{#if t.excluida}<Selo cor="crit">excluída</Selo>{:else}<Selo cor={t.tom}>{t.etapa}</Selo>{/if}</span>{/if}
