<script lang="ts">
    import { onMount, untrack, type Component } from 'svelte';
    import IconeDoSistema from '../IconeDoSistema.svelte';
    import { quadro } from '../quadro.svelte';
    import Acesso from './Acesso.svelte';
    import Alertas from './Alertas.svelte';
    import Cliente from './Cliente.svelte';
    import Clientes from './Clientes.svelte';
    import { ABAS, JANELAS, monitor } from './estado.svelte';
    import { faz, horaComSegundos, diaEHora } from './formato';
    import Geral from './Geral.svelte';
    import Incidentes from './Incidentes.svelte';
    import Ir from './Ir.svelte';
    import Relatorio from './Relatorio.svelte';
    import Servidor from './Servidor.svelte';

    const TELAS: Record<typeof monitor.tela, Component> = { geral: Geral, acesso: Acesso, servidor: Servidor, clientes: Clientes, cliente: Cliente, incidentes: Incidentes, relatorios: Relatorio };
    let Tela = $derived(monitor.alertas && monitor.tela === 'incidentes' ? Alertas : TELAS[monitor.tela]);
    let corpo = $state<HTMLElement>();

    onMount(() => monitor.acompanhar());
    $effect(() => {
        void monitor.caminho;
        untrack(() => monitor.carregar());
    });
    // Tela nova começa do alto; filtro e página ficam onde a pessoa está.
    $effect(() => {
        void `${monitor.tela}${monitor.pedido.servidor}${monitor.pedido.cliente}`;
        corpo?.scrollTo(0, 0);
    });
</script>

{#snippet recado(titulo: string, detalhe: string | null)}
    <div role="alert" class="rounded-panel border border-line bg-subtle px-5 py-10 text-center">
        <p class="text-[14px] font-medium">{titulo}</p>
        {#if detalhe}<p class="mt-1 text-[12.5px] text-ink-mute">{detalhe}</p>{/if}
        <button type="button" onclick={() => monitor.carregar()} disabled={monitor.carregando} class="mt-4 h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{/snippet}

<nav aria-label="Monitor" class="shrink-0 flex gap-1 border-b border-line overflow-x-auto overflow-y-hidden [scrollbar-width:none] print:hidden">
    {#each ABAS as [aba, nome, icone] (aba)}
        <Ir para={aba === 'geral' ? {} : { ver: aba }} atual={monitor.acesa === aba}
            classe="-mb-px h-9 max-md:h-11 px-3 max-md:px-2.5 shrink-0 inline-flex items-center justify-center gap-1.5 border-b-2 text-[13px] whitespace-nowrap transition {monitor.acesa === aba ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-mute hover:text-ink'}">
            <span class="h-[15px] w-[15px] max-sm:hidden"><IconeDoSistema nome={icone} /></span>{nome}</Ir>
    {/each}
</nav>

<div bind:this={corpo} data-corpo-do-monitor aria-busy={monitor.carregando} class="relative flex-1 min-h-0 max-md:flex-none overflow-y-auto">
    <!-- A folga do fim deixa o último botão da lista sair de baixo do "Conversas". -->
    <div class="flex flex-col gap-4 pb-14 transition-opacity {monitor.trocando ? 'opacity-50' : ''}">
        {#if monitor.retrato?.velho}
            <p role="status" class="rounded-panel border px-4 py-3 text-[13px]" style="border-color: var(--warn-line); background: var(--warn-tint)">
                <strong class="font-semibold">{monitor.retrato.erro}</strong>
                Mostrando o último retrato que chegou{#if monitor.geradoEm}, de {diaEHora(monitor.geradoEm).slice(0, 5)} {horaComSegundos(monitor.geradoEm)} ({faz(monitor.geradoEm, quadro.agora)}){/if}.</p>
        {/if}
        {#if monitor.valor !== undefined}
            {#if monitor.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {monitor.erro}</p>{/if}
            {#if monitor.retrato && !monitor.retrato.dados}{@render recado('Sem dados do AlfaMonitor agora.', monitor.retrato.erro)}
            {:else}<Tela />{/if}
        {:else if monitor.erro}{@render recado('Não consegui abrir esta tela.', monitor.erro)}
        {:else}
            <p role="status" class="py-16 text-center text-[13px] text-ink-mute">{monitor.tela === 'relatorios' ? `Montando o relatório de ${JANELAS.find((j) => j[0] === monitor.janela)![1]}. Pode levar alguns segundos.` : 'Lendo o AlfaMonitor…'}</p>
        {/if}
    </div>
</div>
