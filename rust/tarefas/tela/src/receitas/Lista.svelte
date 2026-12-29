<script lang="ts">
    import { mesCurto, pago, quandoVence, type Grupo } from '../financeiro/lancamentos.svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { diaInteiro } from '../texto';
    import { boletoDe, deQuem, receitas, TIPOS } from './estado.svelte';
    import type { Prevista, Receita } from './tipos';

    /** `cartoes`: onde a tabela não cabe, uma receita por cartão. */
    let { grupos, cartoes }: { grupos: Grupo<Receita, Prevista>[]; cartoes: boolean } = $props();
    let edita = $derived(quadro.eu.receitas.editar);
    const marcaveis = (g: Grupo<Receita, Prevista>) => (edita ? g.itens.filter((r) => r.status === 'pendente') : []);
    /** Uma linha só já diz o valor: repetir em cima seria ruído. */
    const conta = (g: Grupo<Receita, Prevista>) => g.itens.length + (g.previstas?.length ?? 0);
    const cor = (dia: string) => (dia < receitas.hoje ? 'text-crit' : dia === receitas.hoje ? 'text-warn' : 'text-ink-mute');
    const daRevenda = (r: Receita) => (r.cliente && r.revenda ? r.revenda.nome : '');
    /** A descrição que a pessoa escreveu costuma já dizer o tipo ou o mês. */
    const sobre = (r: Receita) => [TIPOS[r.tipo], r.competencia && !r.descricao.includes(mesCurto(r.competencia)) && `ref. ${mesCurto(r.competencia)}`].filter(Boolean).join(' · ');
    function clicar(e: MouseEvent, r: Receita) {
        if ((e.target as Element).closest('a, button, label') || String(getSelection())) return;
        receitas.abrir(r.id);
    }
    const caixa = 'h-[18px] w-[18px] rounded-badge border-btn-line bg-input text-brand';
    const receber = 'h-[30px] max-md:h-11 px-3 rounded-control border border-btn-line text-[12.5px] font-semibold whitespace-nowrap text-ink-dim transition hover:border-brand hover:text-brand';
</script>

{#snippet marcar(r: Receita)}<label class="flex h-10 w-9 max-md:h-11 max-md:w-11 cursor-pointer items-center justify-center"><input type="checkbox" checked={receitas.marcadas.has(r.id)} onchange={() => receitas.marcar(r.id)} aria-label="Escolher {r.descricao}, {deQuem(r)}" class={caixa}></label>{/snippet}
{#snippet nomeDoGrupo(g: Grupo<Receita, Prevista>)}
    <span class="text-[13.5px] font-semibold {g.cor ? '' : 'text-ink'}" style={g.cor ? `color: rgb(var(--${g.cor}))` : undefined}>{g.nome}</span>
    <span class="ml-1.5 tabular text-[12.5px] font-normal text-ink-mute">{conta(g)}</span>
{/snippet}
{#snippet estado(r: Receita)}
    {const b = $derived(boletoDe(r))}
    {#if b}<Selo cor={b.cor}>{b.nome}</Selo>{:else if r.status === 'pendente' && !r.conta}<span class="text-ink-mute">Falta escolher a conta</span>{/if}
    {#if r.anexos}<span class="inline-flex items-center gap-1 align-middle text-[12px] text-ink-mute" title={r.anexos === 1 ? '1 anexo' : `${r.anexos} anexos`}><span class="h-3.5 w-3.5"><Icone nome="clipe" peso={1.6} /></span>{r.anexos}</span>{/if}
{/snippet}
{#snippet quando(r: Receita)}
    {#if r.status === 'pago'}<p class="tabular text-ink">{diaInteiro(r.pago_em ?? r.vencimento)}</p><p class="text-[11.5px] text-ink-mute">{r.pago_em ? `vencia em ${diaInteiro(r.vencimento)}` : 'sem o dia do pagamento'}</p>
    {:else}<p class="tabular text-ink">{diaInteiro(r.vencimento)}</p>{#if r.status === 'pendente'}<p class="text-[11.5px] {cor(r.vencimento)}">{quandoVence(r.vencimento, receitas.hoje)}</p>{/if}{/if}
{/snippet}
{#snippet valor(r: Receita)}
    <p class="tabular text-[14px] font-semibold {r.status === 'cancelado' ? 'text-ink-mute line-through' : 'text-ink'}">{reais(r.status === 'pago' ? pago(r) : r.valor)}</p>
    {#if r.status === 'pago' && pago(r) !== r.valor}<p class="text-[11.5px] font-normal text-ink-mute">de {reais(r.valor)}</p>{/if}
{/snippet}
{#snippet dePrevista(p: Prevista)}{p.vencimento < receitas.hoje ? `o vencimento seria ${diaInteiro(p.vencimento)}, e ainda não foi cobrada` : `vence ${quandoVence(p.vencimento, receitas.hoje).replace('vence ', '')}`}{/snippet}

{#if cartoes}
    {#each grupos as g (g.chave)}
        <section aria-label={g.nome} data-grupo={g.chave} class="min-w-0">
            <div class="flex items-baseline justify-between gap-3 px-0.5"><h2>{@render nomeDoGrupo(g)}</h2><span class="tabular text-[13px] font-semibold text-ink-dim">{reais(g.soma)}</span></div>
            {#if g.nota}<p class="px-0.5 text-[12.5px] leading-[1.45] text-ink-mute">{g.nota}</p>{/if}
            <ul class="mt-2 grid gap-2.5" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 340px), 1fr))">
                {#each g.itens as r (r.id)}
                    <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
                    <li data-receita={r.id} data-acabou-de-mudar={receitas.mudaram.has(r.id) || undefined} onclick={(e) => clicar(e, r)} class="flex min-w-0 cursor-pointer flex-col rounded-panel border bg-subtle p-3.5 transition hover:border-brand {receitas.marcadas.has(r.id) ? 'border-brand' : 'border-line'}">
                        <div class="flex min-w-0 items-start gap-3">
                            <div class="min-w-0 flex-1"><button type="button" onclick={() => receitas.abrir(r.id)} class="line-clamp-2 text-left text-[14.5px] font-semibold leading-[1.3] [overflow-wrap:anywhere]">{deQuem(r)}</button>
                                <p class="mt-0.5 line-clamp-2 text-[12.5px] leading-[1.4] text-ink-dim [overflow-wrap:anywhere]">{r.descricao}</p></div>
                            <div class="shrink-0 text-right">{@render valor(r)}</div>
                        </div>
                        <div class="mt-auto flex items-end gap-2 pt-2.5">
                            {#if edita && r.status === 'pendente'}<div class="-mb-2 -ml-3">{@render marcar(r)}</div>{/if}
                            <div class="min-w-0 flex-1 text-[12.5px]">{@render quando(r)}</div>
                            <div class="flex shrink-0 flex-col items-end gap-1.5 text-[12px]">{@render estado(r)}</div>
                        </div>
                        {#if edita && r.status === 'pendente'}<button type="button" onclick={() => (receitas.baixando = [r])} class="mt-3 w-full {receber}">Dar baixa</button>{/if}
                    </li>
                {/each}
                {#each g.previstas ?? [] as p (`${p.revenda.id}-${p.competencia}`)}
                    <li data-prevista class="flex min-w-0 items-start gap-3 rounded-panel border border-dashed border-btn-line p-3.5">
                        <div class="min-w-0 flex-1"><p class="text-[14.5px] font-medium leading-[1.3] [overflow-wrap:anywhere]">{p.revenda.nome}</p><p class="mt-0.5 text-[12.5px] leading-[1.4] {p.vencimento < receitas.hoje ? 'text-warn' : 'text-ink-mute'}">Mês {mesCurto(p.competencia)} · {@render dePrevista(p)}</p></div>
                        <p class="shrink-0 tabular text-[14px] font-medium text-ink-dim">{reais(p.valor)}</p></li>
                {/each}
            </ul>
        </section>
    {/each}
{:else}
    <section aria-label="Receitas" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
        <Tabela nome="Receitas" min={960} fixa vazio="" tem
                colunas={[...(edita ? [{ nome: '', largura: '44px' }] : []), { nome: 'Vencimento', largura: '13%' }, { nome: 'De quem', largura: '21%' }, { nome: 'Descrição', largura: '25%' }, { nome: 'Boleto e conta', largura: '14%' }, { n: 'Valor', largura: '13%' }, { nome: '', largura: '112px' }]}>
            {#each grupos as g (g.chave)}
                {const l = $derived(marcaveis(g))}
                <tr class="grupo" data-grupo={g.chave}>
                    {#if edita}<th class="marcar">{#if l.length}<label class="flex h-7 w-9 cursor-pointer items-center justify-center"><input type="checkbox" checked={l.every((r) => receitas.marcadas.has(r.id))} indeterminate={l.some((r) => receitas.marcadas.has(r.id)) && !l.every((r) => receitas.marcadas.has(r.id))} onchange={() => receitas.marcarGrupo(l)} aria-label="Escolher todas: {g.nome}" class={caixa}></label>{/if}</th>{/if}
                    <th scope="colgroup" colspan="4" class={edita ? '!pl-2' : ''}><div class="flex items-baseline gap-3"><div class="shrink-0">{@render nomeDoGrupo(g)}</div>{#if g.nota}<span class="min-w-0 truncate font-normal" title={g.nota}>{g.nota}</span>{/if}</div></th>
                    <th class="n !text-ink">{reais(g.soma)}</th><th></th>
                </tr>
                {#each g.itens as r (r.id)}
                    <tr class="meio cursor-pointer" data-receita={r.id} data-acabou-de-mudar={receitas.mudaram.has(r.id) || undefined} onclick={(e) => clicar(e, r)}>
                        {#if edita}<td class="marcar !py-0">{#if r.status === 'pendente'}{@render marcar(r)}{/if}</td>{/if}
                        <td class={edita ? '!pl-2' : ''}>{@render quando(r)}</td>
                        <td><button type="button" onclick={() => receitas.abrir(r.id)} class="line-clamp-2 text-left text-[13.5px] font-semibold leading-[1.35] text-ink [overflow-wrap:anywhere] hover:text-brand-text" title={deQuem(r)}>{deQuem(r)}</button>{#if daRevenda(r)}<p class="sub truncate" title={daRevenda(r)}>{daRevenda(r)}</p>{/if}</td>
                        <td><p class="line-clamp-2 leading-[1.4] [overflow-wrap:anywhere]" title={r.descricao}>{r.descricao}</p><p class="sub">{sobre(r)}</p></td>
                        <td><div class="flex flex-wrap items-center gap-1.5">{@render estado(r)}</div></td>
                        <td class="n">{@render valor(r)}</td>
                        <td class="n !pl-0">{#if edita && r.status === 'pendente'}<button type="button" onclick={() => (receitas.baixando = [r])} class={receber}>Dar baixa</button>{/if}</td>
                    </tr>
                {/each}
                {#each g.previstas ?? [] as p (`${p.revenda.id}-${p.competencia}`)}
                    <tr class="meio" data-prevista>
                        {#if edita}<td></td>{/if}
                        <td class={edita ? '!pl-2' : ''}><p class="tabular">{diaInteiro(p.vencimento)}</p></td>
                        <td><p class="line-clamp-2 text-[13.5px] font-medium leading-[1.35] [overflow-wrap:anywhere]" title={p.revenda.nome}>{p.revenda.nome}</p></td>
                        <td colspan="2"><p>Mensalidade do mês {mesCurto(p.competencia)}</p><p class="text-[11.5px] {p.vencimento < receitas.hoje ? 'text-warn' : 'text-ink-mute'}">{p.vencimento < receitas.hoje ? 'Já teria vencido, e ainda não foi cobrada' : 'Ainda não cobrada'}</p></td>
                        <td class="n text-[14px]">{reais(p.valor)}</td><td></td>
                    </tr>
                {/each}
            {/each}
        </Tabela>
    </section>
{/if}
