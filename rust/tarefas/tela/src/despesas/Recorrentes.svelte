<script lang="ts">
    import { mesCurto, quandoVence } from '../financeiro/lancamentos.svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import Selo from '../Selo.svelte';
    import { diaEMes, plural } from '../texto';
    import { despesas, mesesAte, venceEm, type GrupoDeRecorrentes } from './estado.svelte';
    import type { Recorrente } from './tipos';

    let largura = $state(0);
    let campo = $state<HTMLInputElement>();
    let cartoes = $derived(largura > 0 && largura < 1000);
    let numeros = $derived.by((): Numero[] => {
        const { vigentes, porMes, emDozeMeses, proximaAAcabar: fim, atual } = despesas;
        const doMes = despesas.dados!.recorrentes.flatMap((x) => (x.deste_mes && x.deste_mes.status !== 'cancelado' ? [x.deste_mes] : []));
        const paga = doMes.filter((d) => d.status === 'pago').reduce((n, d) => n + d.valor, 0);
        const falta = doMes.filter((d) => d.status === 'em_aberto').reduce((n, d) => n + d.valor, 0) + despesas.dados!.recorrentes.filter(despesas.faltaLancar).reduce((n, x) => n + x.valor, 0);
        return [
            { rotulo: 'Por mês', valor: reais(porMes), detalhe: vigentes.length ? plural(vigentes.length, 'recorrente ativa', 'recorrentes ativas') : 'nenhuma ativa' },
            { rotulo: 'Falta pagar neste mês', valor: reais(falta), detalhe: paga ? `${reais(paga)} já pagos` : 'nada pago ainda' },
            { rotulo: 'Nos próximos 12 meses', valor: reais(emDozeMeses), detalhe: 'com este mês, e já sem as que acabam antes' },
            fim ? { rotulo: 'A próxima a acabar', valor: mesCurto(fim.fim!), detalhe: `${fim.descricao.length > 40 ? `${fim.descricao.slice(0, 38).trimEnd()}…` : fim.descricao}, ${reais(fim.valor)}` } : { rotulo: 'A próxima a acabar', valor: '—', detalhe: `nenhuma acaba até ${mesCurto(`${Number(atual.slice(0, 4)) + 1}${atual.slice(4)}`)}` },
        ];
    });
    const ateQuando = (x: Recorrente) => {
        if (x.inicio.slice(0, 7) > despesas.atual) return `começa em ${mesCurto(x.inicio)}`;
        if (!x.fim) return 'sem data para acabar';
        if (x.fim.slice(0, 7) < despesas.atual) return `acabou em ${mesCurto(x.fim)}`;
        const n = mesesAte(despesas.atual, x.fim);
        return `até ${mesCurto(x.fim)}${x.ativa ? `, ${n === 1 ? 'é a última' : `faltam ${n}`}` : ''}`;
    };
    const ESTADOS = { pago: ['Paga', 'good'], em_aberto: ['Em aberto', 'brand-text'], cancelado: ['Cancelada', null] } as const;
    function clicar(e: MouseEvent, x: Recorrente) {
        if ((e.target as Element).closest('a, button, label') || String(getSelection())) return;
        despesas.abrirFixa(x.id);
    }
    const dica = 'Buscar recorrente, fornecedor ou valor';
</script>

{#snippet nomeDoGrupo(g: GrupoDeRecorrentes)}<span class="text-[13.5px] font-semibold text-ink">{g.nome}</span><span class="ml-1.5 tabular text-[12.5px] font-normal text-ink-mute">{g.itens.length}</span>{/snippet}
{#snippet esteMes(x: Recorrente)}
    {const d = $derived(x.deste_mes)}
    {#if d}
        {const atrasada = $derived(d.status === 'em_aberto' && d.vencimento < despesas.hoje)}
        <button type="button" onclick={() => despesas.abrir(d.id)} title="Abrir a conta deste mês" class="flex max-w-full flex-wrap items-center gap-x-2 gap-y-0.5 text-left text-[12px] max-md:min-h-11 underline-offset-4 hover:underline"><Selo cor={atrasada ? 'crit' : ESTADOS[d.status][1]}>{atrasada ? 'Em atraso' : ESTADOS[d.status][0]}</Selo>
            {#if d.status === 'em_aberto'}<span class="text-ink-mute">{quandoVence(d.vencimento, despesas.hoje)}</span>{:else if d.status === 'pago' && d.valor !== x.valor}<span class="tabular text-ink-mute">{reais(d.valor)}</span>{/if}</button>
    {:else if despesas.faltaLancar(x)}<div class="flex flex-wrap items-center gap-x-2 text-[12px]"><Selo>Prevista</Selo><span class="text-ink-mute">dia {diaEMes(venceEm(despesas.atual, x.dia))}</span></div>
    {:else}<span class="text-ink-mute">—</span>{/if}
{/snippet}

<label class="shrink-0 flex items-center gap-2 h-9 max-md:h-11 md:max-w-[340px] pl-3 pr-1.5 rounded-control bg-input border text-ink-faint focus-within:border-brand transition {despesas.termo ? 'border-brand' : 'border-btn-line'}">
    <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
    <input type="search" bind:this={campo} value={despesas.pedido.busca ?? ''} oninput={(e) => despesas.filtrar({ busca: e.currentTarget.value || undefined })} aria-label={dica} placeholder={dica} autocomplete="off"
           class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[14px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
    {#if despesas.pedido.busca}<button type="button" onclick={() => { despesas.filtrar({ busca: undefined }); campo?.focus(); }} aria-label="Limpar a busca" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
</label>
<div bind:clientWidth={largura} data-corpo-das-recorrentes data-corpo-do-financeiro class="pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0">
    {#if despesas.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {despesas.erro}</p>{/if}
    <Numeros lista={numeros} />
    {#if !despesas.gruposDeRecorrentes.length}
        <div class="flex flex-col items-center justify-center gap-2 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
            <p class="text-[15px] font-medium">{despesas.termo ? 'Nenhuma recorrente com essa busca' : 'Nada se repete todo mês ainda'}</p>
            {#if despesas.termo}<button type="button" onclick={() => despesas.filtrar({ busca: undefined })} class="text-[13px] max-md:min-h-11 font-semibold text-brand-text underline-offset-4 hover:underline">Limpar a busca</button>
            {:else}<p class="max-w-[420px] text-[13px] leading-[1.5] text-ink-mute">Aluguel, internet, contador: cadastre uma vez, e a conta entra sozinha todo dia 1º.</p>{/if}
        </div>
    {:else if cartoes}
        {#each despesas.gruposDeRecorrentes as g (g.chave)}
            <section aria-label={g.nome} data-grupo={g.chave} class="min-w-0">
                <div class="flex items-baseline justify-between gap-3 px-0.5"><h2>{@render nomeDoGrupo(g)}</h2>{#if g.chave === 'ativas'}<span class="tabular text-[13px] font-semibold text-ink-dim">{reais(g.soma)}</span>{/if}</div>
                <ul class="mt-2 grid gap-2.5" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 340px), 1fr))">
                    {#each g.itens as x (x.id)}
                        <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
                        <li data-recorrente={x.id} onclick={(e) => clicar(e, x)} class="flex min-w-0 cursor-pointer flex-col rounded-panel border border-line bg-subtle p-3.5 transition hover:border-brand">
                            <div class="flex min-w-0 items-start gap-3">
                                <div class="min-w-0 flex-1"><button type="button" onclick={() => despesas.abrirFixa(x.id)} class="line-clamp-2 text-left text-[14.5px] font-semibold leading-[1.3] [overflow-wrap:anywhere]">{x.descricao}</button>
                                    {#if x.fornecedor}<p class="mt-0.5 truncate text-[12.5px] text-ink-dim">{x.fornecedor.nome}</p>{/if}</div>
                                <p class="shrink-0 tabular text-[14px] font-semibold">{reais(x.valor)}</p>
                            </div>
                            <div class="mt-auto flex items-end justify-between gap-3 pt-2.5"><div class="min-w-0 text-[12.5px]"><p>Todo dia {x.dia}</p><p class="text-ink-mute">{ateQuando(x)}</p></div>{#if g.chave === 'ativas'}<div class="min-w-0 max-w-[55%]">{@render esteMes(x)}</div>{/if}</div>
                        </li>
                    {/each}
                </ul>
            </section>
        {/each}
    {:else}
        <section aria-label="Recorrentes" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
            <Tabela nome="Recorrentes" min={940} fixa vazio="" tem colunas={[{ nome: 'Vence', largura: '11%' }, { nome: 'Despesa', largura: '29%' }, { nome: 'Categoria', largura: '19%' }, { nome: 'Este mês', largura: '15%' }, { nome: 'Até quando', largura: '15%' }, { n: 'Valor por mês', largura: '11%' }]}>
                {#each despesas.gruposDeRecorrentes as g (g.chave)}
                    <tr class="grupo" data-grupo={g.chave}><th scope="colgroup" colspan="5">{@render nomeDoGrupo(g)}</th><th class="n !text-ink">{g.chave === 'ativas' ? reais(g.soma) : ''}</th></tr>
                    {#each g.itens as x (x.id)}
                        {const c = $derived(despesas.categoria(x.categoria))}
                        <tr class="meio cursor-pointer" data-recorrente={x.id} onclick={(e) => clicar(e, x)}>
                            <td class="whitespace-nowrap">Todo dia {x.dia}</td>
                            <td><button type="button" onclick={() => despesas.abrirFixa(x.id)} class="line-clamp-2 text-left text-[13.5px] font-semibold leading-[1.35] text-ink [overflow-wrap:anywhere] hover:text-brand-text" title={x.descricao}>{x.descricao}</button>{#if x.fornecedor}<p class="sub truncate" title={x.fornecedor.nome}>{x.fornecedor.nome}</p>{/if}</td>
                            <td>{#if c}<p class="truncate" title={c.nome}>{c.nome}</p><p class="sub truncate" title={c.grupo}>{c.grupo}</p>{:else}<p class="text-ink-mute">Sem categoria</p>{/if}</td>
                            <td>{@render esteMes(x)}</td>
                            <td class="text-ink-dim">{ateQuando(x)}</td>
                            <td class="n text-[14px] font-semibold {x.ativa ? 'text-ink' : 'text-ink-mute'}">{reais(x.valor)}</td>
                        </tr>
                    {/each}
                {/each}
            </Tabela>
        </section>
    {/if}
</div>
