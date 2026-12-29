<script lang="ts">
    import { onMount } from 'svelte';
    import { mesFalado } from '../faturamento/estado.svelte';
    import { reais } from '../funil/formato';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import { quandoVence, receitas, recebido } from './estado.svelte';
    import Filtros from './Filtros.svelte';
    import Lista from './Lista.svelte';
    import Nova from './Nova.svelte';
    import Painel from './Painel.svelte';
    import Receber from './Receber.svelte';
    import type { Receita } from './tipos';

    onMount(() => receitas.acompanhar());
    const soma = (l: { valor: number }[]) => l.reduce((n, r) => n + r.valor, 0);
    let periodo = $derived(receitas.porDatas ? 'nas datas' : receitas.todos ? '' : `em ${mesFalado(receitas.mes).split(' ')[0]}`);
    let numeros = $derived.by((): Numero[] => {
        const { atrasadas, abertas, noMes, previstas, recebidas, situacao } = receitas;
        const [lancado, previsto] = [soma(noMes), soma(previstas)];
        const velha = atrasadas[0];
        return [
            { rotulo: 'Em atraso', valor: reais(soma(atrasadas)), tom: atrasadas.length ? 'crit' : undefined,
                detalhe: velha ? `${plural(atrasadas.length, 'receita', 'receitas')} · ${atrasadas.length === 1 ? '' : 'a mais antiga '}${quandoVence(velha.vencimento, receitas.hoje)}` : 'nada atrasado',
                filtro: velha ? { ligado: situacao === 'atraso', alternar: () => receitas.trocarSituacao('atraso') } : undefined },
            { rotulo: `A receber ${periodo}`.trim(), valor: reais(lancado + previsto), detalhe: previsto ? `${reais(lancado)} já cobrados e ${reais(previsto)} previstos` : noMes.length ? plural(noMes.length, 'receita', 'receitas') : 'nada a receber' },
            { rotulo: `Recebido ${periodo}`.trim(), valor: reais(recebidas.reduce((n, r) => n + recebido(r), 0)), tom: recebidas.length ? 'good' : undefined, detalhe: recebidas.length ? plural(recebidas.length, 'receita', 'receitas') : 'nada recebido' },
            { rotulo: 'Em aberto, de qualquer mês', valor: reais(soma(abertas)), detalhe: abertas.length ? `${plural(abertas.length, 'receita', 'receitas')}` : 'nada em aberto',
                filtro: abertas.length ? { ligado: situacao === 'aberta', alternar: () => receitas.trocarSituacao('aberta') } : undefined },
        ];
    });
    let escolhidas = $derived(receitas.escolhidas);
    // Pela largura que sobra, e não pela da janela: o menu aberto também aperta a tabela.
    let largura = $state(0);
    const receber = (l: Receita[]) => (receitas.recebendo = l);
    const link = 'max-md:min-h-11 font-semibold text-brand-text underline-offset-4 hover:underline';
    const botao = 'h-9 max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold whitespace-nowrap transition';
</script>

{#if receitas.dados}
    <Filtros />
    <!-- A folga do fim deixa a última linha sair de baixo do "Conversas". -->
    <div bind:clientWidth={largura} data-corpo-das-receitas aria-busy={receitas.trocando} class="{escolhidas.length ? 'max-md:pb-44' : ''} pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0 transition-opacity {receitas.trocando ? 'opacity-50' : ''}">
        {#if receitas.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {receitas.erro}</p>{/if}
        <Numeros lista={numeros} />
        {#if receitas.dados.cortada}<p role="status" class="text-[12.5px] text-warn">São muitas receitas para uma tela só: ficaram as 3.000 de vencimento mais novo. Escolha um mês para ver as outras.</p>{/if}
        {#if receitas.situacao === 'aberta' || receitas.situacao === 'atraso'}<p class="text-[12.5px] text-ink-dim">Mostrando {receitas.situacao === 'atraso' ? 'tudo o que está em atraso' : 'tudo o que está em aberto'}, de qualquer mês. <button type="button" onclick={() => receitas.filtrar({ situacao: undefined })} class={link}>Voltar ao mês</button></p>{/if}
        {#if receitas.grupos.length}<Lista grupos={receitas.grupos} cartoes={largura > 0 && largura < 1000} />
        {:else}
            <div class="flex flex-col items-center justify-center gap-2 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
                <p class="text-[15px] font-medium">{receitas.filtrando ? 'Nenhuma receita com esses filtros' : `Nenhuma receita ${receitas.noPeriodo}`}</p>
                {#if receitas.filtrando}<button type="button" onclick={receitas.limpar} class="text-[13px] {link}">Limpar os filtros</button>
                {:else if !receitas.todos}<button type="button" onclick={() => receitas.trocarMes('todos')} class="text-[13px] {link}">Ver todos os meses</button>
                {:else}<p class="max-w-[420px] text-[13px] leading-[1.5] text-ink-mute">As cobranças das revendas chegam aqui pelo Faturamento. As outras se lançam em Nova receita.</p>{/if}
            </div>
        {/if}
    </div>
    <!-- Embaixo, para a lista não pular quando a primeira é marcada. À direita mora o "Conversas"; no celular, embaixo dela. -->
    {#if escolhidas.length}
        <div role="region" aria-label="Receitas escolhidas" class="shrink-0 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-panel border border-brand bg-panel px-4 py-2.5 md:mr-[150px] max-md:fixed max-md:inset-x-3 max-md:z-20 max-md:bottom-[calc(140px+env(safe-area-inset-bottom))]">
            <p class="min-w-0 text-[13px] text-ink-dim">{plural(escolhidas.length, 'escolhida', 'escolhidas')} <strong class="ml-1 font-display tabular text-[16px] font-semibold text-ink">{reais(soma(escolhidas))}</strong></p>
            <div class="ml-auto flex gap-2 max-sm:w-full">
                <button type="button" onclick={() => receitas.marcadas.clear()} class="{botao} max-sm:flex-1 border border-btn-line text-ink-dim hover:text-ink">Desmarcar</button>
                <button type="button" onclick={() => receber(escolhidas)} class="{botao} max-sm:flex-1 bg-brand text-on-brand hover:bg-brand-bright">Dar baixa</button>
            </div>
        </div>
    {/if}
    {#if receitas.aberta}{#key receitas.aberta}<Painel id={receitas.aberta} />{/key}{/if}
    {#if receitas.criando}<Nova rascunho={receitas.criando} />{/if}
    {#if receitas.recebendo}<Receber lista={receitas.recebendo} />{/if}
{:else if receitas.erro}
    <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
        <p class="text-[14px] font-medium">Não consegui abrir as receitas.</p>
        <p class="text-[12.5px] text-ink-mute">{receitas.erro}</p>
        <button type="button" onclick={() => receitas.carregar()} disabled={receitas.carregando} class="h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{:else}<p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando…</p>{/if}
{#if !quadro.ligado && receitas.dados}<p role="status" class="shrink-0 text-[12px] text-warn">Sem conexão. Religando…</p>{/if}
