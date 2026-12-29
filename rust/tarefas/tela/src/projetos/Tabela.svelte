<script lang="ts">
    import Marca from '../Marca.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { CASAS, faz, nomeCurtoDaCasa, porQue, projetos, versao, type Casa, type Linha } from './estado.svelte';
    import Quem from './Quem.svelte';
    import Ritmo from './Ritmo.svelte';

    let { grupos }: { grupos: { nome: string; lista: Linha[] }[] } = $props();
    function clicar(e: MouseEvent, l: Linha) {
        const alvo = e.target as Element;
        if (alvo.closest('a, button') || String(getSelection())) return;
        projetos.abrir(l.s.id, (alvo.closest<HTMLElement>('[data-casa]')?.dataset.casa as Casa | undefined) ?? null);
    }
</script>

<section aria-label="Projetos" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
    <Tabela nome="Projetos" min={1040} fixa vazio="Nenhum projeto." tem
            colunas={[{ nome: 'Projeto', largura: '18%' }, ...CASAS.map((c) => ({ nome: nomeCurtoDaCasa(c), largura: '8%', centro: true })), { nome: 'Emperradas', largura: '16%' }, { nome: 'Concluídas por semana', largura: '16%' }, { nome: 'Atualizado', largura: '10%' }]}>
        {#each grupos as g (g.nome)}
            {#if g.nome && g.lista.length}<tr class="grupo"><th scope="colgroup" colspan="9">{g.nome}</th></tr>{/if}
            {#each g.lista as l (l.s.id)}
                <tr class="meio cursor-pointer" data-projeto={l.s.id} data-acabou-de-mudar={projetos.mudaram.has(l.s.id) || undefined} onclick={(e) => clicar(e, l)}>
                    <td><div class="flex min-w-0 items-center gap-3"><Marca sistema={l.s} tamanho="h-8 w-8" />
                        <div class="min-w-0"><button type="button" onclick={() => projetos.abrir(l.s.id)} class="block max-w-full text-left text-[14px] font-semibold leading-[1.3] text-ink [overflow-wrap:anywhere] hover:text-brand-text">{l.s.nome}</button><p class="sub"><Quem {l} /></p></div></div></td>
                    {#each CASAS as c (c)}
                        {const n = $derived(l.casas[c].length)}
                        <td class="casa" data-casa={n ? c : undefined}>
                            {#if n}<span class="flex h-11 items-center justify-center rounded-tile tabular text-[15px] font-semibold text-ink transition hover:brightness-125" style="background: {projetos.fundo(c, n)}">{n}</span>
                            {:else}<span class="flex h-11 items-center justify-center"><span aria-hidden="true" class="h-1 w-1 rounded-full bg-ink-faint"></span><span class="sr-only">0</span></span>{/if}
                        </td>
                    {/each}
                    <td>{#if l.emperradas.length}<strong class="tabular text-[15px] font-semibold text-warn">{l.emperradas.length}</strong><p class="sub">{porQue(l)}</p>{:else}<span class="text-ink-mute">Nenhuma</span>{/if}</td>
                    <td>{#if !l.h}<span class="text-ink-mute">{projetos.dados || projetos.erro ? '—' : '…'}</span>
                        {:else if l.h.semanas.some(Boolean)}<div class="flex items-end gap-2.5"><Ritmo semanas={l.h.semanas} /><p class="tabular leading-[1.2]"><strong class="block text-[14px] font-semibold text-ink">{l.h.semanas[7]}</strong><span class="sub whitespace-nowrap">em 7 dias</span></p></div>
                        {:else}<span class="text-ink-mute">Nenhuma</span>{/if}</td>
                    <td>{#if l.h?.no_ar}<p class="text-ink">{faz(l.h.no_ar.data, projetos.hoje)}</p>{#if versao(l.h.no_ar.versao)}<p class="sub [overflow-wrap:anywhere]">{versao(l.h.no_ar.versao)}</p>{/if}
                        {:else}<span class="text-ink-mute">{l.h || projetos.dados || projetos.erro ? '—' : '…'}</span>{/if}</td>
                </tr>
            {/each}
        {/each}
    </Tabela>
</section>
