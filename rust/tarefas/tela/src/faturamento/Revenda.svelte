<script lang="ts">
    import { slide } from 'svelte/transition';
    import { cobrancas } from '../cobranca/estado.svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { inteiro } from '../produtos/estado.svelte';
    import { quadro } from '../quadro.svelte';
    import { receitas } from '../receitas/estado.svelte';
    import Selo from '../Selo.svelte';
    import { diaInteiro, plural } from '../texto';
    import { ui } from '../ui.svelte';
    import { chaveDe, faturamento } from './estado.svelte';
    import type { Linha, Revenda } from './tipos';

    let { r }: { r: Revenda } = $props();
    let vendo = $state(false);
    function verCobranca(id: number) {
        receitas.ir({ ver: String(id) });
        ui.tela = 'receitas';
    }
    function verQuemPaga() {
        cobrancas.ir({ revenda: r.id });
        ui.tela = 'cobranca-revendas';
    }
    let c = $derived(r.cobranca);
    let marcavel = $derived(!c && r.total > 0 && quadro.eu.faturamento.gerar);
    let marcada = $derived(!faturamento.tiradas.has(r.id!));
    let atrasada = $derived(c?.status === 'pendente' && c.vencimento < faturamento.hoje);
    let quantos = $derived(r.linhas.reduce((n, l) => n + l.clientes.length, 0));
    let fechada = $derived(!c && r.linhas.length > 0 && r.linhas.every((l) => l.situacao === 'ja_fechada'));
    let sub = $derived.by(() => {
        const quando = c?.status === 'pago' ? c.pago_em && `paga em ${diaInteiro(c.pago_em)}` : c?.status === 'cancelado' ? '' : r.total ? `${atrasada ? 'venceu' : 'vence'} em ${diaInteiro(r.vencimento)}` : '';
        return [r.por_cliente && 'paga por cliente', quando, c?.boleto && 'com boleto'].filter(Boolean).join(' · ');
    });
    let mudou = $derived.by(() => {
        if (!r.hoje || !c) return '';
        const m = r.hoje.mudou.map((x) => (x.clientes[0] === x.clientes[1] ? `${x.nome} mudou de preço` : `${x.nome} foi de ${inteiro(x.clientes[0])} para ${plural(x.clientes[1], 'cliente', 'clientes')}`));
        const diferenca = r.hoje.total - c.valor;
        return `Com os clientes e preços de hoje daria ${reais(r.hoje.total)}, ${reais(Math.abs(diferenca))} a ${diferenca > 0 ? 'mais' : 'menos'}${m.length ? `: ${m.join('; ')}` : ''}. Esta cobrança não muda sozinha.`;
    });
    const fora = (l: Linha) => l.clientes.filter((x) => x.fora).length;
    const razao = (l: Linha) => (l.clientes.some((x) => x.fora === 'contrato') ? 'com contrato próprio' : 'marcados para não cobrar');
    const ESTADO = { pendente: ['Cobrada', 'brand-text'], pago: ['Paga', 'good'], cancelado: ['Cancelada', null] } as const;
    const link = 'font-medium text-brand-text underline-offset-4 hover:underline max-md:inline-flex max-md:min-h-11 max-md:items-center';
</script>

<section aria-label={r.nome} data-revenda={r.id} data-acabou-de-mudar={faturamento.mudaram.has(chaveDe(r)) || undefined} class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden {marcavel && !marcada ? 'opacity-65' : ''}">
    <header class="flex items-start gap-3 px-4 py-3">
        {#if marcavel}<label class="-my-2 -ml-2 flex h-10 w-9 max-md:h-11 max-md:w-11 shrink-0 cursor-pointer items-center justify-center"><input type="checkbox" checked={marcada} onchange={() => faturamento.trocarEscolha(r.id!)} aria-label="Gerar a cobrança de {r.nome}" class="h-[18px] w-[18px] rounded-badge border-btn-line bg-input text-brand"></label>{/if}
        <div class="min-w-0 flex-1">
            <h2 class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[14.5px] font-semibold leading-[1.35]"><span class="min-w-0 [overflow-wrap:anywhere]">{r.nome}</span>
                {#if c}<Selo cor={atrasada ? 'crit' : ESTADO[c.status][1]}>{atrasada ? 'Atrasada' : ESTADO[c.status][0]}</Selo>{/if}</h2>
            {#if sub}<p class="mt-0.5 text-[12.5px] text-ink-mute first-letter:uppercase">{sub}</p>{/if}
        </div>
        <p data-total class="shrink-0 font-display tabular text-[19px] max-md:text-[17px] font-semibold tracking-[-0.01em] {c?.status === 'cancelado' ? 'text-ink-mute line-through' : ''}">{r.total ? reais(r.total) : '—'}</p>
    </header>

    {#if r.linhas.length}
        <div class="border-t border-line">
            <Tabela nome="Produtos de {r.nome}" min={820} fixa colunas={[{ nome: 'Produto', largura: '25%' }, { nome: 'Preço', largura: '17%' }, { n: 'Clientes', largura: '14%' }, { nome: 'Conta', largura: '27%' }, { n: 'Valor', largura: '17%' }]} tem vazio="">
                {#each r.linhas as l (l.nome)}
                    <tr data-produto={l.sistema}>
                        <td><div class="flex min-w-0 items-start gap-2.5"><Marca sistema={l} /><span class="nome min-w-0 [overflow-wrap:anywhere]">{l.nome}</span></div></td>
                        <td class="[overflow-wrap:anywhere]">{#if l.preco}{l.preco}{:else if l.situacao === 'sem_preco'}<Selo cor="warn">Sem preço</Selo>{:else}—{/if}</td>
                        <td class="n">{inteiro(l.quantos)}{#if fora(l)}<p class="sub whitespace-normal">{plural(fora(l), 'fica de fora', 'ficam de fora')}</p>{/if}</td>
                        <td class="tabular [overflow-wrap:anywhere]">
                            {#if l.situacao === 'sem_preco'}<span class="text-warn">{r.por_cliente ? 'Falta o preço desta revenda.' : `Nenhum preço atende ${plural(l.quantos, 'cliente', 'clientes')}.`}</span>
                                {#if quadro.eu.produtos.ler && l.sistema}<button type="button" onclick={() => faturamento.verProduto(l.sistema!)} class="ml-1 {link}">Ver preços</button>{/if}
                            {:else if l.situacao === 'sem_cliente'}Ninguém a cobrar: {plural(fora(l), 'cliente', 'clientes')} {razao(l)}
                            {:else if l.situacao === 'ja_fechada'}Já fechado neste mês
                            {:else if l.calculo}{l.calculo}
                            {:else if l.situacao === 'cobra'}{reais(l.licenca)} de licença{l.valor_modulos ? ` + módulos ${reais(l.valor_modulos)}` : ''}
                            {:else}—{/if}
                            {#each l.modulos.filter((m) => m.valor) as m (m.codigo)}<p class="sub">{m.nome}: {reais(m.valor)}, {plural(m.clientes, 'cliente', 'clientes')}</p>{/each}
                        </td>
                        <td class="n font-medium">{l.situacao === 'cobra' ? reais(l.valor) : '—'}</td>
                    </tr>
                {/each}
            </Tabela>
        </div>
    {:else}<p class="border-t border-line px-4 py-3 text-[13px] text-ink-mute">Esta cobrança foi lançada sem o detalhe dos produtos.</p>{/if}

    {#if mudou || fechada || c?.status === 'cancelado'}
        <p data-recado class="flex items-start gap-2 border-t border-line px-4 py-2.5 text-[12.5px] leading-[1.45] text-ink-dim"><span class="mt-[2px] h-3.5 w-3.5 shrink-0 text-warn"><Icone nome="alerta" /></span>
            <span class="min-w-0 [overflow-wrap:anywhere]">{mudou || (fechada ? 'O mês desta revenda já foi fechado, e a cobrança foi apagada depois. O sistema não gera outra sozinho.' : 'Cancelada não gera outra neste mês. Se ainda precisa cobrar, lance a cobrança em Receitas.')}</span></p>
    {/if}

    {#if quantos || (c && quadro.eu.faturamento.cobrancas)}
        <footer class="flex flex-wrap items-center gap-x-5 border-t border-line px-4 py-2 max-md:py-0.5 text-[12.5px]">
            {#if quantos}<button type="button" onclick={() => (vendo = !vendo)} aria-expanded={vendo} class={link}>{vendo ? 'Esconder os clientes' : `Ver ${quantos === 1 ? 'o cliente' : `os ${inteiro(quantos)} clientes`}`}</button>{/if}
            {#if c && quadro.eu.faturamento.cobrancas}<button type="button" onclick={() => verCobranca(c!.id)} class={link}>Abrir a cobrança</button>{/if}
            {#if r.por_cliente && !c && quadro.eu.faturamento.regras}<button type="button" onclick={verQuemPaga} class={link}>Escolher quem é cobrado</button>{/if}
        </footer>
    {/if}
    {#if vendo}
        <div data-clientes transition:slide={{ duration: 140 }} class="border-t border-line bg-canvas px-4 py-3.5 flex flex-col gap-4">
            {#each r.linhas.filter((l) => l.clientes.length) as l (l.nome)}
                <div class="min-w-0"><h3 class="text-[12.5px] font-semibold [overflow-wrap:anywhere]">{l.nome}</h3>
                    <ul class="mt-1.5 grid gap-x-6 gap-y-1 max-md:gap-y-0 sm:grid-cols-2 lg:grid-cols-3 text-[12.5px]">
                        {#each l.clientes as x, i (i)}
                            <li class="flex min-w-0 items-start gap-2 max-md:min-h-11 max-md:items-center {x.fora ? 'text-ink-mute' : 'text-ink-dim'}">
                                {#if x.id && quadro.eu.clientes.ler}<button type="button" onclick={() => faturamento.verCliente(x.id!)} class="min-w-0 text-left [overflow-wrap:anywhere] underline-offset-4 hover:text-brand-text hover:underline">{x.nome}</button>{:else}<span class="min-w-0 [overflow-wrap:anywhere]">{x.nome}</span>{/if}
                                {#if x.fora}<Selo dica={x.fora === 'contrato' ? 'Recebe a cobrança dele, no fechamento do mês' : 'Marcado para não cobrar, em Cobrança de revendas'}>{x.fora === 'contrato' ? 'Tem contrato' : 'Não cobrado'}</Selo>{/if}
                            </li>
                        {/each}
                    </ul></div>
            {/each}
        </div>
    {/if}
</section>
