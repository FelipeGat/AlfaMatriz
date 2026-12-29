<script lang="ts">
    import { onMount } from 'svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import IconeDoSistema from '../IconeDoSistema.svelte';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { inteiro } from '../produtos/estado.svelte';
    import { quadro } from '../quadro.svelte';
    import { diaEMes, plural } from '../texto';
    import Conferir from './Conferir.svelte';
    import { chaveDe, comMaiuscula, faturamento, fimDoMes, mesFalado, outroMes, semPreco } from './estado.svelte';
    import Revenda from './Revenda.svelte';

    onMount(() => faturamento.acompanhar());
    let { gerar, exportar } = $derived(quadro.eu.faturamento);
    let mes = $derived(faturamento.dados?.competencia ?? faturamento.escolhido);
    let opcoes = $derived.by(() => {
        const atual = faturamento.dados?.atual ?? faturamento.escolhido;
        const todos = new Set([outroMes(atual, 1), atual, outroMes(atual, -1), faturamento.escolhido, ...(faturamento.dados?.meses.map((m) => m.competencia) ?? [])]);
        return [...todos].sort().reverse().map((m) => [m, comMaiuscula(mesFalado(m))] as const);
    });
    let numeros = $derived.by((): Numero[] => {
        const { cobrado, aberto, recebido, cobradas, abertas, pendentes } = faturamento;
        const semCobranca = pendentes.flatMap(semPreco).reduce((n, l) => n + l.quantos, 0);
        return [
            { rotulo: 'Total do mês', valor: reais(cobrado + aberto), detalhe: abertas.length && cobradas.length ? 'cobrado e a cobrar' : cobradas.length ? 'tudo cobrado' : 'pelos clientes de hoje' },
            { rotulo: 'A cobrar', valor: reais(aberto), detalhe: abertas.length ? plural(abertas.length, 'revenda', 'revendas') : 'nada a gerar' },
            { rotulo: 'Já cobrado', valor: reais(cobrado), detalhe: cobradas.length ? `${plural(cobradas.length, 'cobrança', 'cobranças')} · ${recebido ? `${reais(recebido)} recebidos` : 'nada recebido ainda'}` : 'nenhuma cobrança' },
            { rotulo: 'Clientes sem preço', valor: inteiro(semCobranca), tom: semCobranca ? 'warn' : undefined, detalhe: semCobranca ? (faturamento.soPendentes ? 'mostrando só estas revendas' : 'usam e não são cobrados · ver quais') : 'todos têm preço',
                filtro: semCobranca ? { ligado: faturamento.soPendentes, alternar: () => (faturamento.soPendentes = !faturamento.soPendentes) } : undefined },
        ];
    });
    let nota = $derived.by(() => {
        if (faturamento.momento === 'futuro') return 'Este mês ainda não começou. É uma previsão, com os clientes e os preços de hoje.';
        if (faturamento.momento === 'passado') return faturamento.abertas.length ? 'Este mês já passou. O que falta cobrar usa os clientes e os preços de hoje.' : '';
        return `${faturamento.abertas.length ? 'O que não for gerado antes sai sozinho' : 'Fecha sozinho'} em ${diaEMes(fimDoMes(mes))}, às 20h. A cobrança dos clientes com contrato só sai nesse fechamento.`;
    });
    const redondo = 'shrink-0 h-9 w-9 max-md:h-11 max-md:w-11 rounded-control border border-btn-line flex items-center justify-center text-ink-dim transition hover:border-brand hover:text-brand';
    const botao = 'h-9 max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold whitespace-nowrap transition inline-flex items-center justify-center gap-1.5';
</script>

{#if faturamento.dados}
    <div class="shrink-0 flex flex-wrap items-center gap-x-4 gap-y-2.5">
        <div role="group" aria-label="Mês" class="flex max-md:w-full items-center gap-1.5">
            <button type="button" onclick={() => faturamento.trocarMes(outroMes(faturamento.escolhido, -1))} aria-label="Mês anterior" title="Mês anterior" class={redondo}><span class="h-4 w-4"><Icone nome="anterior" /></span></button>
            <select aria-label="Mês do faturamento" value={faturamento.escolhido} onchange={(e) => faturamento.trocarMes(e.currentTarget.value)}
                    class="h-9 max-md:h-11 w-[200px] max-md:w-auto max-md:flex-1 py-0 pl-3 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] font-medium text-ellipsis">
                {#each opcoes as [m, nome] (m)}<option value={m}>{nome}</option>{/each}
            </select>
            <button type="button" onclick={() => faturamento.trocarMes(outroMes(faturamento.escolhido, 1))} aria-label="Mês seguinte" title="Mês seguinte" class={redondo}><span class="h-4 w-4"><Icone nome="proxima" /></span></button>
        </div>
        {#if !quadro.ligado}<span role="status" class="text-[12px] text-warn">Sem conexão. Religando…</span>{/if}
        <div class="ml-auto max-md:w-full flex items-center gap-2">
            {#if exportar && faturamento.revendas.length}<a href="api/faturamento/planilha?competencia={mes}" download class="{botao} max-md:flex-1 border border-btn-line text-ink-dim hover:border-brand hover:text-brand"><span class="h-3.5 w-3.5"><IconeDoSistema nome="download" /></span>Exportar</a>{/if}
            {#if gerar && faturamento.abertas.length}<button type="button" onclick={() => (faturamento.conferindo = true)} disabled={!faturamento.escolhidas.length || faturamento.trocando} class="{botao} max-md:flex-1 bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{faturamento.escolhidas.length ? `Gerar ${plural(faturamento.escolhidas.length, 'cobrança', 'cobranças')}` : 'Escolha uma revenda'}</button>{/if}
        </div>
    </div>
    <!-- A folga do fim deixa a última linha sair de baixo do "Conversas". -->
    <div data-corpo-do-faturamento aria-busy={faturamento.trocando} class="pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0 transition-opacity {faturamento.trocando ? 'opacity-50' : ''}">
        {#if faturamento.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {faturamento.erro}</p>{/if}
        {#if faturamento.revendas.length}
            <Numeros lista={numeros} />
            {#if nota || (gerar && faturamento.abertas.length > 1)}<div class="flex flex-wrap items-center gap-x-4 gap-y-1 min-h-[24px]">
                {#if nota}<p class="min-w-0 max-w-[130ch] text-[12.5px] leading-[1.45] text-ink-mute">{nota}</p>{/if}
                {#if gerar && faturamento.abertas.length > 1}<button type="button" onclick={faturamento.escolherTodas} class="ml-auto max-md:ml-0 max-md:min-h-11 text-[12.5px] font-medium text-brand-text hover:underline underline-offset-4">{faturamento.tiradas.size ? 'Marcar todas' : 'Desmarcar todas'}</button>{/if}
            </div>{/if}
            {#each faturamento.lista as r (chaveDe(r))}<Revenda {r} />{/each}
            {#if faturamento.dados.sem_clientes.length && !faturamento.soPendentes}<p class="text-[12.5px] leading-[1.45] text-ink-mute">Sem nenhum cliente ativo: {faturamento.dados.sem_clientes.join(', ')}.</p>{/if}
        {:else}
            <div class="flex flex-col items-center justify-center gap-2 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
                <p class="text-[15px] font-medium">Nada a cobrar em {mesFalado(mes)}</p>
                <p class="max-w-[420px] text-[13px] leading-[1.5] text-ink-mute">Nenhuma revenda ativa tem clientes usando os produtos.</p>
            </div>
        {/if}
    </div>
    {#if faturamento.conferindo}<Conferir />{/if}
{:else if faturamento.erro}
    <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
        <p class="text-[14px] font-medium">Não consegui abrir o faturamento.</p>
        <p class="text-[12.5px] text-ink-mute">{faturamento.erro}</p>
        <button type="button" onclick={() => faturamento.carregar()} disabled={faturamento.carregando} class="h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{:else}<p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando…</p>{/if}
