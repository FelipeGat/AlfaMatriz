<script lang="ts">
    import { untrack } from 'svelte';
    import Icone from '../Icone.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import { frase } from '../recados.svelte';
    import { data, hora } from '../texto';
    import Arquivos from './Arquivos.svelte';
    import Conversa from './Conversa.svelte';
    import Dados from './Dados.svelte';
    import Estagios from './Estagios.svelte';
    import { funil, GANHO, PERDIDO } from './estado.svelte';
    import Tempo from './Tempo.svelte';
    import Texto from './Texto.svelte';
    import type { Historia } from './tipos';

    let { id }: { id: number } = $props();
    let l = $derived(funil.lead);
    let edita = $derived(quadro.eu.funil.editar);
    let historia = $state.raw<Historia | null>(null);
    let erro = $state('');
    let tentativa = $state(0);
    // Lê de novo quando o funil muda: com o painel aberto, o que o outro escreveu também chega.
    $effect(() => {
        void tentativa;
        if (!funil.dados?.marca || !l) return;
        const desistir = new AbortController();
        funil.historia(untrack(() => id), desistir.signal).then((h) => { historia = h; erro = ''; }).catch((e) => { if (!desistir.signal.aborted) erro = frase(e); });
        return () => desistir.abort();
    });

    let menu = $state(false);
    let movendo = $state(false);
    let excluindo = $state<'pergunta' | 'indo' | null>(null);
    let lugarDoMenu = $state<HTMLElement>();
    let corpo = $state<HTMLElement>();
    let caminho = $derived(funil.dados!.estagios.filter((e) => e.chave !== PERDIDO));
    let posicao = $derived(caminho.findIndex((e) => e.chave === l?.estagio));

    const fechar = () => funil.abrir(null);
    /** Esc e clicar fora desfazem primeiro o que está no meio. */
    const recuar = () => { if (movendo) movendo = false; else fechar(); };
    const salvar = (dados: object) => funil.mandar('PUT', `/${id}`, dados);
    async function excluir() {
        if (excluindo === 'indo') return;
        if (!excluindo) return void (excluindo = 'pergunta');
        excluindo = 'indo';
        if (await funil.mandar('DELETE', `/${id}`)) fechar();
        excluindo = null;
    }
    const botao = 'h-[30px] max-md:h-11 rounded-control inline-flex items-center justify-center gap-1.5 text-[12.5px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink';
</script>

<svelte:window onclick={(e) => { if (menu && !lugarDoMenu?.contains(e.target as Node)) { menu = false; excluindo = null; } }} />

<Modal fechar={recuar} rotulo={l ? `Lead ${l.nome}` : 'Lead'} lado largura={640}>
    <header class="shrink-0 border-b border-rule">
        <div class="flex h-[52px] items-center gap-1 border-b border-rule pl-4 pr-2.5 sm:pl-5">
            <p class="min-w-0 flex-1 truncate text-[12.5px] text-ink-mute">{#if l}Entrou em {data(l.criado)} às {hora(l.criado)}{/if}</p>
            {#if l && edita}
                <button type="button" onclick={() => { movendo = !movendo; corpo?.scrollTo({ top: 0 }); }} aria-expanded={movendo} class="{botao} px-2 {movendo ? '!bg-chip !text-ink' : ''}">
                    Mover<span class="h-3 w-3 transition-transform {movendo ? 'rotate-180' : ''}"><Icone nome="seta" peso={2} /></span></button>
            {/if}
            {#if l && quadro.eu.funil.excluir}
                <!-- svelte-ignore a11y_no_static_element_interactions -->
                <div class="relative" bind:this={lugarDoMenu} onkeydown={(e) => { if (e.key === 'Escape' && menu) { e.preventDefault(); e.stopPropagation(); menu = false; excluindo = null; } }}>
                    <button type="button" onclick={() => { menu = !menu; excluindo = null; }} aria-label="Mais ações" title="Mais ações" aria-expanded={menu} class="{botao} w-[30px] max-md:w-11"><span class="h-[18px] w-[18px]"><Icone nome="reticencias" peso={2} /></span></button>
                    {#if menu}
                        <div class="absolute right-0 top-full z-20 mt-1 w-[236px] rounded-panel border border-line bg-panel-raised overflow-hidden shadow-xl">
                            <button type="button" onclick={excluir} disabled={excluindo === 'indo'} class="flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium transition"
                                    style={excluindo ? 'background: rgb(var(--crit)); color: rgb(var(--on-brand))' : 'color: rgb(var(--crit))'}>
                                <span class="h-4 w-4 shrink-0"><Icone nome="lixo" peso={1.7} /></span>{excluindo === 'indo' ? 'Excluindo…' : excluindo ? 'Confirmar exclusão' : 'Excluir lead'}</button>
                            {#if excluindo}<p class="px-3 py-2 text-[12px] leading-[1.4] text-ink-dim">Ele sai do funil e das contas. Se o negócio não deu certo, mova para Perdido.</p>{/if}
                        </div>
                    {/if}
                </div>
            {/if}
            <button type="button" onclick={fechar} aria-label="Fechar" class="{botao} w-[30px] max-md:w-11"><span class="h-[17px] w-[17px]"><Icone nome="fechar" /></span></button>
        </div>
        {#if l?.estagio === PERDIDO}
            <p class="px-4 py-2.5 text-[12.5px] sm:px-5"><strong class="font-semibold text-crit">Perdido</strong> <span class="text-ink-dim">· {funil.motivo(l.motivo_perda)}</span></p>
        {:else if l}
            <ol class="flex gap-1 px-4 pb-2 pt-2.5 sm:px-5" aria-label="Estágios">
                {#each caminho as e, i (e.chave)}
                    <li class="min-w-0 flex-1 text-[11.5px] {i === posicao ? 'font-semibold text-ink' : 'text-ink-mute'}" aria-current={i === posicao ? 'step' : undefined}>
                        <span class="block h-1 rounded-full" style="background: {i < posicao ? 'rgb(var(--brand) / 0.45)' : i === posicao ? `rgb(var(--${e.chave === GANHO ? 'good' : 'brand'}))` : 'var(--rule)'}"></span>
                        <span class="mt-1.5 block truncate max-sm:hidden">{e.rotulo}</span></li>
                {/each}
            </ol>
            <p class="px-4 pb-2 text-[12.5px] font-semibold sm:hidden">{caminho[posicao]?.rotulo}</p>
        {/if}
    </header>
    <div bind:this={corpo} data-corpo-do-lead class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-8 pt-4 sm:px-5 flex flex-col gap-4">
        {#if !l}
            <p role="status" class="text-[13.5px] text-ink-dim">Este lead não existe mais{quadro.eu.funil.so_os_meus ? ' ou não é da sua carteira' : ''}.</p>
        {:else}
            {#if movendo}<div class="rounded-lg border border-line bg-canvas p-2"><Estagios lead={l} escolheu={() => (movendo = false)} /></div>{/if}
            <div>
                <Texto valor={l.nome} salvar={(nome) => salvar({ nome })} rotulo="Nome" maximo={255} linha {edita} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                <p class="mt-1.5"><Tempo lead={l} extenso /></p>
            </div>
            {#if l.estagio !== PERDIDO || l.proximo_passo}
                <section class="rounded-lg border border-line bg-canvas px-[13px] py-[11px]">
                    <h3 class="text-[12.5px] font-semibold text-brand-text">Próximo passo</h3>
                    <Texto valor={l.proximo_passo} salvar={(proximo_passo) => salvar({ proximo_passo })} rotulo="Próximo passo" convite="O que falta fazer para avançar?" maximo={10000} {edita} classe="mt-0.5 text-[14px] max-md:text-[16px] leading-[1.5]" />
                </section>
            {/if}
            <div class="border-y border-rule py-2"><Dados lead={l} {edita} {salvar} /></div>
            <section>
                <h3 class="text-[13px] font-semibold">Observações</h3>
                <Texto valor={l.observacoes} salvar={(observacoes) => salvar({ observacoes })} rotulo="Observações" convite="Escreva o que ajuda a entender este lead…" maximo={10000} {edita} classe="mt-1 text-[13.5px] max-md:text-[16px] leading-[1.6] text-ink-dim" />
            </section>
            {#if erro}<p role="alert" class="text-[13px] text-ink-dim">{erro} <button type="button" onclick={() => tentativa++} class="ml-1 font-semibold text-brand-text hover:underline">Tentar de novo</button></p>
            {:else if !historia}<p role="status" class="text-[13px] text-ink-mute">Carregando a conversa…</p>{/if}
            {#if historia}
                <Arquivos {id} anexos={historia.anexos} {edita} />
                <Conversa {id} comentarios={historia.comentarios} {edita} />
            {/if}
        {/if}
    </div>
</Modal>
