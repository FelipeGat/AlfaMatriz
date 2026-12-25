<script lang="ts">
    import Icone from './Icone.svelte';
    import type { Recorte } from './recortes.svelte';
    import Sinal from './Sinal.svelte';

    /** A lista que abre embaixo do botão, com um ou vários filtros. */
    let { recortes, fechar }: { recortes: Recorte[]; fechar: () => void } = $props();
    let raiz: HTMLDivElement;

    function teclar(e: KeyboardEvent) {
        // As setas aqui são da lista, e não os atalhos do quadro.
        e.stopPropagation();
        const l = [...raiz.querySelectorAll<HTMLElement>('[data-valor]')];
        const aqui = l.indexOf(document.activeElement as HTMLElement);
        if (e.key === 'Escape') { raiz.parentElement!.querySelector('button')!.focus(); fechar(); }
        else if (e.key === 'ArrowDown') l[(aqui + 1) % l.length]?.focus();
        else if (e.key === 'ArrowUp') l.at(aqui - 1)?.focus();
        else return;
        e.preventDefault();
    }
    /** Cabe na janela, recebe o foco e fecha com o clique fora. */
    const abrir = (el: HTMLElement) => {
        const r = el.getBoundingClientRect();
        if (r.right > document.documentElement.clientWidth - 8) { el.style.left = 'auto'; el.style.right = '0'; }
        el.style.maxHeight = `${Math.min(460, innerHeight - r.top - 12)}px`;
        el.querySelector<HTMLElement>('[data-valor]')?.focus({ preventScroll: true });
        const fora = (e: PointerEvent) => { if (!el.parentElement!.contains(e.target as Node)) fechar(); };
        addEventListener('pointerdown', fora, true);
        return () => removeEventListener('pointerdown', fora, true);
    };
</script>

<!-- svelte-ignore a11y_no_static_element_interactions -->
<div bind:this={raiz} onkeydown={teclar} {@attach abrir}
     class="absolute left-0 top-[calc(100%+6px)] z-50 w-[272px] max-w-[calc(100vw-24px)] overflow-y-auto overscroll-contain rounded-control border border-btn-line bg-panel p-1.5 shadow-xl">
    {#each recortes as r (r.chave)}
        <div role="group" aria-label={r.rotulo} data-secao={r.chave}>
            <p class="px-2 pt-2 pb-1 text-[12px] font-semibold text-ink-mute">{r.rotulo}</p>
            {#each r.valores as v (v.valor)}
                {const marcado = $derived(r.escolhidos.includes(v.valor))}
                <button type="button" data-valor={v.valor} aria-pressed={marcado} onclick={() => { r.alternar(v.valor); fechar(); }}
                        class="w-full h-9 max-md:h-11 flex items-center gap-2.5 px-2 rounded-tile text-left text-[13px] hover:bg-chip focus:bg-chip focus:outline-none {marcado ? 'font-semibold text-ink' : 'text-ink-dim'}">
                    <Sinal {v} /><span class="min-w-0 truncate">{v.rotulo}</span>
                    <span class="ml-auto pl-2 shrink-0 flex items-center gap-2 tabular text-[12px] font-normal text-ink-mute">{v.n ?? ''}<span class="h-3.5 w-3.5 text-brand-text">{#if marcado}<Icone nome="check" peso={2.4} />{/if}</span></span>
                </button>
            {/each}
        </div>
    {/each}
</div>
