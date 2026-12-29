<script lang="ts">
    import type { Snippet } from 'svelte';
    import { reais } from '../funil/formato';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { plural } from '../texto';
    import { somaDe, type Lista } from './lancamentos.svelte';

    /** O que fica embaixo dos filtros: os números, os grupos e a barra de quem foi marcado. `ajuda`: o que dizer quando nunca houve nada. */
    let { lista, numeros, ajuda, grupos }: { lista: Lista; numeros: Numero[]; ajuda: string; grupos: Snippet<[boolean]> } = $props();
    let { um, varios, tela } = $derived(lista.modo);
    let escolhidas = $derived(lista.escolhidas);
    // Pela largura que sobra, e não pela da janela: o menu aberto também aperta a tabela.
    let largura = $state(0);
    const link = 'max-md:min-h-11 font-semibold text-brand-text underline-offset-4 hover:underline';
    const botao = 'h-9 max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold whitespace-nowrap transition';
</script>

<!-- A folga do fim deixa a última linha sair de baixo do "Conversas". -->
<div bind:clientWidth={largura} {...{ [`data-corpo-das-${tela}`]: '' }} data-corpo-do-financeiro aria-busy={lista.trocando} class="{escolhidas.length ? 'max-md:pb-44' : ''} pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0 transition-opacity {lista.trocando ? 'opacity-50' : ''}">
    {#if lista.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {lista.erro}</p>{/if}
    <Numeros lista={numeros} />
    {#if lista.dados?.cortada}<p role="status" class="text-[12.5px] text-warn">São muitas {varios} para uma tela só: ficaram as 3.000 de vencimento mais novo. Escolha um mês para ver as outras.</p>{/if}
    {#if lista.situacao === 'aberta' || lista.situacao === 'atraso'}<p class="text-[12.5px] text-ink-dim">Mostrando {lista.situacao === 'atraso' ? 'tudo o que está em atraso' : 'tudo o que está em aberto'}, de qualquer mês. <button type="button" onclick={() => lista.filtrar({ situacao: undefined })} class={link}>Voltar ao mês</button></p>{/if}
    {#if lista.grupos.length}{@render grupos(largura > 0 && largura < 1000)}
    {:else}
        <div class="flex flex-col items-center justify-center gap-2 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
            <p class="text-[15px] font-medium">{lista.filtrando ? `Nenhuma ${um} com esses filtros` : `Nenhuma ${um} ${lista.noPeriodo}`}</p>
            {#if lista.filtrando}<button type="button" onclick={lista.limpar} class="text-[13px] {link}">Limpar os filtros</button>
            {:else if !lista.todos}<button type="button" onclick={() => lista.trocarMes('todos')} class="text-[13px] {link}">Ver todos os meses</button>
            {:else}<p class="max-w-[420px] text-[13px] leading-[1.5] text-ink-mute">{ajuda}</p>{/if}
        </div>
    {/if}
</div>
<!-- Embaixo, para a lista não pular quando a primeira é marcada. À direita mora o "Conversas"; no celular, embaixo dela. -->
{#if escolhidas.length}
    <div role="region" aria-label="{varios.charAt(0).toUpperCase() + varios.slice(1)} escolhidas" class="shrink-0 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-panel border border-brand bg-panel px-4 py-2.5 md:mr-[150px] max-md:fixed max-md:inset-x-3 max-md:z-20 max-md:bottom-[calc(140px+env(safe-area-inset-bottom))]">
        <p class="min-w-0 text-[13px] text-ink-dim">{plural(escolhidas.length, 'escolhida', 'escolhidas')} <strong class="ml-1 font-display tabular text-[16px] font-semibold text-ink">{reais(somaDe(escolhidas))}</strong></p>
        <div class="ml-auto flex gap-2 max-sm:w-full">
            <button type="button" onclick={() => lista.marcadas.clear()} class="{botao} max-sm:flex-1 border border-btn-line text-ink-dim hover:text-ink">Desmarcar</button>
            <button type="button" onclick={() => (lista.baixando = escolhidas)} class="{botao} max-sm:flex-1 bg-brand text-on-brand hover:bg-brand-bright">Dar baixa</button>
        </div>
    </div>
{/if}
