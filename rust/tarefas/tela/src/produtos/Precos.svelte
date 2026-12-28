<script lang="ts">
    import Secao from '../carteira/Secao.svelte';
    import Icone from '../Icone.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { diaInteiro } from '../texto';
    import { frasePreco, produtos } from './estado.svelte';
    import NovoPreco from './NovoPreco.svelte';
    import type { Preco, Produto } from './tipos';

    let { p, criando = $bindable() }: { p: Produto; criando: number } = $props();
    // Cada abertura é um formulário novo: reaberto enquanto fechava, ele voltaria com o que foi escrito antes.
    let vezes = 0;
    let removendo = $state<number | null>(null);
    let indo = $state(false);
    /** Quem vem antes na fila e já atende tudo o que este atenderia. */
    const encobre = (x: Preco) => x.vigente && p.precos.slice(0, p.precos.indexOf(x)).find((a) => a.vigente && (!a.revenda || a.revenda === x.revenda) && (!a.limite || (!!x.limite && a.limite >= x.limite)));
    async function remover(x: Preco) {
        if (indo) return;
        if (removendo !== x.id) return void (removendo = x.id);
        indo = true;
        await produtos.mandar('DELETE', `${p.id}/precos/${x.id}`);
        indo = false;
        removendo = null;
    }
    const prazo = (x: Preco) => (!x.vigente && x.inicio && x.inicio > produtos.hoje ? `começa em ${diaInteiro(x.inicio)}` : x.fim ? `${x.vigente ? 'até' : 'acabou em'} ${diaInteiro(x.fim)}` : '');
</script>

{#snippet novo()}{#if quadro.eu.produtos.incluir && !criando}<button type="button" onclick={() => (criando = ++vezes)} class="text-[13px] font-medium text-brand-text hover:underline max-md:min-h-11">+ Novo preço</button>{/if}{/snippet}

<Secao titulo="Preços de atacado" nota="Quanto a Alfa cobra da revenda. Vale o primeiro da lista que atende a quantidade dela." ao_lado={novo}>
    <div class="flex flex-col gap-2">
        {#if criando}{#key criando}<NovoPreco {p} fechar={() => (criando = 0)} />{/key}{/if}
        {#if p.precos.length}
            <ol class="overflow-hidden rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)]">
                {#each p.precos as x (x.id)}
                    {const antes = $derived(encobre(x))}
                    <li data-preco={x.id} class="px-3.5 py-2.5">
                        <div class="flex items-start gap-3">
                            <div class="min-w-0 flex-1 {x.vigente ? '' : 'opacity-65'}">
                                <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[13.5px] font-medium"><span class="min-w-0 [overflow-wrap:anywhere]">{x.nome}</span>{#if x.revenda}<Selo cor="brand-text">{x.revenda_nome ? `Só ${x.revenda_nome}` : 'Revenda removida'}</Selo>{/if}{#if !x.vigente}<Selo>Não vale hoje</Selo>{/if}</p>
                                <p class="mt-0.5 text-[13px] text-ink-dim tabular">{[frasePreco(x), prazo(x)].filter(Boolean).join(' · ')}</p>
                                {#if antes}<p class="mt-1 text-[12.5px] leading-[1.4] text-warn">Nunca é usado: “{antes.nome}” vem antes e já atende essa quantidade.</p>{/if}
                            </div>
                            {#if quadro.eu.produtos.excluir}<button type="button" onclick={() => remover(x)} disabled={indo && removendo === x.id} aria-label={removendo === x.id ? `Confirmar: remover ${x.nome}` : `Remover ${x.nome}`} title="Remover este preço"
                                    class="shrink-0 h-[30px] max-md:h-11 rounded-control inline-flex items-center justify-center text-[12.5px] font-semibold transition {removendo === x.id ? 'px-3 text-on-brand' : 'w-[30px] max-md:w-11 text-ink-mute hover:bg-chip hover:text-crit'}" style={removendo === x.id ? 'background: rgb(var(--crit))' : ''}>
                                {#if removendo === x.id}{indo ? 'Removendo…' : 'Confirmar'}{:else}<span class="h-4 w-4"><Icone nome="lixo" peso={1.7} /></span>{/if}</button>{/if}
                        </div>
                        {#if removendo === x.id}<p role="alert" class="mt-2 flex flex-wrap items-center gap-x-3 text-[12.5px] leading-[1.45] text-ink-dim"><span class="min-w-0 flex-1 basis-[240px]">Quem paga por ele passa para o próximo da lista. Sem outro que atenda, deixa de ser cobrado.</span><button type="button" onclick={() => (removendo = null)} class="font-medium text-brand-text hover:underline max-md:min-h-11">Deixar como está</button></p>{/if}
                    </li>
                {/each}
            </ol>
        {:else if !criando}<p class="rounded-lg border border-line bg-panel px-3.5 py-3 text-[13px] leading-[1.45] text-ink-dim">Nenhum preço cadastrado. Até lá, as revendas não são cobradas por este produto.</p>{/if}
    </div>
</Secao>
