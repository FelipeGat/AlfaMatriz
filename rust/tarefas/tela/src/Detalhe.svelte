<script lang="ts">
    import { untrack } from 'svelte';
    import { agenda } from './compromissos.svelte';
    import Acoes from './Acoes.svelte';
    import Anexos from './Anexos.svelte';
    import AvisosDaTarefa from './AvisosDaTarefa.svelte';
    import Checklist from './Checklist.svelte';
    import Conversa from './Conversa.svelte';
    import { conversas } from './salas.svelte';
    import Entregas from './Entregas.svelte';
    import { Ficha } from './ficha.svelte';
    import { fazer } from './recados.svelte';
    import HistoricoDaTarefa from './HistoricoDaTarefa.svelte';
    import Icone, { type Desenho } from './Icone.svelte';
    import Ligacoes from './Ligacoes.svelte';
    import MenuMover from './MenuMover.svelte';
    import Modal from './Modal.svelte';
    import { movimento } from './movimento.svelte';
    import PainelDoMotivo from './PainelDoMotivo.svelte';
    import Propriedades from './Propriedades.svelte';
    import Reunioes from './Reunioes.svelte';
    import ProximoPasso from './ProximoPasso.svelte';
    import { quadro } from './quadro.svelte';
    import { destinos, motivoParaNaoMover, PORTOES, temPortoes } from './regras';
    import { dataEHora, duracaoLonga } from './texto';
    import Textos from './Textos.svelte';
    import { ui } from './ui.svelte';

    let { id }: { id: number } = $props();
    // O painel é recriado a cada tarefa: a ficha é desta, até fechar.
    const ficha = untrack(() => new Ficha(id));
    let t = $derived(ficha.t);
    let d = $derived(ficha.d);
    let t3 = $derived(t && conversas.noT3(t, d?.conversa_t3));

    // Lê de novo quando o card muda: com a tarefa aberta, o que o outro fez também chega.
    let noQuadro = $derived(quadro.tarefas.get(id));
    $effect(() => {
        void noQuadro;
        void agenda.marca;
        // A que está sendo excluída some do quadro antes de o painel fechar: não há mais o que ler.
        untrack(() => { if (excluindo !== 'indo') ficha.ler(); });
        return () => ficha.parar();
    });

    let menu = $state(false);
    let movendo = $state(false);
    let excluindo = $state<'pergunta' | 'indo' | null>(null);
    let acao = $state<'arquivar' | 'duplicada' | null>(null);
    let listando = $state(false);
    let anexos = $state<Anexos>();
    let lugarDoMenu = $state<HTMLElement>();
    let corpo = $state<HTMLElement>();

    let pendente = $derived(movimento.pendente?.id === id ? movimento.pendente : null);
    let para = $derived(t ? destinos(t) : []);
    let move = $derived(ficha.edita && !!para.length);
    let reabre = $derived(quadro.eu.editar && ficha.encerrada && !!t && !motivoParaNaoMover(t));
    let caminho = $derived.by(() => {
        if (!t || t.etapa === 'cancelada') return [];
        const comPortoes = temPortoes(t.tipo) || PORTOES.includes(t.etapa);
        return quadro.todas.filter((e) => e.chave !== 'cancelada' && (comPortoes ? !e.encerrada || t.etapa === 'concluida' : !PORTOES.includes(e.chave)));
    });
    let posicao = $derived(caminho.findIndex((e) => e.chave === t?.etapa));

    function fechar() {
        if (pendente) movimento.pendente = null;
        ui.tarefa = null;
    }
    /** Esc e clicar fora desfazem primeiro o que está no meio. */
    function recuar() {
        if (pendente) movimento.pendente = null;
        else if (movendo) movendo = false;
        else fechar();
    }
    let reserva = $derived(quadro.eu.agenda.incluir && !!t && !ficha.encerrada);
    function reservar() {
        // Prazo vencido não é dia de reunião: aí a sugestão é hoje.
        const dia = t!.prazo && t!.prazo > agenda.hoje ? t!.prazo : agenda.hoje;
        ui.compromisso = { titulo: t!.titulo, data: dia, tarefa: id, pessoas: [...new Set([t!.responsavel ?? quadro.eu.id, quadro.eu.id])] };
    }
    function abrirAcao(qual: 'arquivar' | 'duplicada') {
        menu = false;
        acao = qual;
        corpo?.scrollTo({ top: 0 });
    }
    async function excluir() {
        if (excluindo === 'indo') return;
        if (!excluindo) {
            excluindo = 'pergunta';
            return;
        }
        excluindo = 'indo';
        if (await fazer('DELETE', `api/tarefas/${id}`)) fechar();
        excluindo = null;
    }
    const botao = 'h-[30px] max-md:h-11 rounded-control inline-flex items-center justify-center gap-1.5 text-[12.5px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink';
    const itemDoMenu = 'flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] text-ink-dim transition hover:bg-chip hover:text-ink';
    const acrescentar = 'inline-flex h-7 max-md:h-11 items-center gap-1.5 rounded-control bg-chip px-2.5 text-[12.5px] font-medium text-ink-dim transition hover:text-ink';
</script>

<svelte:window onclick={(e) => { if (menu && !lugarDoMenu?.contains(e.target as Node)) { menu = false; excluindo = null; } }} />

{#snippet item(icone: Desenho, texto: string, acao: () => void, dica?: string)}
    <button type="button" onclick={acao} title={dica} class={itemDoMenu}><span class="h-4 w-4 shrink-0"><Icone nome={icone} peso={1.7} /></span>{texto}</button>
{/snippet}

<Modal fechar={recuar} rotulo="Tarefa #{id}" lado largura={640}>
    <header class="shrink-0 border-b border-rule">
        <div class="flex h-[52px] items-center gap-1 border-b border-rule pl-4 pr-2.5 sm:pl-5">
            <p class="min-w-0 flex-1 truncate text-[12.5px] text-ink-mute">
                {#if t}<span class="max-sm:hidden">{quadro.sistema(t.sistema)?.nome ?? 'Sem sistema'} <span class="px-1">/</span></span>{/if}
                {#if t?.mae}{const mae = $derived(t.mae)}<span class="max-sm:hidden"><button type="button" onclick={() => ui.abrir(mae.id)} title="Subtarefa de #{mae.id} · {mae.titulo}" class="font-mono hover:text-ink">#{mae.id}</button> <span class="px-1">/</span></span>{/if}
                <span class="font-mono font-medium text-ink">#{id}</span></p>
            <!-- Onde a tarefa está sendo feita, no T3. A "Conversa" ao lado é o chat do time. -->
            {#if t3}
                <a href={t3.href} target="_blank" rel="noopener noreferrer" data-conversa-t3 title={t3.dica} class="{botao} px-2 whitespace-nowrap">
                    <span class="h-4 w-4"><Icone nome="abrir-fora" /></span><span class="max-sm:sr-only">{t3.texto}</span></a>
            {/if}
            {#if d?.conversa}
                <button type="button" onclick={() => (ui.parte = ui.parte === 'conversa' ? 'tarefa' : 'conversa')} aria-pressed={ui.parte === 'conversa'} class="{botao} px-2 {ui.parte === 'conversa' ? '!bg-chip !text-ink' : ''}">
                    <span class="h-4 w-4"><Icone nome="chat" /></span>Conversa
                    {#if d.novas && ui.parte !== 'conversa'}<span class="rounded-full bg-brand px-1.5 text-[10.5px] tabular text-on-brand" aria-label="{d.novas} mensagens novas">{d.novas}</span>{/if}</button>
            {/if}
            {#if move}
                <button type="button" onclick={() => { movendo = !movendo; ui.parte = 'tarefa'; corpo?.scrollTo({ top: 0 }); }} aria-expanded={movendo} class="{botao} px-2 {movendo ? '!bg-chip !text-ink' : ''}">
                    Mover<span class="h-3 w-3 transition-transform {movendo ? 'rotate-180' : ''}"><Icone nome="seta" peso={2} /></span></button>
            {:else if reabre && t}
                <button type="button" onclick={() => { ui.parte = 'tarefa'; movimento.pedir(t, t.etapa === 'concluida' ? 'em_desenvolvimento' : 'aberta'); }} class="{botao} px-2">Reabrir</button>
            {/if}
            {#if ficha.edita && t}
                <!-- svelte-ignore a11y_no_static_element_interactions -->
                <div class="relative" bind:this={lugarDoMenu} onkeydown={(e) => { if (e.key === 'Escape' && menu) { e.preventDefault(); e.stopPropagation(); menu = false; excluindo = null; } }}>
                    <button type="button" onclick={() => { menu = !menu; excluindo = null; }} aria-label="Mais ações" title="Mais ações" aria-expanded={menu} class="{botao} w-[30px] max-md:w-11"><span class="h-[18px] w-[18px]"><Icone nome="reticencias" peso={2} /></span></button>
                    {#if menu}
                        <div class="absolute right-0 top-full z-20 mt-1 w-[236px] rounded-panel border border-line bg-panel-raised overflow-hidden shadow-xl">
                            {#if t.bloqueio}{@render item('destravar', 'Destravar tarefa', () => { menu = false; ficha.fazer('POST', `api/tarefas/${id}/bloquear`, {}); })}
                            {:else}{@render item('cadeado', 'Marcar como bloqueada', () => { menu = false; ui.parte = 'tarefa'; movimento.pedir(t, 'bloqueio'); })}{/if}
                            {#if !motivoParaNaoMover(t)}{@render item('lista', 'Marcar como duplicada', () => abrirAcao('duplicada'), 'É o mesmo pedido de outra tarefa?')}{/if}
                            {#if quadro.eu.triar && !t.arquivada}{@render item('arquivo', 'Arquivar', () => abrirAcao('arquivar'), 'Não vai andar agora? Arquivar')}{/if}
                            {#if quadro.eu.triar && quadro.eu.excluir}
                                <button type="button" onclick={excluir} disabled={excluindo === 'indo'} class="flex w-full items-center gap-2.5 border-t border-rule px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium transition"
                                        style={excluindo ? 'background: rgb(var(--crit)); color: rgb(var(--on-brand))' : 'color: rgb(var(--crit))'}>
                                    <span class="h-4 w-4 shrink-0"><Icone nome="lixo" peso={1.7} /></span>{excluindo === 'indo' ? 'Excluindo…' : excluindo ? 'Confirmar exclusão' : 'Excluir'}</button>
                                {#if excluindo}<p class="px-3 py-2 text-[11.5px] leading-[1.35] text-crit">Apaga o registro. Para encerrar com rastro, cancele pelo menu Mover.</p>{/if}
                            {/if}
                        </div>
                    {/if}
                </div>
            {/if}
            <button type="button" onclick={fechar} aria-label="Fechar" class="{botao} w-[30px] max-md:w-11"><span class="h-[17px] w-[17px]"><Icone nome="fechar" /></span></button>
        </div>
        {#if caminho.length && t}
            <ol class="flex gap-1 px-4 pb-2 pt-2.5 sm:px-5" aria-label="Etapas">
                {#each caminho as e, i (e.chave)}
                    <li class="min-w-0 flex-1 text-[11px] {i === posicao ? 'font-semibold text-ink' : 'text-ink-faint'}" aria-current={i === posicao ? 'step' : undefined}
                        title={i === posicao ? `${e.rotulo} · há ${duracaoLonga(quadro.agora - t.entrou_em)} · desde ${dataEHora(t.entrou_em)}` : e.rotulo}>
                        <span class="block h-1 rounded-full" style="background: {i < posicao ? 'rgb(var(--brand) / 0.45)' : i === posicao ? 'rgb(var(--brand))' : 'var(--rule)'}"></span>
                        <span class="mt-1.5 block truncate max-sm:hidden">{e.rotulo}</span></li>
                {/each}
            </ol>
            <p class="px-4 pb-2 text-[12px] font-semibold sm:hidden">{quadro.etapa(t.etapa).rotulo}</p>
        {:else if t}<p class="px-4 py-2.5 text-[12px] font-semibold sm:px-5">Cancelada</p>{/if}
    </header>

    {#if ui.parte === 'conversa' && d?.conversa}
        <Conversa {id} />
    {:else}
        <div bind:this={corpo} data-corpo-da-tarefa class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-8 pt-4 sm:px-5 flex flex-col gap-4">
            {#if ficha.erro}
                <p role="alert" class="text-[13px] text-ink-dim">{ficha.erro}
                    <button type="button" onclick={() => ficha.ler()} class="ml-1 font-semibold text-brand-text hover:underline">Tentar de novo</button></p>
            {/if}
            {#if !t}
                {#if !ficha.erro}<p role="status" class="text-[13px] text-ink-mute">Carregando a tarefa…</p>{/if}
            {:else}
                {#if pendente}<div class="-mt-[10px]"><PainelDoMotivo p={pendente} /></div>
                {:else if movendo && move}<div class="-mt-[18px] [&>div]:border-t-0"><MenuMover tarefa={t} comBloqueio={false} fechar={() => (movendo = false)} /></div>{/if}
                {#if acao || t.etapa === 'aberta'}<Acoes {ficha} bind:acao />{/if}
                <AvisosDaTarefa {ficha} />
                <Textos {ficha} />
                <ProximoPasso {ficha} />
                <div class="border-y border-rule py-2"><Propriedades {ficha} /></div>
                {#if ficha.edita || reserva}
                    <div class="flex flex-wrap gap-2">
                        {#if ficha.edita && quadro.eu.incluir}
                            <button type="button" onclick={() => (listando = true)} class={acrescentar}><span class="h-3.5 w-3.5"><Icone nome="certo" peso={1.7} /></span>Checklist</button>
                            <button type="button" onclick={() => anexos?.escolher()} title="Imagem, PDF, log ou planilha. Print cola com Ctrl+V, com a tarefa aberta." class={acrescentar}><span class="h-3.5 w-3.5"><Icone nome="clipe" peso={1.7} /></span>Anexo</button>
                            {#if !t.mae}<button type="button" onclick={() => (ui.nova = { mae: { id, titulo: t.titulo, tipo: t.tipo, sistema: t.sistema } })} class={acrescentar}><span class="h-3.5 w-3.5"><Icone nome="subtarefa" peso={1.7} /></span>Subtarefa</button>{/if}
                        {/if}
                        {#if reserva}<button type="button" onclick={reservar} title="Marca na agenda um horário para esta tarefa" class={acrescentar}><span class="h-3.5 w-3.5"><Icone nome="calendario" peso={1.7} /></span>Reservar tempo</button>{/if}
                    </div>
                {/if}
                {#if d}
                    <div class="flex flex-col gap-6 pt-1">
                        <Entregas {ficha} />
                        <Checklist {ficha} bind:aberto={listando} />
                        <Reunioes {ficha} />
                        <Ligacoes {ficha} />
                        <Anexos bind:this={anexos} {ficha} />
                        <HistoricoDaTarefa {ficha} />
                    </div>
                {:else if !ficha.erro}<p role="status" class="text-[13px] text-ink-mute">Carregando o restante…</p>{/if}
            {/if}
        </div>
    {/if}
</Modal>
