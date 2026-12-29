<script lang="ts">
    import { onMount } from 'svelte';
    import Baixa from '../financeiro/Baixa.svelte';
    import Corpo from '../financeiro/Corpo.svelte';
    import Filtros from '../financeiro/Filtros.svelte';
    import { pago, quandoVence, somaDe } from '../financeiro/lancamentos.svelte';
    import SemDados from '../financeiro/SemDados.svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import type { Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import { boletoVivo, deQuem, receitas } from './estado.svelte';
    import Lista from './Lista.svelte';
    import Nova from './Nova.svelte';
    import Painel from './Painel.svelte';
    import type { Receita } from './tipos';

    onMount(() => receitas.acompanhar());
    let numeros = $derived.by((): Numero[] => {
        const { atrasadas, abertas, noMes, previstas, quitadas, situacao, periodoCurto: periodo } = receitas;
        const [lancado, previsto] = [somaDe(noMes), somaDe(previstas)];
        const velha = atrasadas[0];
        return [
            { rotulo: 'Em atraso', valor: reais(somaDe(atrasadas)), tom: atrasadas.length ? 'crit' : undefined,
                detalhe: velha ? `${plural(atrasadas.length, 'receita', 'receitas')} · ${atrasadas.length === 1 ? '' : 'a mais antiga '}${quandoVence(velha.vencimento, receitas.hoje)}` : 'nada atrasado',
                filtro: velha ? { ligado: situacao === 'atraso', alternar: () => receitas.trocarSituacao('atraso') } : undefined },
            { rotulo: `A receber ${periodo}`.trim(), valor: reais(lancado + previsto), detalhe: previsto && !lancado ? 'tudo ainda previsto' : previsto ? `${reais(lancado)} já cobrados e ${reais(previsto)} previstos` : noMes.length ? plural(noMes.length, 'receita', 'receitas') : 'nada a receber' },
            { rotulo: `Recebido ${periodo}`.trim(), valor: reais(quitadas.reduce((n, r) => n + pago(r), 0)), tom: quitadas.length ? 'good' : undefined, detalhe: quitadas.length ? plural(quitadas.length, 'receita', 'receitas') : 'nada recebido' },
            { rotulo: 'Em aberto, de qualquer mês', valor: reais(somaDe(abertas)), detalhe: abertas.length ? plural(abertas.length, 'receita', 'receitas') : 'nada em aberto',
                filtro: abertas.length ? { ligado: situacao === 'aberta', alternar: () => receitas.trocarSituacao('aberta') } : undefined },
        ];
    });
    const palavras = {
        confirmar: 'Confirmar recebimento', quanto: 'Quanto entrou, em reais', dia: 'Em que dia entrou', conta: 'Em que conta', nota: 'O valor entra no Caixa nesse dia.',
        nome: deQuem, sobre: (r: Receita) => r.descricao,
        diferenca: (falta: number) => (falta > 0 ? `Faltam ${reais(falta)}. A receita fica como recebida, e a diferença não continua em aberto.` : `São ${reais(-falta)} a mais que o valor da receita.`),
        alerta: (l: Receita[]) => {
            const n = l.filter(boletoVivo).length;
            if (!n) return '';
            return `${l.length === 1 ? 'Esta receita tem' : `${n} ${n === 1 ? 'tem' : 'têm'}`} boleto a pagar. Dar baixa aqui não cancela o boleto, e o sistema não avisa se ele também for pago. Cancele no Mercado Pago.`;
        },
    };
</script>

{#if receitas.dados}
    <Filtros lista={receitas} dica="Buscar cliente, descrição ou valor" recortes={[receitas.daRevenda, receitas.doTipo]}>
        {#snippet mais(classe)}{#if receitas.clienteEscolhido}<button type="button" onclick={() => receitas.filtrar({ cliente: undefined })} title="Tirar o filtro de cliente" class={classe}><span class="min-w-0 truncate">{receitas.clienteEscolhido}</span><span class="h-3 w-3 shrink-0 text-ink-mute"><Icone nome="fechar" peso={2} /></span></button>{/if}{/snippet}
    </Filtros>
    <Corpo lista={receitas} {numeros} ajuda="As cobranças das revendas chegam aqui pelo Faturamento. As outras se lançam em Nova receita.">
        {#snippet grupos(cartoes)}<Lista grupos={receitas.grupos} {cartoes} />{/snippet}
    </Corpo>
    {#if receitas.aberta}{#key receitas.aberta}<Painel id={receitas.aberta} />{/key}{/if}
    {#if receitas.criando}<Nova rascunho={receitas.criando} />{/if}
    {#if receitas.baixando}<Baixa lista={receitas} itens={receitas.baixando} {palavras} />{/if}
    {#if !quadro.ligado}<p role="status" class="shrink-0 text-[12px] text-warn">Sem conexão. Religando…</p>{/if}
{:else}<SemDados lista={receitas} />{/if}
