<script lang="ts">
    import { reais } from '../funil/formato';
    import Selo from '../Selo.svelte';
    import Assinatura from './Assinatura.svelte';
    import { cancelou, contar, inteiro, PERDE_MUITO, porcento, produtos, semCobranca } from './estado.svelte';
    import type { Produto } from './tipos';

    /** A lista compara os produtos; aqui se vê quem paga cada um. */
    let rendem = $derived(produtos.lista.filter((p) => p.mensal > 0));
    let parados = $derived(produtos.lista.filter((p) => p.mensal <= 0));

    /** Os três maiores pagadores têm nome; do quarto em diante, somam-se. */
    function pagam(p: Produto) {
        const todos = p.partes.filter((x) => x.valor > 0).map((x) => ({ nome: x.revenda ? x.nome ?? 'Revenda removida' : 'Venda direta', valor: x.valor }));
        if (p.mensal_modulos) todos.push({ nome: 'Módulos', valor: p.mensal_modulos });
        todos.sort((a, b) => b.valor - a.valor);
        if (todos.length <= 3) return todos;
        const resto = todos.slice(2);
        return [...todos.slice(0, 2), { nome: `Outros ${resto.length}`, valor: resto.reduce((n, x) => n + x.valor, 0) }];
    }
    const TOM = [1, 0.55, 0.28];
    const motivo = (p: Produto) => (!p.ativo ? 'Inativo' : p.sem_preco ? 'Sem preço de atacado' : p.clientes ? `${contar(p.clientes, null)} sem cobrança` : 'Nenhum cliente ativo');
    const casca = 'flex h-full w-full flex-col rounded-panel border border-line bg-subtle text-left transition hover:border-brand';
</script>

<div data-cartoes-dos-produtos class="flex flex-col gap-6">
    {#if rendem.length}
        <ul class="grid gap-3" style="grid-template-columns: repeat(auto-fill, minmax(min(500px, 100%), 1fr))">
            {#each rendem as p (p.id)}
                {const quem = $derived(pagam(p))}
                {const fora = $derived(semCobranca(p))}
                <li class="min-w-0">
                    <button type="button" onclick={() => produtos.abrir(p.id)} aria-label="Abrir {p.nome}" data-produto={p.id} data-acabou-de-mudar={produtos.mudaram.has(p.id) || undefined} class="{casca} p-4 sm:p-5">
                        <span class="flex w-full items-start gap-4 max-sm:flex-col max-sm:gap-3">
                            <span class="min-w-0 flex-1">
                                <span class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5"><Assinatura {p} />{#if fora}<Selo cor="warn" dica="Nenhum preço cadastrado atende a quantidade que a revenda tem">{inteiro(fora)} sem cobrança</Selo>{/if}</span>
                                <span class="mt-1.5 block text-[13px] leading-[1.45] text-ink-dim [overflow-wrap:anywhere]">{contar(p.clientes, p.unidade)}{#if p.clientes}, {reais(Math.round(p.mensal / p.clientes))} cada{/if}{#if cancelou(p) > PERDE_MUITO}{" · "}<span class="whitespace-nowrap text-crit">{porcento(p.cancelados, p.clientes + p.cancelados)} cancelaram</span>{/if}</span>
                            </span>
                            <span class="shrink-0 sm:text-right"><strong class="block font-display tabular text-[22px] font-semibold leading-[26px] tracking-[-0.02em]">{reais(p.mensal)}</strong><span class="mt-1.5 block text-[12.5px] text-ink-mute">por mês · {porcento(p.mensal, produtos.mensal)}</span></span>
                        </span>
                        <span aria-hidden="true" class="mt-5 flex h-2.5 w-full gap-[2px]">
                            {#each quem as x, i (i)}<span class="h-full min-w-[4px] first:rounded-l-badge last:rounded-r-badge" style="flex: {x.valor} 1 0; background: rgb(var(--accent) / {TOM[i]})"></span>{/each}
                        </span>
                        <span class="mt-3 grid w-full grid-cols-3 gap-3 text-[12.5px]">
                            {#each quem as x, i (i)}
                                <span class="min-w-0"><span class="flex items-center gap-1.5 text-ink-mute"><span aria-hidden="true" class="h-2 w-2 shrink-0 rounded-[2px]" style="background: rgb(var(--accent) / {TOM[i]})"></span><span class="truncate" title={x.nome}>{x.nome}</span></span><span class="mt-0.5 block truncate tabular text-[13.5px] font-medium">{reais(x.valor)}</span></span>
                            {/each}
                        </span>
                    </button>
                </li>
            {/each}
        </ul>
    {/if}
    {#if parados.length}
        <section aria-label="Sem receita hoje">
            <h2 class="mb-2 text-[13.5px] font-semibold">Sem receita hoje</h2>
            <ul class="grid gap-3" style="grid-template-columns: repeat(auto-fill, minmax(min(300px, 100%), 1fr))">
                {#each parados as p (p.id)}
                    <li class="min-w-0">
                        <button type="button" onclick={() => produtos.abrir(p.id)} aria-label="Abrir {p.nome}" data-produto={p.id} data-acabou-de-mudar={produtos.mudaram.has(p.id) || undefined} class="{casca} px-4 py-3">
                            <span class={p.ativo ? '' : 'opacity-60'}><Assinatura {p} /></span>
                            <span class="mt-1.5 text-[12.5px] {p.ativo && (p.sem_preco || p.clientes) ? 'text-warn' : 'text-ink-mute'}">{motivo(p)}</span>
                        </button>
                    </li>
                {/each}
            </ul>
        </section>
    {/if}
</div>
