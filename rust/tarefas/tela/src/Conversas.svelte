<script lang="ts">
    import { onMount } from 'svelte';
    import { pedir } from './api';
    import Conversa from './Conversa.svelte';
    import { conversas } from './salas.svelte';
    import Icone from './Icone.svelte';
    import { moldura } from './moldura.svelte';
    import { quadro } from './quadro.svelte';
    import { primeiroNome } from './texto';
    import { ui } from './ui.svelte';

    let sala = $state<number | null>(null);
    let soNaoLidas = $state(false);
    let naoLidas = $derived(conversas.lista.filter((c) => c.novas));
    let listadas = $derived((soNaoLidas ? naoLidas : conversas.lista).toSorted((a, b) => Number(a.velha) - Number(b.velha)));
    let atual = $derived(conversas.lista.find((c) => c.tarefa === sala));

    onMount(() => {
        conversas.bater();
        const relogio = setInterval(() => { if (!document.hidden) conversas.bater(); }, 60_000);
        return () => clearInterval(relogio);
    });
    // Mensagem nova muda a marca do card, e a notícia já chega pela conexão do quadro.
    let espera: ReturnType<typeof setTimeout>;
    $effect(() => {
        void quadro.noticias;
        clearTimeout(espera);
        espera = setTimeout(() => conversas.bater(), 300);
    });

    function minimizar() {
        ui.conversas = false;
        sala = null;
    }
    function irParaATarefa() {
        const id = sala!;
        minimizar();
        ui.abrir(id);
    }
    async function marcarLidas() {
        await pedir('POST', 'api/conversas/lidas').catch(() => {});
        conversas.bater();
    }
    const botao = 'h-7 w-7 max-md:h-11 max-md:w-11 rounded-badge flex items-center justify-center hover:opacity-70 transition';
</script>

<svelte:window onpointerdown={() => conversas.acordar()} onkeydown={(e) => { if (e.key === 'Escape' && !e.defaultPrevented && ui.conversas) { if (sala) sala = null; else minimizar(); } }} />

<div class="print:hidden fixed right-3 bottom-3 max-md:bottom-[calc(84px+env(safe-area-inset-bottom))] z-[45] {moldura.gaveta ? 'max-lg:hidden' : ''}">
    {#if ui.conversas}
        <section aria-label="Conversas das tarefas"
                 class="w-[380px] max-w-[calc(100vw-24px)] h-[540px] max-h-[calc(100dvh-90px)] max-md:max-h-[calc(100dvh-160px)] rounded-panel border border-brand bg-panel shadow-xl overflow-hidden flex flex-col">
            <header class="shrink-0 min-h-[42px] flex items-center gap-2 pl-3 pr-1.5 py-1 bg-brand text-on-brand">
                {#if sala}
                    <button type="button" onclick={() => (sala = null)} aria-label="Voltar para a lista" class={botao}><span class="h-4 w-4"><Icone nome="anterior" peso={2} /></span></button>
                    <button type="button" onclick={irParaATarefa} title="Abrir a tarefa" class="group min-w-0 flex-1 max-md:min-h-11 text-left">
                        <p class="text-[11px] tabular">#{sala}{atual ? ` · ${quadro.etapa(atual.etapa).rotulo}` : ''}</p>
                        <h2 class="truncate text-[12.5px] font-semibold group-hover:underline">{atual?.titulo ?? quadro.tarefas.get(sala)?.titulo ?? ''}</h2>
                    </button>
                    <button type="button" onclick={irParaATarefa} class="shrink-0 h-7 max-md:h-11 rounded-control bg-panel px-2.5 text-[12px] font-semibold text-ink shadow-sm hover:bg-panel-raised transition">Abrir tarefa</button>
                {:else}
                    <h2 class="flex-1 font-display text-[13.5px] font-semibold">Conversas das tarefas</h2>
                    <button type="button" onclick={() => conversas.trocarSom()} aria-pressed={conversas.som} class={botao}
                            title={conversas.som ? 'Desligar o som dos avisos' : 'Ligar o som dos avisos'} aria-label="Som dos avisos">
                        <span class="h-4 w-4"><Icone nome={conversas.som ? 'som' : 'sem-som'} peso={1.7} /></span></button>
                {/if}
                <button type="button" onclick={minimizar} aria-label="Minimizar as conversas" title="Minimizar" class={botao}><span class="h-4 w-4"><Icone nome="fechar" peso={2} /></span></button>
            </header>
            {#if sala}
                {#key sala}<Conversa id={sala} />{/key}
            {:else}
                {#if conversas.lista.length}
                    <div class="shrink-0 flex items-center gap-1 border-b border-line px-3 py-1.5 text-[12px] font-medium">
                        {#each [false, true] as so (so)}
                            <button type="button" onclick={() => (soNaoLidas = so)} aria-pressed={soNaoLidas === so}
                                    class="h-[26px] max-md:h-11 rounded-control px-2 transition {soNaoLidas === so ? 'bg-chip text-ink' : 'text-ink-mute hover:text-ink'}">{so ? `Não lidas${naoLidas.length ? ` ${naoLidas.length}` : ''}` : 'Todas'}</button>
                        {/each}
                        {#if naoLidas.length}<button type="button" onclick={marcarLidas} class="ml-auto h-[26px] max-md:h-11 text-brand-text hover:underline">Marcar todas como lidas</button>{/if}
                    </div>
                {/if}
                <div class="flex-1 min-h-0 overflow-y-auto overscroll-contain">
                    {#each listadas as c, i (c.tarefa)}
                        {#if c.velha && !listadas[i - 1]?.velha}<p class="px-4 pt-3 pb-1 text-[12px] font-semibold text-ink-mute">Encerradas</p>{/if}
                        <button type="button" onclick={() => (sala = c.tarefa)} data-conversa={c.tarefa}
                                class="w-full text-left px-4 py-2.5 border-b border-line hover:bg-panel-raised transition flex flex-col gap-0.5">
                            <span class="flex items-center gap-2 text-[11px] tabular text-ink-mute">#{c.tarefa}
                                {#if c.pergunta_para_voce}<span class="rounded-badge px-1.5 bg-pergunta-tint text-pergunta border border-pergunta-line">pergunta</span>{/if}
                                {#if c.novas}<span class="ml-auto min-w-[18px] h-[18px] px-1 rounded-full bg-brand text-on-brand text-[10.5px] font-semibold flex items-center justify-center">{c.novas}</span>{/if}</span>
                            <span class="text-[13px] font-medium truncate">{c.titulo}</span>
                            <span class="text-[12px] text-ink-faint line-clamp-2 break-words">{c.autor === quadro.eu.id ? 'Você: ' : c.autor ? `${primeiroNome(quadro.nome(c.autor) ?? 'Alguém')}: ` : ''}{c.previa}</span>
                        </button>
                    {:else}
                        <p class="px-4 py-6 text-[12.5px] text-ink-faint">{conversas.lista.length ? 'Você leu todas as conversas.' : 'Nenhuma conversa ainda. Quando alguém escrever numa tarefa sua, ela aparece aqui.'}</p>
                    {/each}
                </div>
            {/if}
        </section>
    {:else}
        <button type="button" onclick={() => (ui.conversas = true)} aria-label="Abrir as conversas das tarefas"
                class="h-10 max-md:h-11 rounded-full border bg-panel px-4 flex items-center gap-2 text-[13px] font-semibold hover:bg-panel-raised transition shadow-lg {conversas.total ? 'border-brand' : 'border-line'}">Conversas
            {#if conversas.total}<span class="min-w-[18px] h-[18px] px-1 rounded-full bg-brand text-on-brand text-[10.5px] font-semibold flex items-center justify-center">{conversas.total}</span>{/if}</button>
    {/if}
</div>
