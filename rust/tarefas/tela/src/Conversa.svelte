<script lang="ts">
    import { tick, untrack } from 'svelte';
    import { pedir } from './api';
    import { frase } from './recados.svelte';
    import { conversas, rascunhos } from './salas.svelte';
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import { achatar, comLinks, dataEHora, diaFalado, hora, iniciais } from './texto';
    import type { Mensagem, Pessoa, SalaDeConversa } from './tipos';

    let { id }: { id: number } = $props();

    let sala = $state.raw<SalaDeConversa>();
    let falhou = $state('');
    let erro = $state('');
    let texto = $state(untrack(() => rascunhos.get(id) ?? ''));
    let enviando = $state(false);
    let editando = $state<number | null>(null);
    let apagando = $state<number | null>(null);
    let pessoasAbertas = $state(false);
    let busca = $state('');
    let entrou = $state('');
    let caixa = $state<HTMLDivElement>();
    let campo = $state<HTMLTextAreaElement>();
    /** O que se digitou depois do "@". */
    let citando = $state<string | null>(null);
    let escolhida = $state(0);

    let vez = 0;
    let descer = false;
    async function carregar(silencioso = false) {
        const minha = ++vez;
        if (!silencioso) descer = true;
        try {
            const antes = sala?.mensagens.length;
            const embaixo = !caixa || caixa.scrollHeight - caixa.scrollTop - caixa.clientHeight < 60;
            const nova = await pedir<SalaDeConversa>('GET', `api/conversas/${id}`);
            // Resposta que demorou não passa por cima da mais nova.
            if (minha !== vez) return;
            sala = nova;
            falhou = '';
            await tick();
            // Quem subiu para reler não é puxado para baixo por mensagem nova.
            if (descer || (embaixo && antes !== nova.mensagens.length)) caixa?.scrollTo({ top: caixa.scrollHeight });
            descer = false;
            conversas.bater();
        } catch (e) {
            if (minha === vez && descer) falhou = frase(e);
        }
    }

    $effect(() => {
        conversas.aberta = id;
        untrack(() => carregar());
        // Quem está do outro lado e o que já foi lido não mudam o card: precisam de batida própria.
        const relogio = setInterval(() => { if (!document.hidden) carregar(true); }, 5_000);
        return () => {
            clearInterval(relogio);
            conversas.aberta = null;
        };
    });
    // Corrigindo, a caixa mostra a mensagem antiga: o que estava sendo escrito fica guardado.
    $effect(() => {
        if (!editando) rascunhos.set(id, texto);
    });
    let marca = $derived(quadro.tarefas.get(id)?.marca);
    let primeira = true;
    $effect(() => {
        void marca;
        if (primeira) primeira = false;
        else untrack(() => carregar(true));
    });

    const nome = (p: number | null) => quadro.nome(p) ?? 'alguém';
    let podePerguntar = $derived(!!sala?.pode_perguntar && !sala.espera_voce && !editando);
    let perguntaveis = $derived(
        [...quadro.pessoas.values()]
            .filter((p) => p.id !== quadro.eu.id && (p.ativa || p.id === sala?.outro_lado))
            .sort((a, b) => Number(b.id === sala?.outro_lado) - Number(a.id === sala?.outro_lado)),
    );
    /** De quem a tarefa vai esperar resposta. O nome mais longo ganha: "Ana Lima" antes de "Ana". */
    let citada = $derived.by((): Pessoa | undefined => {
        if (!podePerguntar) return undefined;
        return [...perguntaveis].sort((a, b) => b.nome.length - a.nome.length).find((p) => {
            const i = texto.indexOf(`@${p.nome}`);
            return i >= 0 && /\s/.test(texto[i - 1] ?? ' ') && !/[\p{L}\p{N}]/u.test(texto[i + p.nome.length + 1] ?? ' ');
        });
    });
    let sugestoes = $derived(
        citando === null || !podePerguntar || citada ? [] : perguntaveis.filter((p) => achatar(p.nome).includes(achatar(citando!.trim()))),
    );
    let foraDaConversa = $derived(
        sala?.somente_leitura ? [] : [...quadro.pessoas.values()].filter((p) => p.ativa && !sala?.participantes.includes(p.id)),
    );
    let achadas = $derived(foraDaConversa.filter((p) => achatar(p.nome).includes(achatar(busca.trim()))));
    let presenca = $derived.by(() => {
        if (!sala) return '';
        const ligados = sala.presenca.filter((p) => p.ligado);
        if (ligados.length) return `${ligados.map((p) => nome(p.id)).join(', ')} online`;
        const ultima = Math.max(0, ...sala.presenca.map((p) => p.visto_em ?? 0));
        return ultima ? `visto por último ${diaFalado(ultima, quadro.agora).toLowerCase()} às ${hora(ultima)}` : '';
    });

    function lerCitacao() {
        const achado = campo?.value.slice(0, campo.selectionStart).match(/(?:^|\s)@([^@\n]{0,60})$/);
        citando = achado?.[1] ?? null;
        escolhida = 0;
    }
    async function citar(p: Pessoa) {
        if (!campo || citando === null) return;
        const fim = campo.selectionStart;
        const antes = `${texto.slice(0, fim - citando.length)}${p.nome} `;
        texto = antes + texto.slice(fim).trimStart();
        citando = null;
        await tick();
        campo.focus();
        campo.setSelectionRange(antes.length, antes.length);
    }
    function teclar(e: KeyboardEvent) {
        if (e.isComposing) return;
        const n = sugestoes.length;
        if (n && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
            e.preventDefault();
            escolhida = (escolhida + (e.key === 'ArrowDown' ? 1 : -1) + n) % n;
        } else if (n && (e.key === 'Enter' || e.key === 'Tab')) {
            e.preventDefault();
            citar(sugestoes[escolhida] ?? sugestoes[0]!);
        } else if (e.key === 'Escape' && (n || editando)) {
            e.preventDefault();
            e.stopPropagation();
            if (n) citando = null;
            else desistirDaCorrecao();
        } else if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            enviar();
        }
    }

    async function enviar() {
        const corpo = texto.trim();
        if (!corpo || enviando) return;
        enviando = true;
        erro = '';
        try {
            if (editando) await pedir('PUT', `api/mensagens/${editando}`, { texto: corpo });
            else await pedir('POST', `api/conversas/${id}`, { texto: corpo, para: citada?.id ?? null });
            const corrigia = editando;
            editando = null;
            texto = corrigia ? rascunhos.get(id) ?? '' : '';
            citando = null;
            await carregar();
        } catch (e) {
            erro = frase(e);
        }
        enviando = false;
        campo?.focus();
    }
    function corrigir(m: Mensagem) {
        editando = m.id;
        texto = m.texto;
        erro = '';
        campo?.focus();
    }
    function desistirDaCorrecao() {
        editando = null;
        texto = rascunhos.get(id) ?? '';
    }
    async function apagar(m: Mensagem) {
        if (apagando !== m.id) {
            apagando = m.id;
            return;
        }
        apagando = null;
        erro = '';
        try {
            await pedir('DELETE', `api/mensagens/${m.id}`);
            if (editando === m.id) desistirDaCorrecao();
            await carregar(true);
        } catch (e) {
            erro = frase(e);
        }
    }
    async function chamar(p: Pessoa) {
        if (enviando) return;
        enviando = true;
        erro = entrou = '';
        try {
            await pedir('POST', `api/conversas/${id}/pessoas`, { pessoa: p.id });
            await carregar(true);
            busca = '';
            entrou = p.nome;
        } catch (e) {
            erro = frase(e);
        }
        enviando = false;
    }
    function abrirPessoas() {
        erro = entrou = busca = '';
        pessoasAbertas = true;
    }
    const TIQUES = { enviada: ['✓', 'Enviada'], entregue: ['✓✓', 'Entregue'], lida: ['✓✓', 'Lida'] } as const;
</script>

{#snippet bolinha(p: number)}
    <span class="flex h-[26px] w-[26px] shrink-0 items-center justify-center rounded-full border border-btn-line text-[10.5px] font-semibold text-ink-mute" aria-hidden="true">{iniciais(nome(p))}</span>
{/snippet}

<div class="flex-1 min-h-0 flex flex-col">
    {#if falhou}
        <p role="alert" class="p-4 text-[13px] text-ink-dim">{falhou}
            <button type="button" onclick={() => carregar()} class="ml-1 font-semibold text-brand-text hover:underline">Tentar de novo</button></p>
    {:else if !sala}
        <p class="p-4 text-[13px] text-ink-mute">Carregando a conversa…</p>
    {:else if pessoasAbertas}
        <div class="shrink-0 flex items-center gap-2 px-3 py-2 border-b border-line">
            <button type="button" onclick={() => { pessoasAbertas = false; erro = ''; }} aria-label="Voltar para as mensagens"
                    class="h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink transition">
                <span class="h-4 w-4"><Icone nome="anterior" /></span></button>
            <h3 class="font-display text-[13.5px] font-semibold">Pessoas na conversa</h3>
        </div>
        <div class="flex-1 min-h-0 overflow-y-auto px-3 py-2.5">
            {#if erro}<p role="alert" class="pb-2 text-[12px] text-crit">{erro}</p>{/if}
            {#if entrou}<p role="status" class="mb-2 rounded-ctl border border-good-line bg-good-tint text-good px-2 py-1.5 text-[12px]">{entrou} entrou na conversa.</p>{/if}
            {#if foraDaConversa.length}
                <input type="search" bind:value={busca} placeholder="Buscar pessoa pelo nome" aria-label="Buscar pessoa pelo nome"
                       class="w-full h-[34px] max-md:h-11 rounded-control border border-line bg-input text-[12.5px] max-md:text-[16px] text-ink px-2.5">
                <p class="mt-1.5 text-[11.5px] text-ink-mute">Quem entra lê a conversa toda e recebe as próximas mensagens.</p>
                <h4 class="pt-3 pb-1 text-[12px] font-semibold text-ink-mute">Adicionar</h4>
                {#each achadas as p (p.id)}
                    <div class="flex items-center gap-2.5 py-1.5">
                        {@render bolinha(p.id)}
                        <span class="flex-1 min-w-0 break-words text-[12.5px]">{p.nome}</span>
                        <button type="button" onclick={() => chamar(p)} disabled={enviando} aria-label="Adicionar {p.nome}"
                                class="shrink-0 h-[28px] max-md:h-11 rounded-control bg-brand px-2.5 text-[11.5px] font-semibold text-on-brand hover:bg-brand-bright disabled:opacity-50 transition">Adicionar</button>
                    </div>
                {:else}<p class="py-1.5 text-[12.5px] text-ink-faint">Ninguém com esse nome fora da conversa.</p>{/each}
            {/if}
            <h4 class="pt-3 pb-1 text-[12px] font-semibold text-ink-mute">Já na conversa · {sala.participantes.length}</h4>
            {#each sala.participantes as p (p)}
                <div class="flex items-center gap-2.5 py-1.5">{@render bolinha(p)}<span class="min-w-0 break-words text-[12.5px]">{nome(p)}</span></div>
            {/each}
        </div>
    {:else}
        {#if sala.espera_voce || sala.espera_de}
            <p class="shrink-0 px-3 py-1.5 text-[12px] bg-pergunta-tint text-pergunta border-b border-pergunta-line">
                {sala.espera_voce ? 'Esperando a sua resposta' : `Aguardando resposta de ${nome(sala.espera_de)}`}{sala.rodadas ? ` · ${sala.rodadas}ª rodada` : ''}</p>
        {/if}
        <div class="shrink-0 border-b border-line flex items-center gap-2 px-3 py-1.5 text-[11.5px]">
            <button type="button" onclick={abrirPessoas} title="Ver quem está na conversa"
                    class="flex-1 min-w-0 max-md:min-h-11 flex items-center gap-1.5 text-left text-ink-mute hover:text-ink transition">
                <span class="h-3.5 w-3.5 shrink-0"><Icone nome="pessoas" peso={1.7} /></span>
                <span class="min-w-0"><span class="break-words">{sala.participantes.map(nome).join(', ')}</span>
                    {#if presenca}<span class="block text-ink-faint">{presenca}</span>{/if}</span></button>
            {#if foraDaConversa.length}
                <button type="button" onclick={abrirPessoas}
                        class="shrink-0 h-[28px] max-md:h-11 rounded-control border border-btn-line px-2 flex items-center gap-1.5 font-semibold text-ink-dim hover:text-ink hover:bg-chip transition">
                    <span class="h-3.5 w-3.5"><Icone nome="user-plus" peso={1.7} /></span>Adicionar</button>
            {/if}
        </div>

        <div bind:this={caixa} class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-3 py-3 flex flex-col gap-1">
            {#each sala.mensagens as m, i (m.id)}
                {const antes = $derived(sala.mensagens[i - 1])}
                {const outroDia = $derived(!antes || diaFalado(antes.em, quadro.agora) !== diaFalado(m.em, quadro.agora))}
                {const minha = $derived(m.autor === quadro.eu.id)}
                <div class="flex flex-col {minha ? 'items-end' : 'items-start'}">
                    {#if outroDia}<p class="self-center my-2 text-[11px] text-ink-faint">{diaFalado(m.em, quadro.agora)}</p>{/if}
                    {#if !minha && (outroDia || antes?.autor !== m.autor)}<p class="mt-1 text-[11.5px] font-semibold text-ink-dim">{nome(m.autor)}</p>{/if}
                    <div class="max-w-[85%] rounded-panel px-2.5 py-1.5 text-[13px] leading-snug break-words border {m.pergunta ? 'border-pergunta-line' : 'border-transparent'}
                                {minha ? 'bg-brand-mute' : 'bg-panel-raised'} {editando === m.id ? 'ring-1 ring-brand' : ''}">
                        {#if m.pergunta}<span class="block text-[11px] font-semibold text-pergunta">Pergunta</span>{/if}
                        <span class="whitespace-pre-wrap">{#each comLinks(m.texto) as parte}{#if parte.url}<a href={parte.url} target="_blank" rel="noopener noreferrer" class="text-brand-text underline">{parte.texto}</a>{:else}{parte.texto}{/if}{/each}</span>
                        <span class="ml-2 inline-flex items-center gap-1 text-[10.5px] tabular text-ink-faint" title={dataEHora(m.em)}>
                            {m.editado ? 'editada · ' : ''}{hora(m.em)}
                            {#if minha && m.tique}<span title={TIQUES[m.tique][1]} class={m.tique === 'lida' ? 'text-brand-text' : ''}>{TIQUES[m.tique][0]}<span class="sr-only">{TIQUES[m.tique][1]}</span></span>{/if}
                        </span>
                    </div>
                    {#if minha && !sala.somente_leitura}
                        <div class="flex gap-3 mt-0.5 text-[11px] text-ink-faint">
                            <button type="button" onclick={() => corrigir(m)} class="hover:text-ink max-md:min-h-8">corrigir</button>
                            <button type="button" onclick={() => apagar(m)} onblur={() => (apagando = null)}
                                    class="max-md:min-h-8 {apagando === m.id ? 'font-semibold text-crit' : 'hover:text-ink'}">{apagando === m.id ? 'apagar mesmo?' : 'apagar'}</button>
                        </div>
                    {/if}
                    {#if m.nova}<p class="mt-0.5 text-[11px] font-semibold text-brand-text">nova</p>{/if}
                </div>
            {:else}
                <p class="text-[12.5px] text-ink-faint">Ainda não há mensagens nesta tarefa.</p>
            {/each}
        </div>

        {#if sala.somente_leitura}
            <p class="shrink-0 border-t border-line p-3 text-[12px] text-ink-mute">Só leitura: a tarefa está encerrada ou você não participa mais dela.</p>
        {:else}
            <form onsubmit={(e) => { e.preventDefault(); enviar(); }} class="shrink-0 border-t border-line p-2.5 flex flex-col gap-1.5">
                {#if erro}<p role="alert" class="text-[12px] text-crit">{erro}</p>{/if}
                {#if editando}
                    <p class="flex items-center justify-between text-[11.5px] text-ink-mute">Corrigindo sua mensagem
                        <button type="button" onclick={desistirDaCorrecao} class="underline hover:text-ink">cancelar</button></p>
                {/if}
                {#if sugestoes.length}
                    <div role="listbox" aria-label="Perguntar a quem?" class="rounded-ctl border border-line bg-panel-raised max-h-[168px] overflow-y-auto">
                        {#each sugestoes as p, i (p.id)}
                            <button type="button" role="option" aria-selected={i === escolhida} onmousedown={(e) => { e.preventDefault(); citar(p); }} onmouseenter={() => (escolhida = i)}
                                    class="w-full text-left px-2 py-1.5 max-md:min-h-11 text-[12.5px] break-words {i === escolhida ? 'bg-brand/15' : ''}">{p.nome}</button>
                        {/each}
                    </div>
                {/if}
                {#if citada}<p class="text-[11.5px] text-pergunta">A tarefa vai ficar aguardando a resposta de {citada.nome}</p>{/if}
                <div class="flex items-end gap-2">
                    <textarea bind:this={campo} bind:value={texto} rows="2" maxlength="4000" aria-label="Mensagem"
                              placeholder={podePerguntar ? 'Escreva uma mensagem. Use @ para perguntar a alguém' : 'Escreva uma mensagem'}
                              oninput={lerCitacao} onclick={lerCitacao} onblur={() => (citando = null)} onkeydown={teclar}
                              class="flex-1 min-w-0 resize-none rounded-control border-line bg-input text-[13px] max-md:text-[16px] text-ink px-2.5 py-1.5"></textarea>
                    <button type="submit" disabled={enviando || !texto.trim()}
                            class="h-[34px] max-md:h-11 rounded-control bg-brand px-3 text-[12.5px] font-semibold text-on-brand hover:bg-brand-bright disabled:opacity-50 transition">
                        {editando ? 'Salvar' : sala.espera_voce ? 'Responder' : 'Enviar'}</button>
                </div>
            </form>
        {/if}
    {/if}
</div>
