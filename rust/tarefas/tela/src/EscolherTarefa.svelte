<script lang="ts">
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import { achatar } from './texto';

    /** Acha uma tarefa em curso pelo número ou pelo nome. */
    let { id, escolhida = $bindable(), titulo, parado = false }: { id: string; escolhida: number | null; titulo?: string; parado?: boolean } = $props();
    let aberta = $state(false);
    let termo = $state('');
    let marcada = $state(0);
    let raiz: HTMLDivElement;

    const MOSTRA = 50;
    let achadas = $derived.by(() => {
        if (!aberta) return [];
        const t = achatar(termo.trim().replace(/^#/, ''));
        const todas = [...quadro.tarefas.values()].sort((a, b) => b.id - a.id);
        if (!t) return todas.slice(0, MOSTRA);
        // O número exato vem primeiro: quem digita 208 não quer a 1208.
        return todas.filter((x) => String(x.id).includes(t) || achatar(x.titulo).includes(t)).sort((a, b) => Number(String(b.id) === t) - Number(String(a.id) === t)).slice(0, MOSTRA);
    });
    let ativa = $derived(achadas[marcada]?.id);
    let nome = $derived(escolhida ? `#${escolhida}${titulo ? ` ${titulo}` : ''}` : '');

    function abrir() {
        if (aberta) return;
        [aberta, termo, marcada] = [true, '', 0];
    }
    function escolher(tarefa: number | null) {
        escolhida = tarefa;
        aberta = false;
    }
    function teclar(e: KeyboardEvent) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!aberta) return abrir();
            marcada = Math.max(0, Math.min(achadas.length - 1, marcada + (e.key === 'ArrowDown' ? 1 : -1)));
            raiz.querySelector(`#${CSS.escape(id)}-${achadas[marcada]?.id}`)?.scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Enter') {
            // Enter aqui escolhe; sem a lista aberta, não salva a janela por acidente.
            e.preventDefault();
            const t = achadas[marcada];
            if (aberta && t) escolher(t.id);
        } else if (e.key === 'Escape' && aberta) {
            e.preventDefault();
            e.stopPropagation();
            aberta = false;
        }
    }
</script>

<div bind:this={raiz} class="relative" onfocusout={(e) => { if (!raiz.contains(e.relatedTarget as Node)) aberta = false; }}>
    <input {id} type="text" role="combobox" aria-expanded={aberta} aria-controls="{id}-lista" aria-autocomplete="list" aria-activedescendant={ativa ? `${id}-${ativa}` : undefined}
           autocomplete="off" disabled={parado} placeholder={parado ? 'Nenhuma' : 'Buscar pelo número ou pelo nome'} value={aberta ? termo : nome}
           oninput={(e) => { aberta = true; termo = e.currentTarget.value; marcada = 0; }} onfocus={abrir} onclick={abrir} onkeydown={teclar}
           class="block w-full h-9 max-md:h-11 pl-2.5 pr-9 py-0 rounded-control bg-input border-line text-ink text-[13.5px] max-md:text-[16px] placeholder-ink-faint truncate disabled:opacity-70">
    {#if escolhida && !parado}<button type="button" onclick={() => escolher(null)} aria-label="Desligar a tarefa" title="Desligar a tarefa" class="absolute right-0 top-0 h-9 w-9 max-md:h-11 max-md:w-11 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3.5 w-3.5"><Icone nome="fechar" /></span></button>{/if}
    {#if aberta}
        <!-- Para cima: o campo é o último da janela, e para baixo a lista sumiria na rolagem. -->
        <ul id="{id}-lista" role="listbox" class="absolute bottom-[calc(100%+4px)] z-10 max-h-[232px] w-full overflow-y-auto overscroll-contain rounded-control border border-btn-line bg-panel p-1 shadow-xl">
            {#each achadas as t, i (t.id)}
                <!-- svelte-ignore a11y_click_events_have_key_events -->
                <li id="{id}-{t.id}" role="option" aria-selected={t.id === escolhida} onpointerdown={(e) => e.preventDefault()} onclick={() => escolher(t.id)} onpointermove={() => (marcada = i)}
                    class="flex h-9 max-md:h-11 cursor-pointer items-center gap-2 rounded-tile px-2 text-[13px] {i === marcada ? 'bg-chip text-ink' : 'text-ink-dim'}"><span class="shrink-0 font-mono text-[12px] text-ink-mute">#{t.id}</span><span class="min-w-0 truncate">{t.titulo}</span></li>
            {:else}<li role="option" aria-selected="false" aria-disabled="true" class="px-2 py-2.5 text-[12.5px] text-ink-mute">Nenhuma tarefa em curso com “{termo}”.</li>{/each}
        </ul>
    {/if}
</div>
