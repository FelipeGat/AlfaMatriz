<script lang="ts">
    import Marca from '../Marca.svelte';
    import { porQue, projetos, versao, faz, type Linha } from './estado.svelte';
    import Faixa from './Faixa.svelte';
    import Quem from './Quem.svelte';
    import Ritmo from './Ritmo.svelte';

    /** Onde a tabela não cabe: um cartão por projeto, com as etapas em fila. */
    let { lista }: { lista: Linha[] } = $props();
</script>

<ul class="grid gap-2.5" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 360px), 1fr))">
    {#each lista as l (l.s.id)}
        <li>
            <button type="button" onclick={() => projetos.abrir(l.s.id)} data-projeto={l.s.id} data-acabou-de-mudar={projetos.mudaram.has(l.s.id) || undefined} class="flex h-full w-full flex-col rounded-panel border border-line bg-subtle p-3.5 text-left transition hover:border-brand">
                <span class="flex min-w-0 items-center gap-2.5"><Marca sistema={l.s} tamanho="h-8 w-8" />
                    <span class="min-w-0 flex-1"><span class="block text-[15px] font-semibold leading-[1.25] [overflow-wrap:anywhere]">{l.s.nome}</span><span class="block text-[12.5px] leading-[1.35] text-ink-mute"><Quem {l} /></span></span></span>
                {#if l.andando || l.casas.fila.length}<span class="mt-3 block"><Faixa {l} /></span>{/if}
                {#if l.emperradas.length}<span class="mt-2.5 block text-[12.5px] leading-[1.4] text-warn"><strong class="font-semibold">{l.emperradas.length} {l.emperradas.length === 1 ? 'emperrada' : 'emperradas'}</strong>: {porQue(l)}</span>{/if}
                {#if l.h && (l.h.semanas.some(Boolean) || l.h.no_ar)}
                    <span class="mt-3 flex items-end gap-3 text-[12.5px] leading-[1.35] text-ink-mute">
                        {#if l.h.semanas.some(Boolean)}<Ritmo semanas={l.h.semanas} /><span class="tabular">{l.h.semanas[7]} em 7 dias</span>{/if}
                        {#if l.h.no_ar}<span class="ml-auto min-w-0 text-right [overflow-wrap:anywhere]" title={versao(l.h.no_ar.versao)}>Atualizado {faz(l.h.no_ar.data, projetos.hoje).toLowerCase()}</span>{/if}
                    </span>
                {/if}
            </button>
        </li>
    {/each}
</ul>
