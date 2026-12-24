<script lang="ts" module>
    export interface Opcao { valor: string; rotulo: string; grupo?: string }
</script>
<script lang="ts">
    import { tick } from 'svelte';
    import Icone from './Icone.svelte';
    import { achatar } from './texto';

    /** Um filtro que diz, no próprio botão, o que está escolhido. */
    let { rotulo, chave, opcoes, escolhidos, mudar, varios = false, neutro = '' }: {
        rotulo: string;
        chave: string;
        opcoes: Opcao[];
        escolhidos: string[];
        mudar: (valores: string[]) => void;
        varios?: boolean;
        /** O valor que não recorta nada, quando ele é uma opção como as outras. */
        neutro?: string;
    } = $props();

    let aberta = $state(false);
    let raiz: HTMLDivElement;
    let botao: HTMLButtonElement;
    let nomes = $derived(opcoes.filter((o) => escolhidos.includes(o.valor)).map((o) => o.rotulo));
    let ativo = $derived(escolhidos.some((v) => v !== neutro));
    let texto = $derived(nomes.length > 2 ? `${nomes.length} escolhidas` : nomes.join(', '));

    const itens = () => [...raiz.querySelectorAll<HTMLElement>('[role=option]')];
    async function abrir() {
        aberta = true;
        await tick();
        (raiz.querySelector<HTMLElement>('[role=option][aria-selected=true]') ?? itens()[0])?.focus();
    }
    function fechar() {
        aberta = false;
        botao.focus();
    }
    function escolher(valor: string) {
        if (varios) return mudar(escolhidos.includes(valor) ? escolhidos.filter((v) => v !== valor) : [...escolhidos, valor]);
        mudar(escolhidos.includes(valor) && valor !== neutro ? [] : [valor]);
        fechar();
    }
    function teclar(e: KeyboardEvent) {
        // As setas e letras aqui são da lista, e não os atalhos do quadro.
        e.stopPropagation();
        if (e.key === 'Escape') { e.preventDefault(); return fechar(); }
        const lista = itens();
        const aqui = lista.indexOf(document.activeElement as HTMLElement);
        let vai: HTMLElement | undefined;
        if (e.key === 'ArrowDown') vai = lista[(aqui + 1) % lista.length];
        else if (e.key === 'ArrowUp') vai = lista.at(aqui - 1);
        else if (e.key === 'Home') vai = lista[0];
        else if (e.key === 'End') vai = lista.at(-1);
        else if (e.key.length === 1 && e.key !== ' ' && !e.ctrlKey && !e.metaKey) {
            vai = [...lista.slice(aqui + 1), ...lista].find((o) => achatar(o.textContent!.trim()).startsWith(achatar(e.key)));
        }
        if (vai) { e.preventDefault(); vai.focus(); }
    }
    /** Perto da borda direita, abre para o outro lado. */
    const caber = (el: HTMLElement) => {
        if (el.getBoundingClientRect().right > document.documentElement.clientWidth - 8) { el.style.left = 'auto'; el.style.right = '0'; }
    };
</script>

<svelte:window onpointerdown={(e) => { if (aberta && !raiz.contains(e.target as Node)) aberta = false; }} />

<div class="relative min-w-0" bind:this={raiz} onfocusout={(e) => { if (e.relatedTarget && !raiz.contains(e.relatedTarget as Node)) aberta = false; }}>
    <div class="h-[34px] max-md:h-11 flex items-stretch rounded-control border transition {ativo ? 'border-brand bg-nav-active' : 'border-line bg-input hover:border-btn-line'}">
        <button type="button" bind:this={botao} data-filtro={chave} onclick={() => (aberta ? fechar() : abrir())} aria-haspopup="listbox" aria-expanded={aberta}
                class="min-w-0 flex-1 flex items-center gap-1.5 pl-3 {ativo && !neutro ? 'pr-1' : 'pr-2.5'} text-[12.5px] whitespace-nowrap {ativo ? 'text-ink' : 'text-ink-dim'}">
            <span class={ativo || neutro ? 'text-ink-mute' : ''}>{rotulo}{nomes.length ? ':' : ''}</span>
            {#if nomes.length}<span class="min-w-0 max-w-[170px] truncate font-semibold">{texto}</span>{/if}
            <span class="ml-auto h-[10px] w-[10px] shrink-0 text-ink-mute"><Icone nome="seta" peso={2} /></span>
        </button>
        {#if ativo && !neutro}
            <button type="button" data-tirar-filtro={chave} onclick={() => mudar([])} title="Tirar este filtro" aria-label="Tirar o filtro {rotulo}"
                    class="shrink-0 w-7 max-md:w-11 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>
        {/if}
    </div>
    {#if aberta}
        <!-- svelte-ignore a11y_interactive_supports_focus -->
        <div role="listbox" aria-label={rotulo} aria-multiselectable={varios} onkeydown={teclar} {@attach caber}
             class="absolute left-0 top-full z-50 mt-1 min-w-full w-max max-w-[280px] max-h-[340px] overflow-y-auto overscroll-contain rounded-control border border-line bg-panel p-1.5 shadow-xl">
            {#each opcoes as o, i (o.valor)}
                {#if o.grupo && o.grupo !== opcoes[i - 1]?.grupo}<p class="px-2 pt-2 pb-1 text-[11.5px] font-semibold text-ink-mute">{o.grupo}</p>{/if}
                {const marcada = $derived(escolhidos.includes(o.valor))}
                <button type="button" role="option" aria-selected={marcada} onclick={() => escolher(o.valor)}
                        class="w-full min-h-[30px] max-md:min-h-11 flex items-center gap-2 px-2 rounded-tile text-left text-[13px] hover:bg-chip focus:bg-chip focus:outline-none {marcada ? 'text-ink font-semibold' : 'text-ink-dim'}">
                    <span class="h-3.5 w-3.5 shrink-0 text-brand-text">{#if marcada}<Icone nome="check" peso={2.4} />{/if}</span>
                    <span class="min-w-0 break-words">{o.rotulo}</span>
                </button>
            {/each}
        </div>
    {/if}
</div>
