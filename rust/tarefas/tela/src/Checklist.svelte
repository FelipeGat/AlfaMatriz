<script lang="ts">
    import type { Ficha } from './ficha.svelte';
    import Icone from './Icone.svelte';
    import type { Item } from './tipos';
    import Titulo from './Titulo.svelte';

    let { ficha, aberto = $bindable(false) }: { ficha: Ficha; aberto?: boolean } = $props();
    let itens = $derived(ficha.d?.itens ?? []);
    let feitos = $derived(itens.filter((i) => i.feito).length);
    let novo = $state('');
    let enviando = false;
    let arrastado = $state<number | null>(null);
    /** A ordem enquanto se arrasta, antes de gravar. */
    let provisoria = $state.raw<Item[] | null>(null);
    let lista = $derived(provisoria ?? itens);

    async function acrescentar() {
        const texto = novo.trim();
        if (!texto || enviando) return;
        enviando = true;
        if (await ficha.fazer('POST', `api/tarefas/${ficha.id}/itens`, { texto })) novo = '';
        enviando = false;
    }
    async function mudar(el: HTMLInputElement, item: Item) {
        const texto = el.value.trim();
        if (!texto || texto === item.texto) el.value = item.texto;
        else if (!await ficha.fazer('PUT', `api/itens/${item.id}`, { texto })) el.value = item.texto;
    }
    function passar(e: DragEvent, alvo: Item) {
        if (arrastado === null) return;
        e.preventDefault();
        if (alvo.id === arrastado) return;
        const de = lista.findIndex((i) => i.id === arrastado);
        const para = lista.findIndex((i) => i.id === alvo.id);
        provisoria = lista.toSpliced(de, 1).toSpliced(para, 0, lista[de]!);
    }
    async function soltar() {
        const ordem = provisoria?.map((i) => i.id);
        arrastado = null;
        if (ordem && ordem.some((id, i) => itens[i]?.id !== id)) await ficha.fazer('POST', `api/tarefas/${ficha.id}/itens/ordenar`, { ordem });
        provisoria = null;
    }
</script>

{#if itens.length || (aberto && ficha.edita)}
    <section>
        <Titulo icone="certo" dica="Checklist não é subtarefa: não tem responsável nem etapa, e não entra na conta de trabalho em curso. O que precisa de dono próprio vira subtarefa.">
            Checklist
            {#snippet ao_lado()}
                {#if itens.length}
                    <span class="tabular text-[11px] text-ink-mute">{feitos}/{itens.length}</span>
                    <span class="flex-1 h-1 rounded-full overflow-hidden" style="background: var(--line)">
                        <span class="block h-full rounded-full transition-all" style="width: {(feitos / itens.length) * 100}%; background: rgb(var(--{feitos === itens.length ? 'good' : 'brand'}))"></span></span>
                {/if}
            {/snippet}
        </Titulo>
        <ul class="mt-2 space-y-1">
            {#each lista as item (item.id)}
                <li data-item={item.id} ondragover={(e) => passar(e, item)} ondrop={(e) => e.preventDefault()}
                    class="group flex items-center gap-2 rounded-control px-1 py-0.5 hover:bg-chip transition {arrastado === item.id ? 'opacity-40' : ''}">
                    {#if ficha.edita}
                        <span draggable="true" role="img" aria-label="Arraste para reordenar" title="Arraste para reordenar"
                              ondragstart={(e) => { arrastado = item.id; e.dataTransfer!.effectAllowed = 'move'; e.dataTransfer!.setDragImage(e.currentTarget.parentElement!, 8, 12); }} ondragend={soltar}
                              class="shrink-0 h-6 w-4 flex items-center justify-center cursor-grab text-ink-faint">
                            <svg viewBox="0 0 24 24" fill="currentColor" class="h-[13px] w-[13px]">{#each [6, 12, 18] as y (y)}<circle cx="9" cy={y} r="1.4" /><circle cx="15" cy={y} r="1.4" />{/each}</svg></span>
                    {/if}
                    <input type="checkbox" checked={item.feito} disabled={!ficha.edita} aria-label={item.texto}
                           onchange={async (e) => { const el = e.currentTarget; if (!await ficha.fazer('PUT', `api/itens/${item.id}`, { feito: el.checked })) el.checked = item.feito; }}
                           class="shrink-0 h-4 w-4 max-md:h-5 max-md:w-5 rounded border-btn-line bg-input text-brand focus:ring-brand">
                    {#if ficha.edita}
                        <input type="text" value={item.texto} maxlength="255" aria-label="Texto do item" title={item.texto}
                               onkeydown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); } }} onblur={(e) => mudar(e.currentTarget, item)}
                               class="flex-1 min-w-0 px-0 py-0.5 max-md:min-h-10 text-[13px] max-md:text-[16px] truncate transition !bg-transparent !rounded-none !border-x-0 !border-t-0 !border-b !border-transparent focus:!border-brand
                                      {item.feito ? 'text-ink-faint line-through' : ''}">
                        <button type="button" onclick={() => ficha.fazer('DELETE', `api/itens/${item.id}`)} title="Remover item" aria-label="Remover {item.texto}"
                                class="shrink-0 h-6 w-6 max-md:h-10 max-md:w-10 rounded-control flex items-center justify-center text-ink-faint md:opacity-0 group-hover:opacity-100 focus:opacity-100 hover:text-crit transition">
                            <span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>
                    {:else}<span class="min-w-0 break-words text-[13px] {item.feito ? 'text-ink-faint line-through' : ''}">{item.texto}</span>{/if}
                </li>
            {/each}
        </ul>
        {#if aberto && ficha.edita}
            <input type="text" bind:value={novo} maxlength="255" aria-label="Novo item" placeholder="+ item · Enter para adicionar" {@attach (el) => el.focus()}
                   onkeydown={(e) => {
                       if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); acrescentar(); }
                       else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); novo = ''; aberto = false; }
                   }}
                   class="mt-2 block w-full h-8 max-md:h-11 px-2.5 text-[12.5px] max-md:text-[16px] placeholder-ink-faint transition bg-input border border-dashed !border-btn-line !rounded-ctl focus:!border-brand">
        {/if}
    </section>
{/if}
