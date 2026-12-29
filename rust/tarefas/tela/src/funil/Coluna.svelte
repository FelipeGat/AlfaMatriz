<script lang="ts" module>
    import { MediaQuery } from 'svelte/reactivity';
    /** Coluna longa mostra os primeiros 20. Os outros nem são desenhados até alguém pedir. */
    const PRIMEIROS = 20;
    /** No celular aparece um estágio por vez: recolher deixaria só uma tira na tela. */
    const lado = new MediaQuery('min-width: 1024px');
</script>

<script lang="ts">
    import { flip } from 'svelte/animate';
    import Icone from '../Icone.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import { andar, arrasto, chegar, partir } from './arrasto.svelte';
    import Card from './Card.svelte';
    import { funil, GANHO, PERDIDO } from './estado.svelte';
    import { reais } from './formato';
    import type { EstagioNaTela } from './tipos';

    let { estagio: e }: { estagio: EstagioNaTela } = $props();
    let inteira = $state(false);
    let leads = $derived(funil.colunas.get(e.chave) ?? []);
    // Vazio no funil inteiro, e não no recorte: senão as colunas pulam enquanto a pessoa digita a busca.
    let vazio = $derived(!funil.dados?.leads.some((l) => l.estagio === e.chave));
    let recolhida = $derived(lado.current && (funil.recolhidos[e.chave] ?? vazio));
    let sobram = $derived(Math.max(0, leads.length - PRIMEIROS));
    let naTela = $derived(inteira ? leads : leads.slice(0, PRIMEIROS));
    let soma = $derived(leads.reduce((n, l) => n + (l.valor ?? 0), 0));
    const emQue = $derived(e.chave === GANHO ? 'fechados' : e.chave === PERDIDO ? 'perdidos' : 'em jogo');
</script>

<section data-estagio={e.chave} data-aberto={funil.noCelular === e.chave ? '' : undefined} aria-label={e.rotulo}
         ondragenter={(ev) => arrasto.passar(ev, e.chave)}
         ondragover={(ev) => arrasto.passar(ev, e.chave)}
         ondragleave={(ev) => { if (!ev.currentTarget.contains(ev.relatedTarget as Node | null) && arrasto.mirada === e.chave) arrasto.mirada = null; }}
         ondrop={(ev) => { ev.preventDefault(); arrasto.soltar(e.chave); }}
         class="flex-col min-h-0 rounded-control bg-panel border border-line overflow-hidden {arrasto.mirada === e.chave && arrasto.lead?.estagio !== e.chave ? 'ring-2 ring-brand' : ''}"
         style="{recolhida ? 'flex: 0 0 42px; min-width: 42px' : `flex: 1 1 262px; min-width: min(262px, 100%); ${lado.current ? 'max-width: 460px' : ''}`}; border-top: 3px solid rgb(var(--{e.cor}))">
    {#if recolhida}
        <button type="button" onclick={() => funil.recolher(e.chave, false)} title="Expandir {e.rotulo}" aria-label="Expandir {e.rotulo}" class="w-full flex-1 py-2.5 flex flex-col items-center gap-2.5 text-ink-mute transition hover:text-ink">
            <span class="h-[19px] min-w-[19px] px-[5px] rounded-full flex items-center justify-center tabular text-[11px] font-semibold" style="background: rgb(var(--{e.cor}) / var(--tint-alpha)); color: rgb(var(--{e.cor === 'brand' || e.cor === 'accent' ? 'brand-text' : e.cor}))">{leads.length}</span>
            <span class="text-[12.5px] font-medium whitespace-nowrap" style="writing-mode: vertical-rl">{e.rotulo}</span>
        </button>
    {:else}
        <header class="shrink-0 py-[9px] pl-3 pr-2">
            <div class="flex items-center gap-2">
                <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{e.cor}))"></span>
                <h2 class="min-w-0 flex-1 truncate font-display text-[13.5px] font-semibold text-ink">{e.rotulo}</h2>
                <span class="shrink-0 h-[19px] px-1.5 rounded-full flex items-center justify-center tabular text-[11px] font-semibold" title={plural(leads.length, 'lead', 'leads')}
                      style="background: rgb(var(--{e.cor}) / var(--tint-alpha)); color: rgb(var(--{e.cor === 'brand' || e.cor === 'accent' ? 'brand-text' : e.cor}))">{leads.length}</span>
                <button type="button" onclick={() => funil.recolher(e.chave, true)} title="Recolher coluna" aria-label="Recolher {e.rotulo}" class="max-lg:hidden shrink-0 h-[19px] w-[19px] rounded-badge flex items-center justify-center text-ink-faint transition hover:text-brand">
                    <span class="h-3 w-3"><Icone nome="recolher" peso={2} /></span></button>
            </div>
            <!-- A linha existe mesmo sem valor: sem ela, os cards começariam em alturas diferentes. -->
            <p class="mt-1 h-[16px] truncate tabular text-[12px] leading-[16px] text-ink-mute">{soma ? `${reais(soma)} ${emQue}` : ''}</p>
        </header>
        <div class="flex-1 min-h-0 overflow-y-auto max-md:overflow-visible overscroll-y-contain p-[10px] pt-0 space-y-[10px]">
            {#each naTela as l (l.id)}
                <!-- svelte-ignore a11y_no_static_element_interactions -->
                <div animate:flip={{ duration: andar }} in:chegar={{ key: l.id }} out:partir={{ key: l.id }} draggable={quadro.eu.funil.editar && funil.menu !== l.id}
                     ondragstart={(ev) => {
                         if (!ev.dataTransfer) return;
                         ev.dataTransfer.effectAllowed = 'move';
                         ev.dataTransfer.setData('text/plain', l.nome);
                         arrasto.pegar(l);
                     }}
                     ondragend={() => arrasto.largar()} class={arrasto.lead?.id === l.id ? 'opacity-35' : ''}><Card lead={l} /></div>
            {:else}
                <p class="h-[84px] px-2 rounded-ctl border border-dashed border-line flex items-center justify-center text-center text-[12px] text-ink-faint">{funil.quantos ? 'Nenhum com estes filtros' : 'Nenhum lead aqui'}</p>
            {/each}
        </div>
        {#if sobram}
            <button type="button" onclick={() => (inteira = !inteira)} class="shrink-0 mx-[10px] my-2 h-10 max-md:h-11 flex items-center justify-center gap-2 rounded-control border border-brand bg-nav-active text-[13px] font-semibold text-brand-text transition hover:brightness-110">
                <span class="h-3 w-3 {inteira ? 'rotate-180' : ''}"><Icone nome="seta" peso={2.2} /></span>{inteira ? `Mostrar só os ${PRIMEIROS} primeiros` : sobram === 1 ? 'Ver o outro' : `Ver os outros ${sobram}`}</button>
        {/if}
    {/if}
</section>
