<script lang="ts">
    import { onMount } from 'svelte';
    import { reais } from '../funil/formato';
    import Icone, { type Desenho } from '../Icone.svelte';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import { ui } from '../ui.svelte';
    import Clientes from './Clientes.svelte';
    import { carteira, emUso, pedeAtencao } from './estado.svelte';
    import Filtros from './Filtros.svelte';
    import NovaRevenda from './NovaRevenda.svelte';
    import NovoCliente from './NovoCliente.svelte';
    import PainelDaRevenda from './PainelDaRevenda.svelte';
    import PainelDoCliente from './PainelDoCliente.svelte';
    import Revendas from './Revendas.svelte';

    onMount(() => carteira.acompanhar());
    let campo = $state<HTMLInputElement>();
    let { eu } = $derived(quadro);
    let duas = $derived(eu.revendas.ler && eu.clientes.ler);
    let deClientes = $derived(carteira.aba === 'clientes');
    const pct = (parte: number, todo: number) => (todo > 0 ? `${Math.round((parte / todo) * 100)}%` : null);

    // Os números são da carteira inteira: filtrar escolhe o que se vê, e não muda o negócio.
    let numeros = $derived.by((): Numero[] => {
        const { clientes, revendas, base, mensal } = carteira.dados!;
        if (carteira.aba === 'clientes') {
            const ativos = clientes.filter((c) => c.ativo);
            const contratos = ativos.filter((c) => c.contrato && c.valor !== null);
            const soma = contratos.reduce((n, c) => n + c.valor!, 0);
            const avulsos = ativos.filter((c) => !c.contrato).length;
            const comValor = clientes.flatMap((c) => emUso(c).filter((u) => u.valor !== null));
            const atencao = clientes.filter(pedeAtencao).length;
            const ligado = carteira.pedido.licenca === 'atencao';
            return [
                { rotulo: 'Clientes ativos', valor: ativos.length, detalhe: clientes.length > ativos.length ? plural(clientes.length - ativos.length, 'inativo', 'inativos') : 'nenhum inativo' },
                { rotulo: 'Contratos por mês', valor: reais(soma), detalhe: contratos.length ? `${plural(contratos.length, 'contrato', 'contratos')} · média de ${reais(Math.round(soma / contratos.length))}` : `${plural(avulsos, 'cliente avulso', 'clientes avulsos')}` },
                { rotulo: 'Valor das licenças', valor: reais(comValor.reduce((n, u) => n + u.valor!, 0)), detalhe: comValor.length ? `em ${plural(comValor.length, 'licença com valor', 'licenças com valor')}` : 'nenhuma licença com valor' },
                { rotulo: 'Precisam de atenção', valor: atencao, tom: atencao ? 'warn' : undefined, detalhe: atencao ? (ligado ? 'mostrando só estes' : 'pela licença · ver quais') : 'nenhuma licença com problema', filtro: atencao || ligado ? { ligado, alternar: () => carteira.filtrar({ licenca: ligado ? undefined : 'atencao' }) } : undefined },
            ];
        }
        const ativas = revendas.filter((r) => r.ativo).length;
        const via = revendas.reduce((n, r) => n + r.clientes, 0);
        const delas = revendas.reduce((n, r) => n + r.mensal, 0);
        const pagam = revendas.filter((r) => r.mensal > 0).length;
        return [
            { rotulo: 'Revendas ativas', valor: ativas, detalhe: `${plural(revendas.length, 'cadastrada', 'cadastradas')}` },
            { rotulo: 'Clientes pelas revendas', valor: via, detalhe: pct(via, base) ? `${pct(via, base)} dos clientes ativos` : 'nenhum cliente ativo' },
            { rotulo: 'Receita do mês', valor: reais(delas), detalhe: pct(delas, mensal) ? `${pct(delas, mensal)} do que se cobra no mês` : 'nada cobrado neste mês' },
            { rotulo: 'Média por revenda', valor: pagam ? reais(Math.round(delas / pagam)) : '—', detalhe: pagam ? `${plural(pagam, 'revenda', 'revendas')} com cobrança no mês` : 'nenhuma com cobrança no mês' },
        ];
    });
    const ABAS: ['revendas' | 'clientes', string, Desenho][] = [['revendas', 'Revendas', 'grade'], ['clientes', 'Clientes', 'pessoas']];

    function teclar(e: KeyboardEvent) {
        if (e.key !== '/' || ui.janelas.length || e.ctrlKey || e.metaKey || e.altKey || (e.target as Element).closest('input, select, textarea')) return;
        e.preventDefault();
        campo?.select();
    }
    const primario = 'h-[34px] max-md:h-11 px-3.5 rounded-control bg-brand text-on-brand text-[12.5px] font-semibold hover:bg-brand-bright';
</script>

<svelte:window onkeydown={teclar} />

{#snippet nada(titulo: string, frase: string, novo: 'cliente' | 'revenda', pode: boolean)}
    <div class="flex flex-col items-center justify-center gap-3 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
        <p class="text-[15px] font-medium">{titulo}</p>
        <p class="max-w-[400px] text-[13px] leading-[1.5] text-ink-mute">{frase}</p>
        {#if pode}<button type="button" onclick={() => (carteira.criando = novo)} class={primario}>{novo === 'cliente' ? '+ Novo cliente' : '+ Nova revenda'}</button>{/if}
    </div>
{/snippet}

{#if carteira.dados}
    {#if duas}
        <nav aria-label="Revendas e clientes" class="shrink-0 flex gap-1 border-b border-line">
            {#each ABAS as [aba, nome, icone] (aba)}
                {const aqui = $derived(carteira.aba === aba)}
                <button type="button" onclick={() => { if (!aqui) carteira.trocarAba(aba); }} aria-current={aqui ? 'page' : undefined}
                        class="-mb-px h-9 max-md:h-11 px-3 max-md:flex-1 inline-flex items-center justify-center gap-1.5 border-b-2 text-[13px] transition {aqui ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-mute hover:text-ink'}">
                    <span class="h-[15px] w-[15px]"><Icone nome={icone} peso={1.7} /></span>{nome}<span class="tabular font-normal text-ink-mute">{carteira.dados[aba].length}</span></button>
            {/each}
        </nav>
    {/if}
    <!-- A folga do fim deixa o último botão da lista sair de baixo do "Conversas". -->
    <div data-corpo-da-carteira class="pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0">
        <Numeros lista={numeros} />
        {#if carteira.dados[carteira.aba].length}
            <Filtros bind:campo />
            {#if carteira.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {carteira.erro}</p>{/if}
            {#if carteira.quantos && !(deClientes ? carteira.clientes : carteira.revendas).length}
                <div data-nada-achado class="flex flex-col items-center justify-center gap-3 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
                    <p class="max-w-[420px] text-[14px] text-ink-dim [overflow-wrap:anywhere]">{deClientes ? 'Nenhum cliente' : 'Nenhuma revenda'} {carteira.termo ? `com “${carteira.termo}”` : 'com estes filtros'}{carteira.termo && carteira.quantos > 1 ? ' e estes filtros' : ''}.</p>
                    <button type="button" onclick={carteira.limpar} class="h-[34px] max-md:h-11 px-3.5 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand">{deClientes ? 'Ver todos' : 'Ver todas'}</button>
                </div>
            {:else if deClientes}<Clientes />{:else}<Revendas />{/if}
        {:else if deClientes}{@render nada('Nenhum cliente cadastrado', 'Cadastre o primeiro, diga por qual revenda ele veio e quais sistemas usa.', 'cliente', eu.clientes.incluir)}
        {:else}{@render nada('Nenhuma revenda cadastrada', 'Todo cliente entra por uma revenda. Comece cadastrando a primeira.', 'revenda', eu.revendas.incluir)}{/if}
    </div>
{:else if carteira.erro}
    <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
        <p class="text-[14px] font-medium">Não consegui abrir as revendas e os clientes.</p>
        <p class="text-[12.5px] text-ink-mute">{carteira.erro}</p>
        <button type="button" onclick={() => carteira.carregar()} disabled={carteira.carregando} class="h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{:else}<p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando…</p>{/if}

{#if carteira.dados}
    {#if carteira.revendaAberta && eu.revendas.ler}{#key carteira.revendaAberta}<PainelDaRevenda id={carteira.revendaAberta} />{/key}{/if}
    {#if carteira.clienteAberto && eu.clientes.ler}{#key carteira.clienteAberto}<PainelDoCliente id={carteira.clienteAberto} />{/key}{/if}
    {#if carteira.criando === 'cliente'}<NovoCliente />{:else if carteira.criando === 'revenda'}<NovaRevenda />{/if}
{/if}
