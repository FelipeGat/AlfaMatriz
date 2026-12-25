<script lang="ts">
    import type { Item } from './compromissos.svelte';
    import Icone from './Icone.svelte';
    import { ui } from './ui.svelte';
    /** Um prazo ou compromisso por extenso: na Lista, no painel do dia e dentro da tarefa. */
    let { item, emPe = false, antes }: { item: Item; emPe?: boolean; antes?: string } = $props();
    const abrir = () => (item.tarefa ? ui.abrir(item.tarefa.id) : (ui.compromisso = item.compromisso!));
</script>

<button type="button" onclick={abrir} data-item={item.chave}
        class="w-full rounded-control px-3 py-2 text-left transition hover:brightness-110 flex {emPe ? 'flex-col gap-0.5' : 'items-center gap-3 max-md:flex-col max-md:items-stretch max-md:gap-0.5'}"
        style="background: rgb(var(--{item.cor}) / var(--tint-alpha)); border-left: 3px solid rgb(var(--{item.cor}))">
    <span class="shrink-0 flex items-center gap-1.5 text-[12px] font-medium tabular text-ink-dim {emPe ? '' : 'md:w-[196px]'}">
        {#if item.tarefa}<span class="h-3.5 w-3.5 shrink-0" style="color: rgb(var(--{item.cor}))"><Icone nome="relogio" peso={1.9} /></span>{/if}{antes ? `${antes} · ` : ''}{item.rotulo}</span>
    <span class="min-w-0 flex-1 text-[13px] font-semibold text-ink break-words line-clamp-2 {emPe ? '' : 'md:truncate md:block'}">{item.titulo}</span>
    {#if item.meta}<span class="min-w-0 truncate text-[12px] text-ink-mute {emPe ? '' : 'md:max-w-[34%]'}" title={item.meta}>{item.meta}</span>{/if}
</button>
