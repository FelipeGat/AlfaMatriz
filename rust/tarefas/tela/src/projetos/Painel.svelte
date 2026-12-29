<script lang="ts">
    import { untrack } from 'svelte';
    import Cabeca from '../carteira/Cabeca.svelte';
    import Secao from '../carteira/Secao.svelte';
    import { itemDe } from '../compromissos.svelte';
    import Icone from '../Icone.svelte';
    import ItemDaAgenda from '../ItemDaAgenda.svelte';
    import Marca from '../Marca.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import { frase } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { diaEMes, diaIso, duracaoLonga, nomeCurto, tituloLegivel } from '../texto';
    import type { Tarefa } from '../tipos';
    import { ui } from '../ui.svelte';
    import { ANDANDO, faz, nomeDaCasa, problemaDe, PROBLEMAS, projetos, versao, type Casa } from './estado.svelte';
    import Faixa from './Faixa.svelte';
    import Ritmo from './Ritmo.svelte';
    import type { Historia } from './tipos';

    let { id }: { id: number } = $props();
    let l = $derived(projetos.atual);
    let h = $state.raw<Historia | null>(null);
    let erro = $state('');
    let corpo = $state<HTMLElement>();
    let abertas = $state.raw<Casa[]>([]);
    const [NA_ETAPA, NA_FILA] = [6, 5];

    let em: AbortController | undefined;
    async function ler() {
        em?.abort();
        const este = (em = new AbortController());
        try {
            h = await projetos.historia(id, este.signal);
            erro = '';
        } catch (e) {
            if (!este.signal.aborted) erro = frase(e);
        }
    }
    let primeira = true;
    $effect(() => {
        void projetos.dados;
        untrack(() => { if (!primeira || !h) ler(); });
        primeira = false;
    });
    $effect(() => () => em?.abort());

    /** A emperrada primeiro; depois, a que está há mais tempo. A fila segue a ordem do quadro. */
    function emOrdem(c: Casa): Tarefa[] {
        const lista = [...l!.casas[c]];
        if (c === 'fila') {
            const ordem = [...(quadro.ordem.backlog ?? []), ...(quadro.ordem.aberta ?? [])];
            const lugar = new Map(ordem.map((t, i) => [t, i]));
            return lista.sort((a, b) => (lugar.get(a.id) ?? 1e9) - (lugar.get(b.id) ?? 1e9));
        }
        return lista.sort((a, b) => Number(!problemaDe(a, projetos.hoje)) - Number(!problemaDe(b, projetos.hoje)) || a.entrou_em - b.entrou_em);
    }
    /** Rola só o miolo: `scrollIntoView` rolaria também a janela, e a barra de cima sairia da vista. */
    function rolarAte(c: Casa, suave = true) {
        const alvo = corpo?.querySelector(`[data-lista="${c}"]`);
        if (!alvo) return;
        const quieto = !suave || matchMedia('(prefers-reduced-motion: reduce)').matches;
        corpo!.scrollBy({ top: alvo.getBoundingClientRect().top - corpo!.getBoundingClientRect().top - 12, behavior: quieto ? 'auto' : 'smooth' });
    }
    // De novo quando chega o resto: antes dele pode não haver o que rolar.
    $effect(() => {
        const chegou = !!h;
        const casa = projetos.casa;
        if (!corpo || !casa) return;
        untrack(() => rolarAte(casa, false));
        if (chegou) projetos.casa = null;
    });

    let url = $derived(/^https?:\/\//i.test(l?.h?.url ?? '') ? l!.h!.url! : null);
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition inline-flex items-center justify-center gap-1.5 hover:border-brand hover:text-brand';
    const caixa = 'overflow-hidden rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)]';
    const linha = 'flex w-full items-start gap-3 px-3.5 py-2.5 text-left transition hover:bg-chip';
    const link = 'text-[12.5px] font-medium text-brand-text underline-offset-4 hover:underline max-md:min-h-11';
</script>

{#snippet tarefa(t: Tarefa)}
    {const por = $derived(problemaDe(t, projetos.hoje))}
    <li><button type="button" onclick={() => ui.abrir(t.id)} data-na-lista={t.id} class={linha}>
        <span class="w-11 shrink-0 tabular text-[12.5px] leading-[1.45] text-ink-mute">#{t.id}</span>
        <span class="min-w-0 flex-1"><span class="line-clamp-2 text-[13.5px] font-medium leading-[1.4] text-ink [overflow-wrap:anywhere]">{tituloLegivel(t.titulo)}</span>
            <span class="mt-0.5 block text-[12.5px] leading-[1.4] text-ink-mute">{quadro.nome(t.responsavel) ? nomeCurto(quadro.nome(t.responsavel)!) : 'Sem responsável'} · {quadro.agora - t.entrou_em < 60 ? 'agora' : `há ${duracaoLonga(quadro.agora - t.entrou_em)}`}{t.prazo ? ` · prazo ${diaEMes(t.prazo)}` : ''}</span></span>
        {#if por}<Selo cor={PROBLEMAS[por].cor} dica={t.bloqueio?.motivo}>{PROBLEMAS[por].nome}</Selo>{/if}
    </button></li>
{/snippet}
{#snippet etapa(c: Casa, cabem: number)}
    {const lista = $derived(emOrdem(c))}
    {const todas = $derived(abertas.includes(c))}
    {#if lista.length}
        <div data-lista={c}>
            <Secao titulo="{nomeDaCasa(c)} · {lista.length}">
                <ul class={caixa}>{#each todas ? lista : lista.slice(0, cabem) as t (t.id)}{@render tarefa(t)}{/each}</ul>
                {#if lista.length > cabem}<button type="button" onclick={() => (abertas = todas ? abertas.filter((x) => x !== c) : [...abertas, c])} class="mt-2 {link}">{todas ? 'Mostrar menos' : `Mostrar mais ${lista.length - cabem}`}</button>{/if}
            </Secao>
        </div>
    {/if}
{/snippet}

<Modal fechar={() => projetos.abrir(null)} rotulo={l?.s.nome ?? 'Projeto'} lado largura={680}>
    <Cabeca titulo={l?.s.natureza === 'interno' ? 'Sistema interno' : 'Produto'} fechar={() => projetos.abrir(null)} oQue="projeto" />
    <div bind:this={corpo} data-corpo-do-projeto class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6 [&>*]:shrink-0">
        {#if !l}<p role="status" class="text-[13.5px] text-ink-dim">Este projeto não existe mais.</p>
        {:else}
            <div class="flex flex-wrap items-center gap-x-3.5 gap-y-3">
                <Marca sistema={l.s} tamanho="h-12 w-12" />
                <h2 class="min-w-0 flex-1 font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em] [overflow-wrap:anywhere]">{l.s.nome}</h2>
                <div class="flex gap-2 max-sm:w-full">
                    {#if url}<a href={url} target="_blank" rel="noreferrer" class="{botao} max-sm:flex-1">Abrir o sistema<span class="h-3.5 w-3.5"><Icone nome="abrir-fora" /></span></a>{/if}
                    <button type="button" onclick={() => projetos.verNoQuadro(String(id))} class="{botao} max-sm:flex-1">Ver no quadro</button>
                </div>
            </div>
            <Faixa {l} escolher={(c) => rolarAte(c)} />

            {#if !l.andando}<p class="text-[13px] text-ink-dim">Nada em andamento{l.casas.fila.length ? '. As próximas estão na fila.' : ' nem na fila.'}</p>{/if}
            {#each ANDANDO as c (c)}{@render etapa(c, NA_ETAPA)}{/each}
            {@render etapa('fila', NA_FILA)}

            {#if h?.compromissos.length}
                <Secao titulo="Na agenda"><div class="flex flex-col gap-1.5">{#each h.compromissos as c (c.id)}<ItemDaAgenda item={itemDe(c)} emPe antes={c.data === projetos.hoje ? 'Hoje' : diaEMes(c.data)} />{/each}</div></Secao>
            {/if}

            {#if h}
                <Secao titulo="Concluídas nas últimas 8 semanas">
                    {#if l.h?.semanas.some(Boolean)}<div class="mb-3 rounded-lg border border-line bg-panel px-3.5 pb-3 pt-3.5"><Ritmo semanas={l.h.semanas} grande /></div>
                    {:else}<p class="text-[13px] text-ink-mute">{h.concluidas.length ? 'Nenhuma nesse tempo. As últimas foram:' : 'Nenhuma tarefa concluída ainda.'}</p>{/if}
                    {#if h.concluidas.length}
                        <ul class="{caixa} {l.h?.semanas.some(Boolean) ? '' : 'mt-2'}">
                            {#each h.concluidas.slice(0, 5) as t (t.id)}
                                <li><button type="button" onclick={() => ui.abrir(t.id)} class={linha}><span class="w-11 shrink-0 tabular text-[12.5px] leading-[1.45] text-ink-mute">#{t.id}</span>
                                    <span class="min-w-0 flex-1 text-[13px] leading-[1.4] text-ink-dim [overflow-wrap:anywhere] line-clamp-2">{tituloLegivel(t.titulo)}</span>
                                    {#if t.em}<span class="shrink-0 text-[12.5px] leading-[1.45] text-ink-mute">{faz(diaIso(t.em), projetos.hoje)}</span>{/if}</button></li>
                            {/each}
                        </ul>
                    {/if}
                </Secao>
                {#if h.publicadas.length}
                    <Secao titulo="Atualizações publicadas">
                        {#snippet ao_lado()}{#if quadro.eu.manutencao.ler}<button type="button" onclick={() => projetos.verAtualizacoes(id)} class={link}>Ver todas</button>{/if}{/snippet}
                        <ul class={caixa}>
                            {#each h.publicadas as p (p.id)}
                                <li class="flex items-start gap-3 px-3.5 py-2.5"><span class="min-w-0 flex-1"><span class="block text-[13px] leading-[1.4] [overflow-wrap:anywhere] line-clamp-2">{p.titulo ?? 'Atualização'}</span>{#if versao(p.versao)}<span class="mt-0.5 block text-[12.5px] text-ink-mute [overflow-wrap:anywhere]">{versao(p.versao)}</span>{/if}</span>
                                    <span class="shrink-0 text-[12.5px] leading-[1.45] text-ink-mute">{faz(p.data, projetos.hoje)}</span></li>
                            {/each}
                        </ul>
                    </Secao>
                {/if}
                {#if h.reunioes.length}
                    <Secao titulo="Reuniões compartilhadas com você">
                        <ul class={caixa}>
                            {#each h.reunioes as r (r.id)}
                                <li><a href="{quadro.casa}/reunioes-compartilhadas/{r.id}" class={linha}><span class="min-w-0 flex-1"><span class="block text-[13.5px] font-medium leading-[1.4] [overflow-wrap:anywhere]">{r.titulo}</span>{#if r.resumo}<span class="mt-0.5 line-clamp-2 text-[12.5px] leading-[1.45] text-ink-mute [overflow-wrap:anywhere]">{r.resumo}</span>{/if}</span>
                                    {#if r.em}<span class="shrink-0 text-[12.5px] leading-[1.45] text-ink-mute">{faz(diaIso(r.em), projetos.hoje)}</span>{/if}</a></li>
                            {/each}
                        </ul>
                    </Secao>
                {/if}
            {:else if erro}<p role="alert" class="text-[12.5px] text-warn">Não consegui trazer o que já foi feito: {erro} <button type="button" onclick={ler} class={link}>Tentar de novo</button></p>
            {:else}<p role="status" class="text-[12.5px] text-ink-mute">Carregando o que já foi feito…</p>{/if}
        {/if}
    </div>
</Modal>
