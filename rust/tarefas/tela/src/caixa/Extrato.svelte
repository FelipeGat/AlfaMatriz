<script lang="ts">
    import { nomeDoMes } from '../financeiro/periodo.svelte';
    import Icone from '../Icone.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { diaInteiro } from '../texto';
    import { caixa, comSinal, falado } from './estado.svelte';
    import type { Movimento } from './tipos';

    /** `cartoes`: onde a tabela não cabe, um lançamento por linha solta. */
    let { cartoes }: { cartoes: boolean } = $props();
    let variasContas = $derived(caixa.contas.length > 1);
    let variosMeses = $derived(caixa.grupos.length > 1);
    let desfaz = $derived(quadro.eu.caixa.excluir && caixa.itens.some((m) => m.tipo === 'ajuste'));
    /** O acerto que espera o segundo clique. */
    let desfazendo = $state<number | null>(null);
    let indo = $state(false);
    async function desfazer(m: Movimento) {
        if (indo) return;
        if (desfazendo !== m.id) return void (desfazendo = m.id);
        indo = true;
        await caixa.mandar('DELETE', `acertos/${m.id}`);
        indo = false;
        desfazendo = null;
    }
    function clicar(e: MouseEvent, m: Movimento) {
        if (!m.origem || (e.target as Element).closest('a, button') || String(getSelection())) return;
        caixa.abrirOrigem(m);
    }
    const ONDE = { receitas: 'a receita', despesas: 'a despesa' };
</script>

{#snippet nome(m: Movimento)}
    {#if m.origem}<button type="button" onclick={() => caixa.abrirOrigem(m)} title="Abrir {ONDE[m.origem.tela]}: {m.descricao}" class="line-clamp-2 text-left text-[13.5px] max-md:text-[14px] font-semibold leading-[1.35] text-ink [overflow-wrap:anywhere] hover:text-brand-text">{m.descricao}</button>
    {:else}<p class="line-clamp-2 text-[13.5px] max-md:text-[14px] font-semibold leading-[1.35] text-ink [overflow-wrap:anywhere]" title={m.descricao}>{m.descricao}</p>{/if}
{/snippet}
{#snippet acerto(m: Movimento)}{#if m.tipo === 'ajuste'}<Selo>Acerto</Selo>{:else if m.tipo === 'transferencia'}<Selo>Transferência</Selo>{/if}{/snippet}
{#snippet botaoDeDesfazer(m: Movimento)}
    {#if quadro.eu.caixa.excluir && m.tipo === 'ajuste'}
        <button type="button" onclick={() => desfazer(m)} onblur={() => { if (!indo) desfazendo = null; }} disabled={indo} aria-label={desfazendo === m.id ? `Confirmar: desfazer ${m.descricao}` : `Desfazer ${m.descricao}`} title="Desfazer o acerto"
                class="inline-flex h-[30px] max-md:h-11 items-center justify-center gap-1.5 rounded-control border px-2 text-[12px] font-semibold whitespace-nowrap transition disabled:opacity-60 {desfazendo === m.id ? 'border-crit text-crit hover:bg-crit-tint' : 'border-transparent text-ink-mute hover:text-crit'}">{#if desfazendo === m.id}{indo ? 'Desfazendo…' : 'Desfazer?'}{:else}<span class="h-4 w-4"><Icone nome="lixo" peso={1.7} /></span>{/if}</button>
    {/if}
{/snippet}
{#snippet valor(m: Movimento)}<span class="tabular text-[14px] font-semibold {m.valor > 0 && m.tipo === 'entrada' ? 'text-good' : 'text-ink'}">{comSinal(m.valor)}</span>{/snippet}

{#if cartoes}
    {#each caixa.grupos as g (g.mes)}
        <section aria-label={nomeDoMes(g.mes)} data-grupo={g.mes} class="min-w-0">
            {#if variosMeses}<div class="mb-2 flex items-baseline justify-between gap-3 px-0.5"><h2 class="text-[13.5px] font-semibold">{nomeDoMes(g.mes)}<span class="ml-1.5 tabular text-[12.5px] font-normal text-ink-mute">{g.itens.length}</span></h2><span class="tabular text-[13px] font-semibold text-ink-dim">{comSinal(g.soma)}</span></div>{/if}
            <ul class="overflow-hidden rounded-panel border border-line bg-subtle divide-y divide-[color:var(--rule)]">
                {#each g.itens as m (m.id)}
                    <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
                    <li data-movimento={m.id} data-acabou-de-mudar={caixa.mudaram.has(m.id) || undefined} onclick={(e) => clicar(e, m)} class="px-3.5 py-3 transition {m.origem ? 'cursor-pointer hover:bg-chip' : ''}">
                        <div class="flex min-w-0 items-start gap-3"><div class="min-w-0 flex-1">{@render nome(m)}{#if m.origem?.nome}<p class="truncate text-[12.5px] text-ink-dim">{m.origem.nome}</p>{/if}</div><div class="shrink-0 text-right">{@render valor(m)}</div></div>
                        <div class="mt-1 flex min-w-0 items-center gap-2 text-[12px] text-ink-mute"><span class="shrink-0 tabular">{diaInteiro(m.data)}</span>{@render acerto(m)}{#if variasContas}<span class="min-w-0 truncate">{caixa.conta(m.conta)?.nome}</span>{/if}<span class="ml-auto shrink-0 tabular">saldo {falado(m.saldo)}</span>{#if m.tipo === 'ajuste'}<span class="-my-3 -mr-2">{@render botaoDeDesfazer(m)}</span>{/if}</div>
                    </li>
                {/each}
            </ul>
        </section>
    {/each}
{:else}
    <section aria-label="Extrato" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
        <Tabela nome="Extrato" min={860} fixa vazio="" tem
                colunas={[{ nome: 'Dia', largura: '12%' }, { nome: 'Lançamento', largura: variasContas ? '40%' : '56%' }, ...(variasContas ? [{ nome: 'Conta', largura: '18%' }] : []), { n: 'Valor', largura: '15%' }, { n: variasContas ? 'Saldo da conta' : 'Saldo', largura: '15%' }, ...(desfaz ? [{ nome: '', largura: '116px' }] : [])]}>
            {#each caixa.grupos as g (g.mes)}
                {#if variosMeses}<tr class="grupo" data-grupo={g.mes}><th scope="colgroup" colspan={variasContas ? 3 : 2}><span class="text-[13.5px] font-semibold text-ink">{nomeDoMes(g.mes)}</span><span class="ml-1.5 tabular text-[12.5px] font-normal text-ink-mute">{g.itens.length}</span></th><th class="n !text-ink">{comSinal(g.soma)}</th><th colspan={desfaz ? 2 : 1}></th></tr>{/if}
                {#each g.itens as m, i (m.id)}
                    <tr class="meio {m.origem ? 'cursor-pointer' : ''}" data-movimento={m.id} data-acabou-de-mudar={caixa.mudaram.has(m.id) || undefined} onclick={(e) => clicar(e, m)}>
                        <!-- O dia só se lê no primeiro lançamento dele. -->
                        <td class="tabular {g.itens[i - 1]?.data === m.data ? '' : 'text-ink'}"><span class={g.itens[i - 1]?.data === m.data ? 'opacity-55' : ''}>{diaInteiro(m.data)}</span></td>
                        <td><div class="flex min-w-0 items-center gap-2"><div class="min-w-0">{@render nome(m)}</div>{@render acerto(m)}</div>{#if m.origem?.nome}<p class="sub truncate" title={m.origem.nome}>{m.origem.nome}</p>{/if}</td>
                        {#if variasContas}<td><p class="truncate" title={caixa.conta(m.conta)?.nome}>{caixa.conta(m.conta)?.nome}</p></td>{/if}
                        <td class="n">{@render valor(m)}</td>
                        <td class="n text-[13px] {m.saldo < 0 ? 'text-crit' : ''}">{falado(m.saldo)}</td>
                        {#if desfaz}<td class="n !py-1 !pl-0">{@render botaoDeDesfazer(m)}</td>{/if}
                    </tr>
                {/each}
            {/each}
        </Tabela>
    </section>
{/if}
