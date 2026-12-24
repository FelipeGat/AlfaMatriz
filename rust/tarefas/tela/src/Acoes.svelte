<script lang="ts">
    import type { Ficha } from './ficha.svelte';
    import { pedir } from './api';
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import { motivoParaNaoMover } from './regras';
    import type { Parecida } from './tipos';
    import { ui } from './ui.svelte';

    // O que se faz com a tarefa inteira: arquivar e marcar como duplicada. E o alerta de repetida, na triagem.
    let { ficha, acao = $bindable() }: { ficha: Ficha; acao: 'arquivar' | 'duplicada' | null } = $props();
    let t = $derived(ficha.t!);
    let motivo = $state('');
    let nota = $state('');
    let original = $state('');
    let enviando = $state(false);
    let vendo = $state(false);
    let parecidas = $state.raw<Parecida[]>([]);

    let naTriagem = $derived(ficha.edita && t.etapa === 'aberta' && quadro.eu.triar);
    let chave = $derived(naTriagem ? `${t.titulo}\n${t.resumo ?? ''}\n${t.sistema ?? ''}` : '');
    $effect(() => {
        if (!chave) {
            parecidas = [];
            return;
        }
        const desistir = new AbortController();
        pedir<Parecida[]>('GET', `api/tarefas/${ficha.id}/parecidas`, undefined, desistir.signal)
            .then((p) => (parecidas = p)).catch(() => { /* É só um alerta. */ });
        return () => desistir.abort();
    });
    let outros = $derived([...new Set(parecidas.map((p) => quadro.sistema(p.sistema)?.nome).filter((n) => n && n !== quadro.sistema(t.sistema)?.nome))]);
    let podeCancelar = $derived(ficha.edita && !motivoParaNaoMover(t));
    let criador = $derived(t.criada_por === quadro.eu.id ? undefined : quadro.nome(t.criada_por));

    async function enviar(caminho: string, corpo: object) {
        if (enviando) return;
        enviando = true;
        if (await ficha.fazer('POST', `api/tarefas/${ficha.id}/${caminho}`, corpo)) {
            acao = null;
            motivo = nota = original = '';
        }
        enviando = false;
    }
    const focar = (el: HTMLElement) => el.focus();
    const fechar = (e: KeyboardEvent) => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); acao = null; } };
    const campo = 'block w-full h-[34px] max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[12.5px] max-md:text-[16px]';
    const botao = 'shrink-0 h-[34px] max-md:h-11 px-3 rounded-control border text-[12.5px] font-semibold transition hover:bg-chip disabled:cursor-not-allowed disabled:opacity-45';
    const rotulo = 'block mb-[5px] text-[12px] font-medium text-ink-dim';
</script>

{#if parecidas.length}
    <section>
        <button type="button" onclick={() => (vendo = !vendo)} aria-expanded={vendo} class="flex w-full items-center gap-2 rounded-control px-3 py-[9px] text-left text-[12.5px] text-ink-dim bg-warn-tint">
            <span class="h-[15px] w-[15px] shrink-0 text-warn"><Icone nome="alerta" peso={1.7} /></span>
            <span class="min-w-0 flex-1"><span class="font-medium text-ink">{parecidas.length === 1 ? '1 tarefa parecida.' : `${parecidas.length} tarefas parecidas.`}</span> Pode ser repetida.</span>
            <span class="font-medium text-ink">{vendo ? 'Fechar' : 'Comparar'}</span></button>
        {#if vendo}
            <div class="mt-2 px-[11px] py-[9px] rounded-[5px] border border-line text-[12px] leading-[1.5] text-ink-dim [&_strong]:font-semibold [&_strong]:text-ink">
                <h3 class="text-[12.5px] font-semibold text-ink">Antes de direcionar</h3>
                <ul class="mt-1.5 space-y-1.5">
                    <li><strong>O sistema confere?</strong> {t.sistema ? `Está em ${quadro.sistema(t.sistema)?.nome}.` : 'Ainda sem sistema.'}{outros.length ? ` As parecidas estão em ${outros.join(', ')}.` : ''}</li>
                    <li><strong>Existe duplicada?</strong> Parecidas em curso:
                        <ul class="mt-1 space-y-1">
                            {#each parecidas as p (p.id)}
                                <li class="flex items-center gap-2">
                                    <button type="button" onclick={() => ui.abrir(p.id)} class="flex-1 min-w-0 text-left break-words hover:text-ink"><span class="font-mono text-ink">#{p.id}</span> · {p.titulo}
                                        <span class="text-ink-mute">({p.etapa}{p.arquivada ? ', arquivada' : ''} · {quadro.sistema(p.sistema)?.nome ?? 'sem sistema'})</span></button>
                                    {#if podeCancelar}<button type="button" onclick={() => { original = `#${p.id}`; acao = 'duplicada'; }} class="shrink-0 h-7 max-md:h-11 px-2.5 rounded-tile border border-btn-line text-[11.5px] font-semibold transition hover:text-ink hover:bg-chip">É esta</button>{/if}
                                </li>
                            {/each}
                        </ul></li>
                    <li><strong>Prioridade coerente?</strong> As parecidas estão como {parecidas.map((p) => `#${p.id} ${p.prioridade.toLowerCase()}`).join(', ')}.</li>
                </ul>
            </div>
        {/if}
    </section>
{/if}
{#if acao === 'duplicada' && podeCancelar}
    <form onsubmit={(e) => { e.preventDefault(); enviar('duplicada', { original: original.trim() }); }}>
        <div class="flex items-end gap-2">
            <div class="flex-1 min-w-0"><label for="original" class={rotulo}>Duplicada de qual tarefa?</label>
                <input id="original" type="text" bind:value={original} {@attach focar} onkeydown={fechar} required maxlength="20" placeholder="#185" class={campo}></div>
            <button type="submit" disabled={enviando || !original.trim()} class={botao} style="border-color: var(--warn-line); color: rgb(var(--warn))">Cancelar como duplicada</button>
        </div>
        <p class="mt-1 text-[11.5px] leading-[1.4] text-ink-mute">Esta tarefa é cancelada, e o vínculo fica visível nas duas.</p>
    </form>
{:else if acao === 'arquivar'}
    <form class="flex flex-col gap-2" onsubmit={(e) => { e.preventDefault(); enviar('arquivar', { motivo, nota: nota.trim() || null }); }}>
        <div class="flex items-end gap-2">
            <div class="flex-1 min-w-0"><label for="motivo-do-arquivo" class={rotulo}>Por que arquivar?</label>
                <select id="motivo-do-arquivo" bind:value={motivo} {@attach focar} onkeydown={fechar} required class={campo}>
                    <option value="">Escolha…</option>{#each quadro.motivosDoArquivo as [chave, nome] (chave)}<option value={chave}>{nome}</option>{/each}</select></div>
            <button type="submit" disabled={enviando || !motivo} class="{botao} border-btn-line text-ink-dim hover:text-ink">Arquivar</button>
        </div>
        <textarea bind:value={nota} onkeydown={fechar} rows="2" maxlength="2000" aria-label="Observação" placeholder="Opcional: o que quem reabrir vai querer saber…"
                  class="block w-full px-2.5 py-2 rounded-control bg-input border-line text-[12.5px] max-md:text-[16px] leading-[1.45] resize-y"></textarea>
        <p class="text-[11.5px] leading-[1.4] text-ink-mute">Sai do quadro guardando a etapa, o responsável e a conversa.
            {criador ? `${criador} recebe o aviso, e um comentário de quem abriu a traz de volta.` : ''} Para "não vamos fazer", cancele.</p>
    </form>
{/if}
