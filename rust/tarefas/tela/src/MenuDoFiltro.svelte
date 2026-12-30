<script lang="ts">
    import { porDatas } from './datas';
    import { filtros } from './filtros.svelte';
    import Icone from './Icone.svelte';
    import type { Recorte } from './recortes.svelte';
    import Sinal from './Sinal.svelte';

    /** A lista que abre embaixo do botão, com um ou vários filtros. */
    let { recortes, fechar }: { recortes: Recorte[]; fechar: () => void } = $props();
    let raiz: HTMLDivElement;
    const dia = 'flex-1 min-w-0 h-9 max-md:h-11 px-2 py-0 rounded-control border border-line bg-input text-[13px] max-md:text-[16px] text-ink';

    function teclar(e: KeyboardEvent) {
        // As setas aqui são da lista, e não os atalhos do quadro.
        e.stopPropagation();
        // Dentro da data, as setas mudam o dia.
        if (e.key !== 'Escape' && e.target instanceof HTMLInputElement) return;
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
        el.style.maxHeight = `${Math.min(740, innerHeight - r.top - 12)}px`;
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
                <button type="button" data-valor={v.valor} aria-pressed={marcado} onclick={() => { r.alternar(v.valor); if (!porDatas(v.valor)) fechar(); }}
                        class="w-full h-8 max-md:h-11 flex items-center gap-2.5 px-2 rounded-tile text-left text-[13px] hover:bg-chip focus:bg-chip focus:outline-none {marcado ? 'font-semibold text-ink' : 'text-ink-dim'}">
                    <Sinal {v} /><span class="min-w-0 truncate">{v.rotulo}</span>
                    <span class="ml-auto pl-2 shrink-0 flex items-center gap-2 tabular text-[12px] font-normal text-ink-mute">{v.n ?? ''}<span class="h-3.5 w-3.5 text-brand-text">{#if marcado}<Icone nome="check" peso={2.4} />{/if}</span></span>
                </button>
                {#if marcado && porDatas(v.valor)}
                    <div class="grid gap-1.5 px-2 pt-1 pb-2 text-[12px] text-ink-mute">
                        <label class="flex items-center gap-2"><span class="w-7">De</span><input type="date" bind:value={filtros.dataDe} class={dia}></label>
                        <label class="flex items-center gap-2"><span class="w-7">Até</span><input type="date" bind:value={filtros.dataAte} class={dia}></label>
                    </div>
                {/if}
            {/each}
        </div>
    {/each}
</div>
