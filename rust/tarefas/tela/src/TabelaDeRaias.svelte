<script lang="ts">
    import { filtros } from './filtros.svelte';
    import MenuMover from './MenuMover.svelte';
    import Icone from './Icone.svelte';
    import { movimento } from './movimento.svelte';
    import PainelDoMotivo from './PainelDoMotivo.svelte';
    import { quadro } from './quadro.svelte';
    import { destinos } from './regras';
    import Selo from './Selo.svelte';
    import TituloDaFaixa from './TituloDaFaixa.svelte';
    import { duracaoLonga, PRIORIDADES, tituloLegivel } from './texto';
    import type { Tarefa } from './tipos';
    import { ui } from './ui.svelte';

    let porPessoa = $derived(filtros.raias === 'responsavel');
    const parada = (t: Tarefa) => duracaoLonga(quadro.agora - t.entrou_em);
    const outro = (t: Tarefa) => (porPessoa ? quadro.sistema(t.sistema)?.nome : quadro.nome(t.responsavel)) ?? (porPessoa ? 'Sem sistema' : 'Sem responsável');
</script>

{#snippet marcas(t: Tarefa)}
    {#if t.bloqueio || t.pergunta || t.itens}
        <span class="mt-1 flex items-center gap-2">
            {#if t.bloqueio}<Selo cor="bloqueio" dica={t.bloqueio.motivo}>travada</Selo>{/if}
            {#if t.pergunta}<Selo cor="pergunta" dica="Aguardando resposta de {quadro.nome(t.pergunta.para) ?? 'alguém'}">pergunta</Selo>{/if}
            {#if t.itens}<span class="tabular text-[11.5px] text-ink-mute" title="{t.itens.feitos} de {t.itens.total} itens concluídos">{t.itens.feitos}/{t.itens.total}</span>{/if}</span>
    {/if}
{/snippet}
{#snippet acoes(t: Tarefa)}
    {#if destinos(t).length || (quadro.eu.editar && !t.bloqueio && !t.arquivada)}
        <button type="button" onclick={(e) => { e.stopPropagation(); ui.menu = ui.menu === t.id ? null : t.id; }} aria-expanded={ui.menu === t.id}
                class="h-[28px] max-md:h-11 px-2.5 rounded-control border border-btn-line inline-flex items-center gap-1.5 text-[12px] font-medium text-ink-dim hover:text-brand hover:border-brand transition">Mover<span class="h-3 w-3"><Icone nome="seta" /></span></button>
    {/if}
    {#if movimento.pendente?.id === t.id && ui.tarefa !== t.id}<div class="md:w-[300px] ml-auto"><PainelDoMotivo p={movimento.pendente} /></div>
    {:else if ui.menu === t.id}<div class="md:w-[240px] ml-auto"><MenuMover tarefa={t} fechar={() => (ui.menu = null)} /></div>{/if}
{/snippet}

<div data-tabela-raias class="flex-1 min-h-0 max-md:flex-none overflow-auto p-3.5">
    {#each filtros.faixas as faixa (faixa.chave)}
        {const tarefas = $derived(quadro.etapas.flatMap((e) => faixa.colunas[e.chave]))}
        <section class="mb-5 last:mb-0">
            <TituloDaFaixa {faixa} quantas={tarefas.length} />
            <ul class="md:hidden mt-1.5 rounded-control border border-line bg-panel divide-y divide-[var(--rule)]">
                {#each tarefas as t (t.id)}
                    <li data-tarefa={t.id} class="p-3">
                        <button type="button" onclick={() => ui.abrir(t.id)} class="w-full text-left"><span class="block text-[13.5px] break-words"><span class="font-mono text-[11px] text-ink-mute">#{t.id}</span> {tituloLegivel(t.titulo)}</span>
                            <span class="mt-0.5 block text-[12px] text-ink-mute">{quadro.etapa(t.etapa).rotulo} · {outro(t)} · {PRIORIDADES[t.prioridade].rotulo} · {parada(t)}</span>{@render marcas(t)}</button>
                        <div class="mt-2 text-right">{@render acoes(t)}</div></li>
                {/each}
            </ul>
            <div class="max-md:hidden mt-1.5 rounded-control border border-line bg-panel overflow-x-auto">
                <table class="w-full min-w-[820px] text-left text-[12.5px] text-ink-dim [&_td]:px-3 [&_td]:py-2.5 [&_td]:align-top">
                    <thead class="bg-head text-[12px] text-ink-mute [&_th]:px-3 [&_th]:py-2 [&_th]:font-semibold [&_th]:whitespace-nowrap">
                        <tr><th>Tarefa</th><th>Etapa</th><th>{porPessoa ? 'Sistema' : 'Responsável'}</th><th>Prioridade</th><th class="text-right">Na etapa há</th><th class="text-right">Ação</th></tr></thead>
                    <tbody>
                        {#each tarefas as t (t.id)}
                            <tr data-tarefa={t.id} onclick={() => { if (!String(getSelection())) ui.abrir(t.id); }} class="border-t border-rule hover:bg-chip transition cursor-pointer {ui.selecionado === t.id ? 'bg-chip' : ''}">
                                <td class="w-[46%]"><button type="button" onclick={(e) => { e.stopPropagation(); ui.abrir(t.id); }} class="text-left text-[13px] text-ink break-words"><span class="font-mono text-[11px] text-ink-mute">#{t.id}</span> {tituloLegivel(t.titulo)}</button>
                                    {#if t.resumo}<p class="mt-0.5 text-[12px] text-ink-mute truncate max-w-[42ch]" title={t.resumo}>{t.resumo}</p>{/if}{@render marcas(t)}</td>
                                <td class="whitespace-nowrap"><span class="inline-flex items-center gap-1.5"><span class="h-[7px] w-[7px] rounded-full" style="background: rgb(var(--{quadro.etapa(t.etapa).cor}))"></span>{quadro.etapa(t.etapa).rotulo}</span></td>
                                <td>{outro(t)}</td><td class="whitespace-nowrap">{PRIORIDADES[t.prioridade].rotulo}</td>
                                <td class="text-right tabular whitespace-nowrap">{parada(t)}</td>
                                <td class="text-right">{@render acoes(t)}</td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </div>
        </section>
    {:else}<p class="py-10 text-center text-[13px] text-ink-mute">Nenhuma tarefa no recorte.</p>{/each}
</div>
