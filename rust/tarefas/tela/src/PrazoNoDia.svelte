<script lang="ts">
    import { agenda, type Item } from './compromissos.svelte';
    import Icone from './Icone.svelte';
    import { ui } from './ui.svelte';
    /** O prazo de uma tarefa numa linha só. Quem pode o arrasta para outro dia. */
    let { item }: { item: Item } = $props();
    let t = $derived(item.tarefa!);
    let arrasta = $derived(agenda.arrasta(t));
</script>

<div role="listitem" class="shrink-0">
    <button type="button" data-prazo={t.id} draggable={arrasta} onclick={(e) => { e.stopPropagation(); ui.abrir(t.id); }}
            ondragstart={(e) => { e.dataTransfer!.effectAllowed = 'move'; e.dataTransfer!.setData('text/plain', String(t.id)); }}
            title="{item.rotulo} · {item.titulo} · {item.meta}{arrasta ? ' · Arraste para mudar o dia' : ''}"
            class="flex h-[21px] w-full items-center gap-1 rounded-badge px-1.5 text-left transition hover:brightness-110 {arrasta ? 'cursor-grab active:cursor-grabbing' : ''}"
            style="background: rgb(var(--{item.cor}) / 0.16); border-left: 2px solid rgb(var(--{item.cor}))">
        <span class="h-3 w-3 shrink-0" style="color: rgb(var(--{item.cor}))"><Icone nome="relogio" peso={1.9} /></span>
        <span class="min-w-0 flex-1 truncate text-[11px] font-medium">{item.titulo}</span></button>
</div>
