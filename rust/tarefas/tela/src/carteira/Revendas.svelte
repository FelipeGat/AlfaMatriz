<script lang="ts">
    import { comoDocumento, comoTelefone, reais } from '../funil/formato';
    import Marca from '../Marca.svelte';
    import Paginas from '../monitor/Paginas.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import Realce from '../Realce.svelte';
    import Selo from '../Selo.svelte';
    import { plural } from '../texto';
    import { carteira, POR_PAGINA } from './estado.svelte';
    import Variacao from './Variacao.svelte';

    let daPagina = $derived(carteira.revendas.slice((carteira.pagina - 1) * POR_PAGINA, carteira.pagina * POR_PAGINA));
    let clientes = $derived(carteira.revendas.reduce((n, r) => n + r.clientes, 0));
    let mensal = $derived(carteira.revendas.reduce((n, r) => n + r.mensal, 0));
</script>

<section aria-label="Revendas" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
    <Tabela nome="Revendas" min={1000} fixa colunas={[{ nome: 'Revenda', largura: '26%' }, { nome: 'Contato', largura: '24%' }, { n: 'Clientes ativos', largura: '11%' }, { n: 'Receita do mês', largura: '13%' }, { nome: 'Sistemas', largura: '13%' }, { nome: 'Situação', largura: '13%' }]} tem={daPagina.length > 0} vazio="Nenhuma revenda com estes filtros.">
        {#each daPagina as r (r.id)}
            <tr class="cursor-pointer {r.ativo ? '' : 'apagada'}" data-revenda={r.id} data-acabou-de-mudar={carteira.mudaram.has(`r${r.id}`) || undefined}
                onclick={(e) => { if (!(e.target as Element).closest('a, button') && !String(getSelection())) carteira.abrirRevenda(r.id); }}>
                <td>
                    <button type="button" onclick={() => carteira.abrirRevenda(r.id)} class="nome max-w-full text-left [overflow-wrap:anywhere] hover:text-brand-text"><Realce texto={r.nome} termo={carteira.termo} /></button>
                    <p class="sub tabular">{r.cnpj ? comoDocumento(r.cnpj) : 'Sem CNPJ'}</p>
                </td>
                <td>{#if r.contato || r.email || r.telefone}<p class="[overflow-wrap:anywhere]">{r.contato ?? r.email ?? comoTelefone(r.telefone!)}</p>
                    <p class="sub [overflow-wrap:anywhere]">{[r.contato && r.email, (r.contato || r.email) && r.telefone && comoTelefone(r.telefone)].filter(Boolean).join(' · ')}</p>{:else}<span class="text-ink-mute">Sem contato</span>{/if}</td>
                <td class="n">{#if r.clientes && quadro.eu.clientes.ler}<button type="button" onclick={() => carteira.trocarAba('clientes', { revenda: String(r.id) })} aria-label="Ver os clientes de {r.nome}" title="Ver os clientes desta revenda" class="font-semibold text-brand-text underline-offset-4 hover:underline max-md:-my-3 max-md:inline-block max-md:py-3">{r.clientes}</button>{:else}{r.clientes}{/if}
                    {#if r.inativos}<p class="sub">{plural(r.inativos, 'inativo', 'inativos')}</p>{/if}</td>
                <td class="n">{r.mensal ? reais(r.mensal) : '—'}<p class="sub"><Variacao agora={r.mensal} antes={r.mensal_antes} /></p></td>
                <td>{#if r.sistemas.length}<span class="flex flex-wrap gap-1.5">{#each r.sistemas as s (s)}<Marca sistema={quadro.sistema(s)} />{/each}</span>{:else}<span class="text-ink-mute">Nenhum</span>{/if}</td>
                <td><Selo cor={r.ativo ? 'good' : null}>{r.ativo ? 'Ativa' : 'Inativa'}</Selo>{#if r.em_atraso}<p class="mt-1 text-[12px] font-medium text-crit">{plural(r.em_atraso, 'cobrança atrasada', 'cobranças atrasadas')}</p>{/if}</td>
            </tr>
        {/each}
        {#if daPagina.length}
            <tr class="total">
                <td colspan="2">{carteira.quantos ? 'Total do que está filtrado' : 'Total'} · {plural(carteira.revendas.length, 'revenda', 'revendas')}</td>
                <td class="n" data-rotulo="Clientes ativos">{clientes}</td>
                <td class="n" data-rotulo="Receita do mês">{reais(mensal)}</td>
                <td colspan="2"></td>
            </tr>
        {/if}
    </Tabela>
</section>
<Paginas trocar={(p) => carteira.filtrar(p)} pagina={carteira.pagina} por={POR_PAGINA} total={carteira.revendas.length} nome="revendas" />
