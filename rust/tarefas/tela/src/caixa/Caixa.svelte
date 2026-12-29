<script lang="ts">
    import { onMount } from 'svelte';
    import Busca from '../financeiro/Busca.svelte';
    import EscolherPeriodo from '../financeiro/EscolherPeriodo.svelte';
    import { somaDe } from '../financeiro/lancamentos.svelte';
    import SemDados from '../financeiro/SemDados.svelte';
    import Icone from '../Icone.svelte';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { diaEMes, plural } from '../texto';
    import Acertar from './Acertar.svelte';
    import Contas from './Contas.svelte';
    import { caixa, falado, FILTROS } from './estado.svelte';
    import Extrato from './Extrato.svelte';
    import Linha from './Linha.svelte';
    import Nova from './Nova.svelte';
    import Painel from './Painel.svelte';

    onMount(() => caixa.acompanhar());
    let eu = $derived(quadro.eu.caixa);
    // Pela largura que sobra, e não pela da janela: o menu aberto também aperta a tabela.
    let largura = $state(0);
    let numeros = $derived.by((): Numero[] => {
        const { entradas, saidas, periodoCurto: periodo, pedido } = caixa;
        const [entrou, saiu] = [somaDe(entradas), -somaDe(saidas)];
        const { a_receber, a_pagar, ate } = caixa.dados!.adiante;
        const n = (l: unknown[]) => plural(l.length, 'lançamento', 'lançamentos');
        return [
            { rotulo: `Entrou ${periodo}`.trim(), valor: falado(entrou), tom: entrou ? 'good' : undefined, detalhe: entradas.length ? n(entradas) : 'nada entrou',
                filtro: entradas.length || pedido.tipo === 'entrada' ? { ligado: pedido.tipo === 'entrada', alternar: () => caixa.trocarTipo('entrada') } : undefined },
            { rotulo: `Saiu ${periodo}`.trim(), valor: falado(saiu), detalhe: saidas.length ? n(saidas) : 'nada saiu',
                filtro: saidas.length || pedido.tipo === 'saida' ? { ligado: pedido.tipo === 'saida', alternar: () => caixa.trocarTipo('saida') } : undefined },
            { rotulo: entrou >= saiu ? 'Sobrou' : 'Faltou', valor: falado(Math.abs(entrou - saiu)), tom: entrou < saiu ? 'crit' : undefined, detalhe: 'o que entrou menos o que saiu' },
            { rotulo: `Previsto para ${diaEMes(ate)}${caixa.escolhida && caixa.ativas.length > 1 ? ', em todas as contas' : ''}`, valor: falado(caixa.previsto), tom: caixa.previsto < 0 ? 'crit' : undefined, detalhe: a_receber || a_pagar ? `${falado(a_receber)} a receber e ${falado(a_pagar)} a pagar` : 'nada em aberto até lá' },
        ];
    });
    const link = 'max-md:min-h-11 font-semibold text-brand-text underline-offset-4 hover:underline';
</script>

{#if caixa.dados}
    <!-- A folga do fim deixa a última linha sair de baixo do "Conversas". -->
    <div bind:clientWidth={largura} data-corpo-do-caixa aria-busy={caixa.trocando} class="pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0">
        {#if caixa.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {caixa.erro}</p>{/if}
        {#if caixa.contas.length}
            <div class="grid overflow-hidden rounded-panel border border-line bg-subtle" style={largura >= 820 ? 'grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr)' : undefined}>
                <section aria-label="Saldo" class="min-w-0 px-4 pb-2 pt-3.5 {largura >= 820 ? 'border-r' : 'border-b'} border-line">
                    <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-2">
                        <div class="min-w-0"><p class="truncate text-[12px] text-ink-mute">{caixa.escolhida ? `Saldo de ${caixa.escolhida.nome}` : caixa.ativas.length > 1 ? `Saldo das ${caixa.ativas.length} contas` : 'Saldo'}</p>
                            <p data-saldo class="mt-1 font-display tabular text-[34px] max-md:text-[28px] font-semibold leading-none tracking-[-0.025em] [overflow-wrap:anywhere] {caixa.saldo < 0 ? 'text-crit' : ''}">{falado(caixa.saldo)}</p></div>
                        {#if caixa.folga !== null && !caixa.escolhida}<p class="text-[12.5px] leading-[1.45] text-ink-dim" title="Pela média das despesas dos últimos três meses">{caixa.folga ? 'Cobre cerca de' : 'Cobre menos de'} <strong class="font-semibold text-ink">{plural(caixa.folga || 1, 'dia', 'dias')}</strong> de despesas</p>{/if}
                    </div>
                    {#if caixa.linha.length}<div class="mt-3"><Linha pontos={caixa.linha} /></div>{:else}<p class="py-6 text-[13px] text-ink-mute">O saldo dia a dia aparece aqui depois do primeiro lançamento.</p>{/if}
                </section>
                <Contas />
            </div>
            {#each caixa.semComeco as c (c.id)}
                <div data-sem-comeco class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-panel border border-[color:var(--warn-line)] bg-[color:var(--warn-tint)] px-4 py-2.5 text-[13px] leading-[1.5]">
                    <span class="h-4 w-4 shrink-0 text-warn"><Icone nome="alerta" /></span>
                    <p class="min-w-0 flex-1 basis-[260px] [overflow-wrap:anywhere]"><strong class="font-semibold">{c.nome}</strong> está no vermelho e ninguém disse quanto já havia nela. Sem isso, o saldo não bate com o do banco.</p>
                    {#if eu.editar}<button type="button" onclick={() => caixa.acertar(c.id)} class="h-[34px] max-md:h-11 max-sm:w-full rounded-control border border-btn-line bg-panel px-3.5 text-[12.5px] font-semibold transition hover:border-brand hover:text-brand">Dizer o saldo</button>{/if}
                </div>
            {/each}
            <div data-filtros-do-caixa class="mt-1 flex flex-wrap items-center gap-2">
                <EscolherPeriodo lista={caixa} nome="Mês do extrato" />
                <Busca lista={caixa} dica="Buscar no extrato" />
                <select aria-label="Lançamentos" value={caixa.pedido.tipo ?? ''} onchange={(e) => caixa.filtrar({ tipo: e.currentTarget.value || undefined })} class="h-9 max-md:h-11 px-3 py-0 !pr-8 rounded-control border text-[13px] font-medium transition {caixa.pedido.tipo ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink'}">
                    <option value="">Tudo o que entrou e saiu</option>{#each Object.entries(FILTROS) as [v, nome] (v)}<option value={v}>{nome}</option>{/each}
                </select>
                {#if caixa.filtrando}<button type="button" onclick={caixa.limpar} class="h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Limpar</button>{/if}
            </div>
            <div class="flex flex-col gap-3 transition-opacity {caixa.trocando ? 'opacity-50' : ''}">
                <Numeros lista={numeros} />
                {#if caixa.dados.cortada}<p role="status" class="text-[12.5px] text-warn">São muitos lançamentos para uma tela só: ficaram os 3.000 mais novos, e as somas são só deles. Escolha um mês para ver os outros.</p>{/if}
                {#if caixa.itens.length}<Extrato cartoes={largura > 0 && largura < 1000} />
                {:else}
                    <div class="flex flex-col items-center justify-center gap-2 rounded-panel border border-line bg-subtle px-6 py-14 text-center">
                        <p class="text-[15px] font-medium">{caixa.filtrando ? 'Nenhum lançamento com esses filtros' : `Nada entrou nem saiu ${caixa.noPeriodo}`}</p>
                        {#if caixa.filtrando}<button type="button" onclick={caixa.limpar} class="text-[13px] {link}">Limpar os filtros</button>
                        {:else if !caixa.todos}<button type="button" onclick={() => caixa.trocarMes('todos')} class="text-[13px] {link}">Ver todos os meses</button>
                        {:else}<p class="max-w-[420px] text-[13px] leading-[1.5] text-ink-mute">O extrato se enche sozinho com o que for pago em Receitas e em Despesas.</p>{/if}
                    </div>
                {/if}
            </div>
        {:else}
            <div class="flex flex-1 flex-col items-center justify-center gap-2 text-center">
                <p class="text-[15px] font-medium">Nenhuma conta cadastrada</p>
                <p class="max-w-[420px] text-[13px] leading-[1.5] text-ink-mute">Cadastre a conta do banco com o saldo dela. Daí em diante ele muda com o que for pago em Receitas e em Despesas.</p>
                {#if eu.incluir}<button type="button" onclick={() => (caixa.criando = true)} class="text-[13px] {link}">Cadastrar a primeira conta</button>{/if}
            </div>
        {/if}
    </div>
    {#if caixa.aberta && !caixa.acertando}{#key caixa.aberta}<Painel id={caixa.aberta} />{/key}{/if}
    {#if caixa.criando}<Nova />{/if}
    {#if caixa.acertando}<Acertar id={caixa.acertando} />{/if}
    {#if !quadro.ligado}<p role="status" class="shrink-0 text-[12px] text-warn">Sem conexão. Religando…</p>{/if}
{:else}<SemDados lista={caixa} />{/if}
