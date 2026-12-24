<script lang="ts">
    import type { Ficha } from './ficha.svelte';
    import { quadro } from './quadro.svelte';
    import { pedeVeredito, podeValidar } from './regras';
    import { dataEHora } from './texto';

    let { ficha }: { ficha: Ficha } = $props();
    let t = $derived(ficha.t!);
    let semDono = $derived(ficha.edita && t.etapa === 'aberta' && !t.responsavel && !t.arquivada && quadro.eu.triar);
    let noPortao = $derived(!ficha.encerrada && pedeVeredito(t));
    let noAr = $derived(t.etapa === 'em_producao');
    /** O teste que vale nesta passagem. */
    let teste = $derived(ficha.d?.testes.filter((x) => x.vale).at(-1));
    let examinador = $derived(t.apontado ?? t.interlocutor);
    let espera = $derived.by(() => {
        const eu = examinador === quadro.eu.id;
        const nome = quadro.nome(examinador);
        if (noAr) return `No ar${t.versao ? ` em ${t.versao}` : ''}, ${eu ? 'esperando a sua conferência' : nome ? `aguardando a conferência de ${nome}` : 'aguardando alguém conferir'}`;
        return eu ? 'No staging, esperando o seu teste' : nome ? `No staging, aguardando o teste de ${nome}` : 'Esperando alguém testar no staging';
    });
    let cor = $derived(!t.veredito ? null : t.veredito.aprovado ? 'good' : 'retorno');
    let reprovando = $state(false);
    let nota = $state('');
    let enviando = $state(false);

    async function julgar(aprovado: boolean) {
        if (enviando) return;
        enviando = true;
        if (await ficha.fazer('POST', `api/tarefas/${t.id}/veredito`, { aprovado, nota: nota.trim() || null })) {
            reprovando = false;
            nota = '';
        }
        enviando = false;
    }
    const botao = 'relative flex h-8 max-md:h-11 flex-1 items-center justify-center rounded-control text-[12.5px] font-semibold transition disabled:opacity-50';
</script>

{#if semDono}
    <section class="rounded-lg border border-line bg-canvas p-[13px]">
        <h3 class="text-[13.5px] font-semibold">Escolher quem faz</h3>
        <p class="mt-[3px] text-[12px] leading-[1.45] text-ink-mute">A tarefa está na fila, sem responsável.</p>
        <div class="{botao} mt-[11px] bg-brand text-on-brand hover:bg-brand-bright focus-within:ring-2 focus-within:ring-brand">Escolher responsável
            <select aria-label="Escolher responsável" class="absolute inset-0 h-full w-full cursor-pointer opacity-0" value=""
                    onchange={async (e) => { const el = e.currentTarget; if (el.value && !await ficha.salvar({ responsavel: Number(el.value) })) el.value = ''; }}>
                <option value="">—</option>
                {#each quadro.time as p (p.id)}<option value={String(p.id)}>{p.nome}</option>{/each}
            </select>
        </div>
    </section>
{:else if noPortao}
    <section class="rounded-lg border bg-canvas p-[13px]" style="border-color: {cor ? `var(--${cor}-line)` : 'var(--line)'}">
        <h3 class="text-[13.5px] font-semibold" style="color: rgb(var(--{cor ?? 'ink'}))">
            {t.veredito ? `${noAr ? 'Produção' : 'Staging'} ${t.veredito.aprovado ? 'aprovad' : 'reprovad'}${noAr ? 'a' : 'o'}` : noAr ? 'Conferir em produção' : 'Testar no staging'}</h3>
        <p class="mt-[3px] text-[12px] leading-[1.45] text-ink-mute">
            {t.veredito ? `por ${quadro.nome(t.veredito.por) ?? 'alguém'}${teste ? ` em ${dataEHora(teste.em)}` : ''}` : espera}</p>
        {#if teste && !teste.aprovado && teste.notas}<p class="mt-2 text-[12.5px] leading-[1.45] whitespace-pre-wrap break-words">{teste.notas}</p>{/if}
        {#if podeValidar(t)}
            {#if reprovando}
                <form class="mt-[11px]" onsubmit={(e) => { e.preventDefault(); if (nota.trim()) julgar(false); }}>
                    <label for="nota-do-teste" class="mb-[5px] block text-[12px] font-medium text-ink-dim">O que reprovou?</label>
                    <textarea id="nota-do-teste" bind:value={nota} rows="3" required {@attach (el) => el.focus()}
                              placeholder={noAr ? 'O que falhou em produção…' : 'O que falhou no staging…'}
                              onkeydown={(e) => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); reprovando = false; } }}
                              class="block w-full resize-y rounded-control border-line bg-input px-2.5 py-2 text-[12.5px] max-md:text-[16px] leading-[1.45]"></textarea>
                    <div class="mt-2 flex gap-2">
                        <button type="button" onclick={() => (reprovando = false)} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Voltar</button>
                        <button type="submit" disabled={enviando || !nota.trim()} class="{botao} border hover:bg-chip" style="border-color: var(--retorno-line); color: rgb(var(--retorno))">Reprovar teste</button>
                    </div>
                </form>
            {:else}
                <div class="mt-[11px] flex gap-2">
                    <button type="button" onclick={() => (reprovando = true)} class="{botao} border border-btn-line hover:bg-chip">Reprovar</button>
                    {#if !t.veredito?.aprovado}<button type="button" disabled={enviando} onclick={() => julgar(true)} class="{botao} bg-brand text-on-brand hover:bg-brand-bright">Aprovar</button>{/if}
                </div>
            {/if}
        {/if}
    </section>
{/if}
