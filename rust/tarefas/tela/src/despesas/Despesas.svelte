<script lang="ts">
    import { onMount } from 'svelte';
    import Baixa from '../financeiro/Baixa.svelte';
    import Corpo from '../financeiro/Corpo.svelte';
    import Filtros from '../financeiro/Filtros.svelte';
    import { pago, quandoVence, somaDe } from '../financeiro/lancamentos.svelte';
    import SemDados from '../financeiro/SemDados.svelte';
    import { reais } from '../funil/formato';
    import Icone, { type Desenho } from '../Icone.svelte';
    import type { Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { diaInteiro, plural } from '../texto';
    import { despesas } from './estado.svelte';
    import Lista from './Lista.svelte';
    import Nova from './Nova.svelte';
    import Painel from './Painel.svelte';
    import PainelDaRecorrente from './PainelDaRecorrente.svelte';
    import Recorrentes from './Recorrentes.svelte';
    import type { Despesa } from './tipos';

    onMount(() => despesas.acompanhar());
    let numeros = $derived.by((): Numero[] => {
        const { atrasadas, abertas, aVencer, noMes, previstas, quitadas, situacao, periodoCurto: periodo } = despesas;
        const [lancado, previsto] = [somaDe(noMes), somaDe(previstas)];
        const [velha, proxima] = [atrasadas[0], aVencer[0]];
        return [
            { rotulo: 'Em atraso', valor: reais(somaDe(atrasadas)), tom: atrasadas.length ? 'crit' : undefined,
                detalhe: velha ? `${plural(atrasadas.length, 'despesa', 'despesas')} · ${atrasadas.length === 1 ? '' : 'a mais antiga '}${quandoVence(velha.vencimento, despesas.hoje)}` : 'nada atrasado',
                filtro: velha ? { ligado: situacao === 'atraso', alternar: () => despesas.trocarSituacao('atraso') } : undefined },
            { rotulo: `A pagar ${periodo}`.trim(), valor: reais(lancado + previsto), detalhe: previsto && !lancado ? 'tudo ainda previsto' : previsto ? `${reais(lancado)} já lançados e ${reais(previsto)} previstos` : noMes.length ? plural(noMes.length, 'despesa', 'despesas') : 'nada a pagar' },
            { rotulo: `Pago ${periodo}`.trim(), valor: reais(quitadas.reduce((n, r) => n + pago(r), 0)), tom: quitadas.length ? 'good' : undefined, detalhe: quitadas.length ? plural(quitadas.length, 'despesa', 'despesas') : 'nada pago' },
            { rotulo: 'Em aberto, de qualquer mês', valor: reais(somaDe(abertas)), detalhe: proxima ? `a próxima ${proxima.vencimento === despesas.hoje ? 'vence hoje' : `vence em ${diaInteiro(proxima.vencimento)}`}` : abertas.length ? plural(abertas.length, 'despesa', 'despesas') : 'nada em aberto',
                filtro: abertas.length ? { ligado: situacao === 'aberta', alternar: () => despesas.trocarSituacao('aberta') } : undefined },
        ];
    });
    const palavras = {
        confirmar: 'Confirmar pagamento', quanto: 'Quanto saiu, em reais', dia: 'Em que dia saiu', conta: 'De que conta', nota: 'O valor sai do Caixa nesse dia.',
        nome: (r: Despesa) => r.descricao, sobre: (r: Despesa) => r.fornecedor?.nome ?? '',
        diferenca: (falta: number) => (falta > 0 ? `São ${reais(falta)} a menos que o valor da conta. Ela fica como paga, e a diferença não continua em aberto.` : `São ${reais(-falta)} a mais que o valor da conta: juros ou multa.`),
    };
    const ABAS: ['contas' | 'recorrentes', string, Desenho][] = [['contas', 'Contas', 'lista'], ['recorrentes', 'Recorrentes', 'repete']];
</script>

{#if despesas.dados}
    <nav aria-label="Despesas" class="shrink-0 flex gap-1 border-b border-line print:hidden">
        {#each ABAS as [aba, nome, icone] (aba)}
            {const aqui = $derived((aba === 'recorrentes') === despesas.nasRecorrentes)}
            <button type="button" onclick={() => despesas.trocarVisao(aba)} aria-current={aqui ? 'page' : undefined}
                    class="-mb-px h-9 max-md:h-11 px-3 max-md:flex-1 inline-flex items-center justify-center gap-1.5 border-b-2 text-[13px] transition {aqui ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-mute hover:text-ink'}">
                <span class="h-[15px] w-[15px]"><Icone nome={icone} peso={1.7} /></span>{nome}{#if aba === 'recorrentes'}<span class="tabular font-normal text-ink-mute">{despesas.vigentes.length}</span>{/if}</button>
        {/each}
    </nav>
    {#if despesas.nasRecorrentes}<Recorrentes />
    {:else}
        <Filtros lista={despesas} dica="Buscar despesa, fornecedor ou valor" recortes={despesas.recortes} />
        <Corpo lista={despesas} {numeros} ajuda="Lance uma conta em Nova despesa. O que se repete todo mês se cadastra uma vez só.">
            {#snippet grupos(cartoes)}<Lista grupos={despesas.grupos} {cartoes} />{/snippet}
        </Corpo>
    {/if}
    {#if despesas.aberta}{#key despesas.aberta}<Painel id={despesas.aberta} />{/key}
    {:else if despesas.fixa}{#key despesas.fixa}<PainelDaRecorrente id={despesas.fixa} />{/key}{/if}
    {#if despesas.criando}<Nova rascunho={despesas.criando} />{/if}
    {#if despesas.baixando}<Baixa lista={despesas} itens={despesas.baixando} {palavras} />{/if}
    {#if !quadro.ligado}<p role="status" class="shrink-0 text-[12px] text-warn">Sem conexão. Religando…</p>{/if}
{:else}<SemDados lista={despesas} />{/if}
