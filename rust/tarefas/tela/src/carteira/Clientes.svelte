<script lang="ts">
    import { comoDocumento, reais } from '../funil/formato';
    import Marca from '../Marca.svelte';
    import Paginas from '../monitor/Paginas.svelte';
    import Situacao from '../monitor/Situacao.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import Realce from '../Realce.svelte';
    import Selo from '../Selo.svelte';
    import { plural } from '../texto';
    import { carteira, emUso, LICENCAS, pagamentoDe, POR_PAGINA } from './estado.svelte';
    import type { Cliente } from './tipos';

    let daPagina = $derived(carteira.clientes.slice((carteira.pagina - 1) * POR_PAGINA, carteira.pagina * POR_PAGINA));
    const licencas = (c: Cliente) => emUso(c).reduce((n, u) => n + (u.valor ?? 0), 0);
    let somaDasLicencas = $derived(carteira.clientes.reduce((n, c) => n + licencas(c), 0));
    let somaDosContratos = $derived(carteira.clientes.reduce((n, c) => n + (c.valor ?? 0), 0));
    /** Duas linhas de sistema por cliente: a terceira esticaria a tabela inteira. */
    const CABEM = 2;
</script>

<section aria-label="Clientes" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
    <Tabela nome="Clientes" min={1120} fixa colunas={[{ nome: 'Cliente', largura: '23%' }, { nome: 'Revenda', largura: '15%' }, { nome: 'Sistemas e licenças', largura: '30%' }, { n: 'Licenças', largura: '9%' }, { n: 'Contrato', largura: '10%' }, { nome: 'Pagamento', largura: '13%' }]} tem={daPagina.length > 0} vazio="Nenhum cliente com estes filtros.">
        {#each daPagina as c (c.id)}
            {const usos = $derived(emUso(c))}
            {const pagamento = $derived(pagamentoDe(c))}
            {const soma = $derived(licencas(c))}
            <tr class="cursor-pointer {c.ativo ? '' : 'apagada'}" data-cliente={c.id} data-acabou-de-mudar={carteira.mudaram.has(`c${c.id}`) || undefined}
                onclick={(e) => { if (!(e.target as Element).closest('a, button') && !String(getSelection())) carteira.abrirCliente(c.id); }}>
                <td>
                    <button type="button" onclick={() => carteira.abrirCliente(c.id)} class="nome max-w-full text-left [overflow-wrap:anywhere] hover:text-brand-text"><Realce texto={c.nome} termo={carteira.termo} /></button>
                    <p class="sub tabular [overflow-wrap:anywhere]">{c.documento ? comoDocumento(c.documento) : 'Sem documento'}{#if c.cidade}&nbsp;· {c.cidade}{c.uf ? `/${c.uf}` : ''}{/if}{#if !c.ativo}&nbsp;· <strong class="font-semibold text-ink-dim">Inativo</strong>{/if}</p>
                </td>
                <td>{#if c.revenda_nome}<span class="[overflow-wrap:anywhere]">{c.revenda_nome}</span>{:else}<span class="text-warn">Sem revenda</span>{/if}</td>
                <td>
                    {#each usos.slice(0, CABEM) as u (u.sistema)}
                        {const s = $derived(quadro.sistema(u.sistema))}
                        <div class="flex min-w-0 items-center gap-2 max-md:flex-wrap max-md:justify-end max-md:gap-y-1 [&+div]:mt-1.5" title="{s?.nome}: {carteira.situacao(u)}{carteira.prazo(u) ? ` · ${carteira.prazo(u)}` : ''}">
                            <Marca sistema={s} /><span class="shrink-0"><Situacao tom={LICENCAS[u.licenca].cor as 'crit'} texto={carteira.situacao(u)} /></span>
                            <span class="min-w-0 truncate text-[12px] text-ink-mute">{carteira.prazo(u) || s?.nome}</span>
                        </div>
                    {:else}<span class="text-ink-mute">Nenhum</span>{/each}
                    {#if usos.length > CABEM}<p class="sub mt-1.5" title={usos.slice(CABEM).map((u) => quadro.sistema(u.sistema)?.nome).join(', ')}>e mais {usos.length - CABEM}</p>{/if}
                </td>
                <td class="n">{soma ? reais(soma) : '—'}</td>
                <td class="n">{#if c.contrato}{c.valor === null ? '—' : reais(c.valor)}<p class="sub">todo dia {c.vence_dia ?? '—'}</p>{:else}<span class="text-ink-mute">Avulso</span>{/if}</td>
                <td><Selo cor={pagamento.cor}>{pagamento.rotulo}</Selo></td>
            </tr>
        {/each}
        {#if daPagina.length}
            <tr class="total">
                <td colspan="3">{carteira.quantos ? 'Total do que está filtrado' : 'Total'} · {plural(carteira.clientes.length, 'cliente', 'clientes')}</td>
                <td class="n" data-rotulo="Licenças">{reais(somaDasLicencas)}</td>
                <td class="n" data-rotulo="Contrato">{reais(somaDosContratos)}</td>
                <td></td>
            </tr>
        {/if}
    </Tabela>
</section>
<Paginas trocar={(p) => carteira.filtrar(p)} pagina={carteira.pagina} por={POR_PAGINA} total={carteira.clientes.length} nome="clientes" />
