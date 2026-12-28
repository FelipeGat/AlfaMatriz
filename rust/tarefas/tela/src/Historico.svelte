<script lang="ts">
    import { untrack } from 'svelte';
    import { pedir } from './api';
    import { frase } from './recados.svelte';
    import { filtros } from './filtros.svelte';
    import Icone from './Icone.svelte';
    import Modal from './Modal.svelte';
    import { movimento } from './movimento.svelte';
    import PainelDoMotivo from './PainelDoMotivo.svelte';
    import { quadro } from './quadro.svelte';
    import { motivoParaNaoMover } from './regras';
    import Selo from './Selo.svelte';
    import { data, dataEHora, duracao, hora, plural, PRIORIDADES, tituloLegivel } from './texto';
    import type { PaginaDoHistorico, Tarefa } from './tipos';
    import { ui } from './ui.svelte';

    let { pagina = $bindable() }: { pagina?: PaginaDoHistorico } = $props();
    let erro = $state('');
    let tentativa = $state(0);
    let pedido = $derived(filtros.paraOHistorico);

    // Filtro novo recomeça da primeira página.
    let recorte = $derived(pedido.replace(/pagina=\d+&?/, ''));
    let anterior = untrack(() => recorte);
    $effect.pre(() => {
        if (recorte !== anterior) {
            anterior = recorte;
            filtros.pagina = 1;
        }
    });
    $effect(() => {
        void quadro.noticias;
        void tentativa;
        const p = pedido;
        const desistir = new AbortController();
        const espera = setTimeout(async () => {
            try {
                pagina = await pedir<PaginaDoHistorico>('GET', `api/historico?${p}`, undefined, desistir.signal);
                erro = '';
            } catch (e) {
                if (!desistir.signal.aborted) erro = frase(e);
            }
        }, untrack(() => pagina) ? 200 : 0);
        return () => {
            clearTimeout(espera);
            desistir.abort();
        };
    });
    const reabrir = (t: Tarefa) => movimento.pedir(t, t.etapa === 'concluida' ? 'em_desenvolvimento' : 'aberta');
    let reabrindo = $derived(ui.tarefa === null && movimento.pendente?.de === 'concluida' ? movimento.pendente : null);
    let tituloDaReaberta = $derived(pagina?.tarefas.find((t) => t.id === reabrindo?.id)?.titulo);
    const botao = 'h-[34px] max-md:h-11 px-3 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:text-brand hover:border-brand disabled:opacity-40 disabled:pointer-events-none';
</script>

{#snippet oQueHa(t: Tarefa)}
    {#if t.comentarios || t.anexos}
        <p class="mt-1 text-[11.5px] text-ink-mute">{[t.comentarios && plural(t.comentarios, 'comentário', 'comentários'), t.anexos && plural(t.anexos, 'anexo', 'anexos')].filter(Boolean).join(' · ')}</p>
    {/if}
{/snippet}
{#snippet desfecho(t: Tarefa)}
    <Selo cor={t.etapa === 'concluida' ? 'good' : 'crit'}>{quadro.etapa(t.etapa).rotulo}</Selo>
    {#if t.versao}<p class="mt-1 max-w-[180px] truncate font-mono text-[11.5px] text-ink-mute" title={t.versao}>{t.versao}</p>{/if}
{/snippet}
{#snippet acao(t: Tarefa)}
    {#if quadro.eu.editar && !motivoParaNaoMover(t)}
        <button type="button" onclick={(e) => { e.stopPropagation(); reabrir(t); }} title="Volta para {quadro.etapa(t.etapa === 'concluida' ? 'em_desenvolvimento' : 'aberta').rotulo}"
                class="h-[28px] max-md:h-11 px-2.5 rounded-control border border-btn-line text-[12px] font-medium text-ink-dim hover:text-brand hover:border-brand transition">Reabrir</button>
    {/if}
{/snippet}

<section class="flex-1 min-h-0 max-md:flex-none flex flex-col rounded-panel border border-line bg-panel overflow-hidden" aria-label="Histórico completo">
    {#if erro}
        <p role="alert" class="p-6 text-center text-[13px] text-ink-dim">{erro} <button type="button" onclick={() => tentativa++} class="ml-1 font-semibold text-brand-text hover:underline">Tentar de novo</button></p>
    {:else if !pagina}
        <p role="status" class="p-6 text-center text-[13px] text-ink-mute">Carregando o histórico…</p>
    {:else if !pagina.tarefas.length}
        <p class="px-4 py-10 text-center text-[13px] text-ink-mute">{pagina.geral ? 'Nenhuma tarefa encontrada com esse recorte.' : 'Nenhuma tarefa concluída ou cancelada ainda.'}</p>
    {:else}
        <!-- No celular a tabela viraria rolagem de lado: cada tarefa vira um bloco. -->
        <ul class="md:hidden divide-y divide-[var(--rule)]">
            {#each pagina.tarefas as t (t.id)}
                <li data-encerrada={t.id} class="p-3.5">
                    <button type="button" onclick={() => ui.abrir(t.id)} class="w-full text-left"><span class="block text-[14px] break-words"><span class="font-mono text-[11.5px] font-semibold text-ink-dim">#{t.id}</span> {tituloLegivel(t.titulo)}</span>
                        <span class="mt-1 block text-[12px] text-ink-mute">{quadro.sistema(t.sistema)?.nome ?? 'Sem sistema'} · {quadro.nome(t.responsavel) ?? 'Sem responsável'} · {data(t.encerrada_em)}</span></button>
                    <div class="mt-2 flex items-center gap-2"><div class="flex-1 min-w-0">{@render desfecho(t)}</div>{@render acao(t)}</div>
                </li>
            {/each}
        </ul>
        <div class="max-md:hidden flex-1 min-h-0 overflow-auto">
            <table class="w-full min-w-[1040px] text-left">
                <thead class="sticky top-0 z-10 bg-head text-[12px] text-ink-mute [&_th]:px-4 [&_th]:py-2.5 [&_th]:font-semibold [&_th]:whitespace-nowrap">
                    <tr><th>Tarefa</th><th>Sistema</th><th>Responsável</th><th>Prioridade</th><th>Desfecho</th><th class="text-right">Ciclo</th><th>Encerrada em</th><th class="text-right">Ação</th></tr>
                </thead>
                <tbody class="[&_td]:px-4 [&_td]:py-3">
                    {#each pagina.tarefas as t (t.id)}
                        <tr data-encerrada={t.id} onclick={() => { if (!String(getSelection())) ui.abrir(t.id); }} class="border-t border-rule hover:bg-chip transition cursor-pointer text-[13px] text-ink-dim">
                            <td class="max-w-[420px]">
                                <button type="button" onclick={(e) => { e.stopPropagation(); ui.abrir(t.id); }} class="text-left text-[13.5px] text-ink break-words"><span class="font-mono text-[11.5px] font-semibold text-ink-dim">#{t.id}</span> {tituloLegivel(t.titulo)}</button>
                                {#if t.tipo !== 'desenvolvimento'}<Selo>{t.tipo === 'bug' ? 'Bug' : 'Operacional'}</Selo>{/if}
                                {#if t.resumo}<p class="mt-0.5 text-[12px] leading-snug text-ink-mute line-clamp-2 break-words" title={t.resumo}>{t.resumo}</p>{/if}
                                {@render oQueHa(t)}</td>
                            <td>{quadro.sistema(t.sistema)?.nome ?? 'Sem sistema'}</td>
                            <td>{quadro.nome(t.responsavel) ?? 'Sem responsável'}</td>
                            <td><Selo cor={PRIORIDADES[t.prioridade].cor}>{PRIORIDADES[t.prioridade].rotulo}</Selo></td>
                            <td>{@render desfecho(t)}</td>
                            <td class="text-right tabular whitespace-nowrap" title="Da criação em {dataEHora(t.criada_em)} até o encerramento">{duracao(t.ciclo)}</td>
                            <td class="tabular whitespace-nowrap">{data(t.encerrada_em)} <span class="text-ink-mute">{hora(t.encerrada_em)}</span></td>
                            <td class="text-right">{@render acao(t)}</td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>
        <footer class="shrink-0 flex flex-wrap items-center gap-3 px-4 py-2.5 border-t border-line text-[12.5px] text-ink-mute">
            <span class="tabular">{pagina.tarefas.length} de {pagina.total}{pagina.paginas > 1 ? ` · página ${pagina.pagina} de ${pagina.paginas}` : ''}</span>
            {#if pagina.paginas > 1}
                <!-- À esquerda: no canto direito mora o botão das conversas. -->
                <div class="flex gap-2">
                    <button type="button" disabled={pagina.pagina <= 1} onclick={() => (filtros.pagina = pagina!.pagina - 1)} class={botao}>Anterior</button>
                    <button type="button" disabled={pagina.pagina >= pagina.paginas} onclick={() => (filtros.pagina = pagina!.pagina + 1)} class={botao}>Próxima</button>
                </div>
            {/if}
        </footer>
    {/if}
</section>

{#if reabrindo}
    <Modal fechar={() => (movimento.pendente = null)} rotulo="Reabrir a tarefa" largura={460}>
        <div class="p-4">
            <h2 class="flex items-start gap-2 font-display text-[15px] font-semibold"><span class="mt-1 h-4 w-4 shrink-0 text-warn"><Icone nome="voltou" /></span><span class="min-w-0 break-words">Reabrindo #{reabrindo.id} {tituloDaReaberta ?? ''}</span></h2>
            <PainelDoMotivo p={reabrindo} />
        </div>
    </Modal>
{/if}
