<script lang="ts">
    import { mesCurto, pago, quandoVence, type Grupo } from '../financeiro/lancamentos.svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import { diaInteiro } from '../texto';
    import { mesFalado } from '../faturamento/estado.svelte';
    import { despesas } from './estado.svelte';
    import type { Despesa, Prevista } from './tipos';

    /** `cartoes`: onde a tabela não cabe, uma despesa por cartão. */
    let { grupos, cartoes }: { grupos: Grupo<Despesa, Prevista>[]; cartoes: boolean } = $props();
    let edita = $derived(quadro.eu.despesas.editar);
    let lanca = $derived(quadro.eu.despesas.incluir);
    const marcaveis = (g: Grupo<Despesa, Prevista>) => (edita ? g.itens.filter((r) => r.status === 'em_aberto') : []);
    const quantos = (g: Grupo<Despesa, Prevista>) => g.itens.length + (g.previstas?.length ?? 0);
    const cor = (dia: string) => (dia < despesas.hoje ? 'text-crit' : dia === despesas.hoje ? 'text-warn' : 'text-ink-mute');
    const chave = (p: Prevista) => `${p.recorrente}-${p.competencia}`;
    /** Só dá para lançar todas juntas quando são todas do mesmo mês. */
    const mesDas = (g: Grupo<Despesa, Prevista>) => (g.previstas && g.previstas.length > 1 && new Set(g.previstas.map((p) => p.competencia)).size === 1 ? g.previstas[0]!.competencia : null);

    let lancando = $state('');
    async function lancar(qual: string, mes: string, l: Prevista[]) {
        if (lancando) return;
        lancando = qual;
        await despesas.lancar(mes, l.map((p) => p.recorrente));
        lancando = '';
    }
    function clicar(e: MouseEvent, abrir: () => void) {
        if ((e.target as Element).closest('a, button, label') || String(getSelection())) return;
        abrir();
    }
    const caixa = 'h-[18px] w-[18px] rounded-badge border-btn-line bg-input text-brand';
    const acao = 'h-[30px] max-md:h-11 px-3 rounded-control border border-btn-line text-[12.5px] font-semibold whitespace-nowrap text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60';
</script>

{#snippet marcar(r: Despesa)}<label class="flex h-10 w-9 max-md:h-11 max-md:w-11 cursor-pointer items-center justify-center"><input type="checkbox" checked={despesas.marcadas.has(r.id)} onchange={() => despesas.marcar(r.id)} aria-label="Escolher {r.descricao}, vencimento {diaInteiro(r.vencimento)}" class={caixa}></label>{/snippet}
{#snippet nomeDoGrupo(g: Grupo<Despesa, Prevista>)}
    <span class="text-[13.5px] font-semibold {g.cor ? '' : 'text-ink'}" style={g.cor ? `color: rgb(var(--${g.cor}))` : undefined}>{g.nome}</span>
    <span class="ml-1.5 tabular text-[12.5px] font-normal text-ink-mute">{quantos(g)}</span>
{/snippet}
{#snippet todoMes()}<span class="inline-flex shrink-0 items-center gap-1 whitespace-nowrap"><span class="h-3 w-3"><Icone nome="repete" peso={1.8} /></span>Todo mês</span>{/snippet}
{#snippet deQuem(r: Despesa | Prevista, repete: boolean)}
    {#if r.fornecedor || repete}<span class="flex min-w-0 items-center gap-1.5">{#if repete}{@render todoMes()}{/if}{#if repete && r.fornecedor}<span aria-hidden="true">·</span>{/if}{#if r.fornecedor}<span class="min-w-0 truncate" title={r.fornecedor.nome}>{r.fornecedor.nome}</span>{/if}</span>{/if}
{/snippet}
{#snippet pagamento(r: Despesa)}
    {#if r.status === 'pago' && !r.conta}Fora do Caixa{:else if r.status === 'em_aberto' && !r.conta}Falta escolher a conta{:else}{despesas.conta(r.conta)?.nome ?? ''}{/if}
{/snippet}
{#snippet clipe(r: Despesa)}{#if r.anexos}<span class="inline-flex shrink-0 items-center gap-1 align-middle text-[12px] text-ink-mute" title={r.anexos === 1 ? '1 anexo' : `${r.anexos} anexos`}><span class="h-3.5 w-3.5"><Icone nome="clipe" peso={1.6} /></span>{r.anexos}</span>{/if}{/snippet}
{#snippet quando(r: Despesa)}
    {#if r.status === 'pago'}<p class="tabular text-ink">{diaInteiro(r.pago_em ?? r.vencimento)}</p><p class="text-[11.5px] text-ink-mute">{r.pago_em ? `vencia em ${diaInteiro(r.vencimento)}` : 'sem o dia do pagamento'}</p>
    {:else}<p class="tabular text-ink">{diaInteiro(r.vencimento)}</p>{#if r.status === 'em_aberto'}<p class="text-[11.5px] {cor(r.vencimento)}">{quandoVence(r.vencimento, despesas.hoje)}</p>{/if}{/if}
{/snippet}
{#snippet valor(r: Despesa)}
    <p class="tabular text-[14px] font-semibold {r.status === 'cancelado' ? 'text-ink-mute line-through' : 'text-ink'}">{reais(r.status === 'pago' ? pago(r) : r.valor)}</p>
    {#if r.status === 'pago' && pago(r) !== r.valor}<p class="text-[11.5px] font-normal text-ink-mute">de {reais(r.valor)}</p>{/if}
{/snippet}
{#snippet botaoDeLancar(p: Prevista, largo = '')}{#if lanca}<button type="button" onclick={() => lancar(chave(p), p.competencia, [p])} disabled={!!lancando} aria-label="Lançar {p.descricao} de {mesCurto(p.competencia)}" class="{largo} {acao}">{lancando === chave(p) ? 'Lançando…' : 'Lançar'}</button>{/if}{/snippet}
{#snippet lancarTodas(g: Grupo<Despesa, Prevista>)}
    {const mes = $derived(mesDas(g))}
    {#if lanca && mes}<button type="button" onclick={() => lancar('todas', mes, g.previstas!)} disabled={!!lancando} class="shrink-0 whitespace-nowrap text-[12.5px] max-md:min-h-11 font-semibold text-brand-text underline-offset-4 hover:underline disabled:opacity-60">{lancando === 'todas' ? 'Lançando…' : `Lançar as ${g.previstas!.length} de ${mesFalado(mes).split(' ')[0]}`}</button>{/if}
{/snippet}

{#if cartoes}
    {#each grupos as g (g.chave)}
        <section aria-label={g.nome} data-grupo={g.chave} class="min-w-0">
            <div class="flex items-baseline justify-between gap-3 px-0.5"><h2>{@render nomeDoGrupo(g)}</h2><span class="tabular text-[13px] font-semibold text-ink-dim">{reais(g.soma)}</span></div>
            {#if g.nota}<div class="flex flex-wrap items-center gap-x-3 px-0.5"><p class="text-[12.5px] leading-[1.45] text-ink-mute">{g.nota}</p>{@render lancarTodas(g)}</div>{/if}
            <ul class="mt-2 grid gap-2.5" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 340px), 1fr))">
                {#each g.itens as r (r.id)}
                    <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
                    <li data-despesa={r.id} data-acabou-de-mudar={despesas.mudaram.has(r.id) || undefined} onclick={(e) => clicar(e, () => despesas.abrir(r.id))} class="flex min-w-0 cursor-pointer flex-col rounded-panel border bg-subtle p-3.5 transition hover:border-brand {despesas.marcadas.has(r.id) ? 'border-brand' : 'border-line'}">
                        <div class="flex min-w-0 items-start gap-3">
                            <div class="min-w-0 flex-1"><button type="button" onclick={() => despesas.abrir(r.id)} class="line-clamp-2 text-left text-[14.5px] font-semibold leading-[1.3] [overflow-wrap:anywhere]">{r.descricao}</button>
                                <div class="mt-0.5 text-[12.5px] leading-[1.4] text-ink-dim">{@render deQuem(r, r.repete)}</div></div>
                            <div class="shrink-0 text-right">{@render valor(r)}</div>
                        </div>
                        <div class="mt-auto flex items-end gap-2 pt-2.5">
                            {#if edita && r.status === 'em_aberto'}<div class="-mb-2 -ml-3">{@render marcar(r)}</div>{/if}
                            <div class="min-w-0 flex-1 text-[12.5px]">{@render quando(r)}</div>
                            <div class="flex min-w-0 max-w-[50%] flex-col items-end gap-1 text-[12px] text-ink-mute">{@render clipe(r)}<span class="max-w-full truncate">{despesas.categoria(r.categoria)?.nome ?? ''}</span></div>
                        </div>
                        {#if edita && r.status === 'em_aberto'}<button type="button" onclick={() => (despesas.baixando = [r])} class="mt-3 w-full {acao}">Dar baixa</button>{/if}
                    </li>
                {/each}
                {#each g.previstas ?? [] as p (chave(p))}
                    <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
                    <li data-prevista onclick={(e) => clicar(e, () => despesas.abrirFixa(p.recorrente))} class="flex min-w-0 cursor-pointer flex-col rounded-panel border border-dashed border-btn-line p-3.5 transition hover:border-brand">
                        <div class="flex min-w-0 items-start gap-3">
                            <div class="min-w-0 flex-1"><button type="button" onclick={() => despesas.abrirFixa(p.recorrente)} class="line-clamp-2 text-left text-[14.5px] font-medium leading-[1.3] [overflow-wrap:anywhere]">{p.descricao}</button>{#if p.fornecedor}<p class="mt-0.5 truncate text-[12.5px] text-ink-dim">{p.fornecedor.nome}</p>{/if}
                                <p class="mt-1.5 text-[12.5px] leading-[1.4] {p.vencimento < despesas.hoje ? 'text-warn' : 'text-ink-mute'}">{p.vencimento < despesas.hoje ? 'Já teria vencido em' : 'Vence em'} {diaInteiro(p.vencimento)}</p></div>
                            <p class="shrink-0 tabular text-[14px] font-medium text-ink-dim">{reais(p.valor)}</p>
                        </div>
                        {@render botaoDeLancar(p, 'mt-3 w-full')}</li>
                {/each}
            </ul>
        </section>
    {/each}
{:else}
    <section aria-label="Despesas" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
        <Tabela nome="Despesas" min={960} fixa vazio="" tem
                colunas={[...(edita ? [{ nome: '', largura: '44px' }] : []), { nome: 'Vencimento', largura: '13%' }, { nome: 'Despesa', largura: '30%' }, { nome: 'Categoria', largura: '18%' }, { nome: 'Pagamento', largura: '14%' }, { n: 'Valor', largura: '12%' }, { nome: '', largura: '112px' }]}>
            {#each grupos as g (g.chave)}
                {const l = $derived(marcaveis(g))}
                <tr class="grupo" data-grupo={g.chave}>
                    {#if edita}<th class="marcar">{#if l.length}<label class="flex h-7 w-9 cursor-pointer items-center justify-center"><input type="checkbox" checked={l.every((r) => despesas.marcadas.has(r.id))} indeterminate={l.some((r) => despesas.marcadas.has(r.id)) && !l.every((r) => despesas.marcadas.has(r.id))} onchange={() => despesas.marcarGrupo(l)} aria-label="Escolher todas: {g.nome}" class={caixa}></label>{/if}</th>{/if}
                    <th scope="colgroup" colspan="4" class={edita ? '!pl-2' : ''}><div class="flex items-baseline gap-3"><div class="shrink-0">{@render nomeDoGrupo(g)}</div>{#if g.nota}<span class="min-w-0 truncate font-normal" title={g.nota}>{g.nota}</span>{/if}{@render lancarTodas(g)}</div></th>
                    <th class="n !text-ink">{reais(g.soma)}</th><th></th>
                </tr>
                {#each g.itens as r (r.id)}
                    <tr class="meio cursor-pointer" data-despesa={r.id} data-acabou-de-mudar={despesas.mudaram.has(r.id) || undefined} onclick={(e) => clicar(e, () => despesas.abrir(r.id))}>
                        {#if edita}<td class="marcar !py-0">{#if r.status === 'em_aberto'}{@render marcar(r)}{/if}</td>{/if}
                        <td class={edita ? '!pl-2' : ''}>{@render quando(r)}</td>
                        <td><div class="flex min-w-0 items-start gap-2"><button type="button" onclick={() => despesas.abrir(r.id)} class="line-clamp-2 min-w-0 text-left text-[13.5px] font-semibold leading-[1.35] text-ink [overflow-wrap:anywhere] hover:text-brand-text" title={r.descricao}>{r.descricao}</button>{@render clipe(r)}</div><div class="sub">{@render deQuem(r, r.repete)}</div></td>
                        <td>{#if r.categoria}{const c = $derived(despesas.categoria(r.categoria))}<p class="truncate" title={c?.nome}>{c?.nome}</p><p class="sub truncate" title={c?.grupo}>{c?.grupo}</p>{:else}<p class="text-ink-mute">Sem categoria</p>{/if}</td>
                        <td>{#if r.forma}<p class="truncate first-letter:uppercase" title={r.forma}>{r.forma}</p>{/if}<p class="sub truncate">{@render pagamento(r)}</p></td>
                        <td class="n">{@render valor(r)}</td>
                        <td class="n !pl-0">{#if edita && r.status === 'em_aberto'}<button type="button" onclick={() => (despesas.baixando = [r])} class={acao}>Dar baixa</button>{/if}</td>
                    </tr>
                {/each}
                {#each g.previstas ?? [] as p (chave(p))}
                    <tr class="meio cursor-pointer" data-prevista onclick={(e) => clicar(e, () => despesas.abrirFixa(p.recorrente))}>
                        {#if edita}<td></td>{/if}
                        <td class={edita ? '!pl-2' : ''}><p class="tabular">{diaInteiro(p.vencimento)}</p>{#if p.vencimento < despesas.hoje}<p class="text-[11.5px] text-warn">já teria vencido</p>{/if}</td>
                        <td><button type="button" onclick={() => despesas.abrirFixa(p.recorrente)} class="line-clamp-2 text-left text-[13.5px] font-medium leading-[1.35] [overflow-wrap:anywhere] hover:text-brand-text" title={p.descricao}>{p.descricao}</button><div class="sub">{@render deQuem(p, true)}</div></td>
                        <td><p class="truncate">{despesas.categoria(p.categoria)?.nome ?? ''}</p></td>
                        <td class="text-ink-mute">Ainda não lançada</td>
                        <td class="n text-[14px]">{reais(p.valor)}</td><td class="n !pl-0">{@render botaoDeLancar(p)}</td>
                    </tr>
                {/each}
            {/each}
        </Tabela>
    </section>
{/if}
