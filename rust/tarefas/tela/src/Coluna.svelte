<script lang="ts" module>
    import { MediaQuery } from 'svelte/reactivity';

    /** Coluna longa mostra as primeiras 20. As outras nem são desenhadas até alguém pedir. */
    const PRIMEIRAS = 20;
    const GUARDA = 'alfamatriz:rust-colunas-recolhidas';

    function lerRecolhidas(): Record<string, boolean> {
        try {
            return JSON.parse(localStorage.getItem(GUARDA) ?? '{}');
        } catch {
            return {};
        }
    }
    /** Vale para todas as faixas: a coluna recolhe em todas de uma vez. */
    const recolhidas = $state(lerRecolhidas());
    /** No celular aparece uma etapa por vez: recolher deixaria só uma tira na tela. */
    const lado = new MediaQuery('min-width: 1024px');
</script>

<script lang="ts">
    import { flip } from 'svelte/animate';
    import { andar, chegar, partir } from './animacao';
    import { arrasto } from './arrasto.svelte';
    import Card from './Card.svelte';
    import { filtros } from './filtros.svelte';
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import { movimento } from './movimento.svelte';
    import { motivoParaNaoMover } from './regras';
    import type { EtapaNaTela, Tarefa } from './tipos';
    import { guardar, ui } from './ui.svelte';

    let { etapa, cards, total, parte = 'tudo', faixa = 'todas' }: {
        etapa: EtapaNaTela;
        cards: Tarefa[];
        /** Todos os da etapa, somadas as faixas. */
        total: Tarefa[];
        parte?: 'tudo' | 'cabeca' | 'corpo';
        faixa?: string;
    } = $props();

    let inteira = $state(false);
    // Vazia no quadro inteiro, e não no recorte: senão as colunas pulam enquanto a pessoa digita a busca.
    let guardadas = $derived(ui.aba === 'arquivadas');
    let vazia = $derived(guardadas ? !quadro.arquivadas?.some((t) => t.etapa === etapa.chave) : !quadro.ordem[etapa.chave]?.length);
    let recolhida = $derived(lado.current && (recolhidas[etapa.chave] ?? vazia));
    // No arquivo ninguém está trabalhando: o limite não vale.
    let limite = $derived(guardadas ? null : etapa.limite);
    let andando = $derived(total.filter((t) => !t.bloqueio).length);
    let estourou = $derived(limite !== null && andando > limite);
    let contador = $derived(limite === null ? String(total.length) : `${andando}/${limite}`);
    let cor = $derived(estourou ? 'warn' : etapa.cor);
    let semTriagem = $derived(total.filter((t) => t.prioridade === 'nao_definida').length);
    let aviso = $derived(
        estourou ? `acima do limite de ${limite}` : semTriagem ? `${semTriagem} aguardando triagem` : etapa.portao,
    );
    let sobram = $derived(parte === 'tudo' ? Math.max(0, cards.length - PRIMEIRAS) : 0);
    let naTela = $derived(sobram && !inteira ? cards.slice(0, PRIMEIRAS) : cards);

    /** Os cards da tela, com o vão aberto onde o arrastado vai cair. */
    let linhas = $derived.by((): (Tarefa | 'vao')[] => {
        const { vao } = arrasto;
        if (vao?.faixa !== faixa || vao.etapa !== etapa.chave) return naTela;
        const i = naTela.findIndex((t) => t.id === vao.antes);
        return i < 0 ? [...naTela, 'vao'] : [...naTela.slice(0, i), 'vao', ...naTela.slice(i)];
    });
    let mirada = $derived(
        (arrasto.mirada?.etapa === etapa.chave && arrasto.mirada.faixa === faixa) || movimento.pendente?.para === etapa.chave,
    );
    let nova = $state('');
    let criaAqui = $derived(parte === 'tudo' && !guardadas && quadro.eu.incluir && (etapa.chave === 'aberta' || etapa.chave === 'backlog'));

    function criar(e: SubmitEvent) {
        e.preventDefault();
        if (!nova.trim()) return;
        ui.nova = { titulo: nova.trim(), etapa: etapa.chave };
        nova = '';
    }

    function alternar() {
        recolhidas[etapa.chave] = !recolhida;
        guardar(GUARDA, JSON.stringify(recolhidas));
    }
</script>

<section data-status={etapa.chave} aria-label={etapa.rotulo}
         ondragenter={(e) => arrasto.passar(e, faixa, etapa.chave, cards)}
         ondragover={(e) => arrasto.passar(e, faixa, etapa.chave, cards)}
         ondragleave={(e) => { if (!e.currentTarget.contains(e.relatedTarget as Node | null)) arrasto.sairDe(faixa, etapa.chave); }}
         ondrop={(e) => { e.preventDefault(); arrasto.soltar(faixa, etapa.chave, cards); }}
         class="flex flex-col min-h-0 rounded-control bg-panel border border-line overflow-hidden transition-opacity
                {parte !== 'cabeca' && !arrasto.aceita(faixa, etapa.chave) ? 'opacity-25' : ''} {mirada && parte !== 'cabeca' ? 'ring-1 ring-brand' : ''}"
         style="{recolhida ? 'flex: 0 0 42px; min-width: 42px' : 'flex: 1 1 272px; min-width: min(272px, 100%)'};
                {parte === 'corpo' ? '' : `border-top: 3px solid rgb(var(--${etapa.cor}))`}">
    {#if parte !== 'corpo'}
        {#if recolhida}
            <button type="button" onclick={alternar} title="Expandir {etapa.rotulo}" aria-label="Expandir {etapa.rotulo}"
                    class="w-full py-2.5 flex flex-col items-center gap-2.5">
                <span class="h-[19px] min-w-[19px] px-[5px] rounded-full flex items-center justify-center tabular text-[10px] font-semibold"
                      style="background: rgb(var(--{cor}) / var(--tint-alpha)); color: rgb(var(--{cor === 'brand' || cor === 'accent' ? 'brand-text' : cor}))">{contador}</span>
                {#if parte === 'tudo'}
                    <span class="font-mono text-[11px] caixa-frase tracking-caps text-ink-mute whitespace-nowrap" style="writing-mode: vertical-rl">{etapa.rotulo}</span>
                {/if}
            </button>
        {:else}
            <header class="shrink-0 py-[9px] pl-3 pr-2">
                <div class="flex items-center gap-2">
                    <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{etapa.cor}))"></span>
                    <h2 class="min-w-0 flex-1 truncate font-display text-[13.5px] font-semibold text-ink">{etapa.rotulo}</h2>
                    <span class="shrink-0 h-[19px] px-1.5 rounded-full flex items-center justify-center tabular text-[10px] font-semibold"
                          style="background: rgb(var(--{cor}) / var(--tint-alpha)); color: rgb(var(--{cor === 'brand' || cor === 'accent' ? 'brand-text' : cor}))"
                          title={limite === null
                              ? `${total.length} tarefas`
                              : `${andando} em curso de um limite de ${limite}${total.length > andando ? ` · ${total.length - andando} travada(s) fora da conta` : ''}`}>{contador}</span>
                    <button type="button" onclick={alternar} title="Recolher coluna" aria-label="Recolher {etapa.rotulo}"
                            class="max-lg:hidden shrink-0 h-[19px] w-[19px] rounded-badge flex items-center justify-center text-ink-faint transition hover:text-brand">
                        <span class="h-3 w-3"><Icone nome="recolher" peso={2} /></span>
                    </button>
                </div>
                <!-- A linha existe mesmo sem aviso: sem ela, o cabeçalho cresce quando o limite estoura. -->
                <p class="mt-[5px] h-[14px] font-mono text-[10.5px] leading-[14px] caixa-frase tracking-caps truncate"
                   style="color: rgb(var(--{estourou || semTriagem ? 'warn' : 'ink-faint'}))" title={aviso}>{aviso ?? ''}</p>
            </header>
        {/if}
    {/if}

    {#if parte !== 'cabeca' && !recolhida}
        <div class="flex-1 min-h-0 overflow-y-auto p-[10px] space-y-[10px] {parte === 'tudo' ? 'overscroll-y-contain' : ''}">
            {#each linhas as linha (linha === 'vao' ? 'vao' : linha.id)}
                <!-- svelte-ignore a11y_no_static_element_interactions -->
                <div animate:flip={{ duration: andar }} data-linha={linha === 'vao' ? 'vao' : linha.id}
                     draggable={linha !== 'vao' && quadro.eu.editar && !motivoParaNaoMover(linha) && movimento.pendente?.id !== linha.id}
                     ondragstart={(e) => {
                         if (linha === 'vao' || !e.dataTransfer) return;
                         e.dataTransfer.effectAllowed = 'move';
                         e.dataTransfer.setData('text/plain', `#${linha.id}`);
                         arrasto.pegar(linha, faixa, cards, e.currentTarget);
                     }}
                     ondragend={() => arrasto.largar()}
                     in:chegar={{ key: linha === 'vao' ? 'vao' : linha.id }} out:partir={{ key: linha === 'vao' ? 'vao' : linha.id }}
                     class={linha !== 'vao' && arrasto.tarefa?.id === linha.id ? (arrasto.vao ? '!hidden' : 'invisible') : ''}>
                    {#if linha === 'vao'}
                        <div class="rounded-[5px] border border-dashed border-brand/50" style="height: {arrasto.altura}px"></div>
                    {:else}
                        <Card tarefa={linha} {etapa} />
                    {/if}
                </div>
            {:else}
                <!-- Numa raia, o vazio é só daquela faixa: a coluna pode estar cheia nas outras. -->
                {#if parte === 'tudo'}
                    <p class="h-[84px] px-2 rounded-ctl border border-dashed border-line flex items-center justify-center text-center text-[11.5px] text-ink-faint">
                        {filtros.quantos ? 'Nada no recorte' : etapa.vazio}</p>
                {/if}
            {/each}
        </div>
        {#if sobram}
            <button type="button" onclick={() => (inteira = !inteira)}
                    class="shrink-0 mx-[10px] my-2 h-10 max-md:h-11 flex items-center justify-center gap-2 rounded-control border border-brand bg-nav-active text-[13px] font-semibold text-brand-text transition hover:brightness-110">
                <span class="h-3 w-3 {inteira ? 'rotate-180' : ''}"><Icone nome="seta" peso={2.2} /></span>{inteira ? `Mostrar só as ${PRIMEIRAS} primeiras` : sobram === 1 ? 'Ver a outra' : `Ver as outras ${sobram}`}</button>
        {/if}
        {#if criaAqui}
            <form onsubmit={criar} class="shrink-0 px-[10px] py-2 border-t border-rule">
                <input type="text" bind:value={nova} maxlength="255" data-criacao-rapida aria-label="Nova tarefa em {etapa.rotulo}"
                       placeholder={lado.current ? '+ nova tarefa · Enter abre o formulário' : '+ nova tarefa'}
                       class="w-full min-h-[34px] max-md:min-h-11 px-2 py-1 text-[12.5px] max-md:text-[16px] text-ink placeholder-ink-faint
                              !bg-transparent !rounded-control !border !border-transparent hover:!border-line focus:!border-brand transition">
            </form>
        {/if}
    {/if}
</section>
