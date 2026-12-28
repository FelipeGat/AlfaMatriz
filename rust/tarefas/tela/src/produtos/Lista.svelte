<script lang="ts">
    import { reais } from '../funil/formato';
    import Marca from '../Marca.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import { cancelou, CATEGORIAS, inteiro, PERDE_MUITO, porcento, produtos } from './estado.svelte';
    import Situacao from './Situacao.svelte';

    let ativos = $derived(produtos.lista.reduce((n, p) => n + p.clientes, 0));
    let cancelados = $derived(produtos.lista.reduce((n, p) => n + p.cancelados, 0));
    let mensal = $derived(produtos.lista.reduce((n, p) => n + p.mensal, 0));
</script>

<section aria-label="Produtos" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
    <Tabela nome="Produtos" min={1160} fixa colunas={[{ nome: 'Produto', largura: '21%' }, { nome: 'Receita por mês', largura: '17%' }, { n: 'Por ano', largura: '13%' }, { n: 'Clientes ativos', largura: '13%' }, { n: 'Média por cliente', largura: '12%' }, { n: 'Cancelaram', largura: '9%' }, { nome: 'Situação', largura: '15%' }]} tem={produtos.lista.length > 0} vazio="Nenhum produto.">
        {#each produtos.lista as p (p.id)}
            {const perda = $derived(cancelou(p))}
            <tr class="cursor-pointer {p.ativo ? '' : 'apagada'}" data-produto={p.id} data-acabou-de-mudar={produtos.mudaram.has(p.id) || undefined}
                onclick={(e) => { if (!(e.target as Element).closest('a, button') && !String(getSelection())) produtos.abrir(p.id); }}>
                <td>
                    <div class="flex min-w-0 items-start gap-2.5"><Marca sistema={p} />
                        <div class="min-w-0"><button type="button" onclick={() => produtos.abrir(p.id)} class="nome max-w-full text-left [overflow-wrap:anywhere] hover:text-brand-text">{p.nome}</button>
                            <p class="sub [overflow-wrap:anywhere]">{[p.categoria && CATEGORIAS[p.categoria], p.versao, p.responsavel].filter(Boolean).join(' · ')}</p></div></div>
                </td>
                <td>
                    <p class="tabular"><span class="font-medium">{reais(p.mensal)}</span>{#if p.mensal}<span class="ml-2 text-[12px] text-ink-mute">{porcento(p.mensal, produtos.mensal)}</span>{/if}</p>
                    <span aria-hidden="true" class="mt-1.5 block h-1.5 w-full max-w-[150px] overflow-hidden rounded-badge bg-bar-track max-md:ml-auto"><span class="block h-full rounded-badge" data-barra={p.nome} style="width: {produtos.maior ? (p.mensal / produtos.maior) * 100 : 0}%; background: rgb(var(--accent))"></span></span>
                </td>
                <td class="n">{p.mensal ? reais(p.mensal * 12) : '—'}</td>
                <td class="n">{#if p.clientes && quadro.eu.clientes.ler}<button type="button" onclick={() => produtos.verClientes(p.id)} aria-label="Ver os clientes do {p.nome}" title="Ver os clientes deste produto" class="font-semibold text-brand-text underline-offset-4 hover:underline max-md:-my-3 max-md:inline-block max-md:py-3">{inteiro(p.clientes)}</button>{:else}{inteiro(p.clientes)}{/if}
                    <p class="sub whitespace-normal [overflow-wrap:anywhere]">{p.unidade ?? ''}</p></td>
                <td class="n">{p.clientes && p.mensal ? reais(Math.round(p.mensal / p.clientes)) : '—'}</td>
                <td class="n"><span class={perda > PERDE_MUITO ? 'font-semibold text-crit' : ''}>{porcento(p.cancelados, p.clientes + p.cancelados)}</span><p class="sub">{p.cancelados ? plural(p.cancelados, 'cliente', 'clientes') : ''}</p></td>
                <td><Situacao {p} /></td>
            </tr>
        {/each}
        <tr class="total">
            <td>Total · {plural(produtos.lista.length, 'produto', 'produtos')}</td>
            <td data-rotulo="Receita por mês">{reais(mensal)}</td>
            <td class="n" data-rotulo="Por ano">{reais(mensal * 12)}</td>
            <td class="n" data-rotulo="Clientes ativos">{inteiro(ativos)}</td>
            <td class="max-md:!hidden"></td>
            <td class="n" data-rotulo="Cancelaram">{plural(cancelados, 'cliente', 'clientes')}</td>
            <td class="max-md:!hidden"></td>
        </tr>
    </Tabela>
</section>
