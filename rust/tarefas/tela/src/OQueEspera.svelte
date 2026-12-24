<script lang="ts">
    import { onMount, untrack } from 'svelte';
    import { pedir } from './api';
    import { minhas, pendencias } from './espera';
    import Icone from './Icone.svelte';
    import Modal from './Modal.svelte';
    import { quadro } from './quadro.svelte';
    import { duracao, plural } from './texto';
    import { ui } from './ui.svelte';

    let itens = $derived(pendencias());
    let lista = $derived(minhas());
    // Quem abriu pelo aviso vê só o que pede ação, com as duas respostas dele.
    const aviso = untrack(() => ui.espera === 'aviso');
    const fechar = () => (ui.espera = null);
    function ir(id: number, conversa = false) {
        fechar();
        ui.abrir(id, conversa ? 'conversa' : 'tarefa');
    }
    function visto() {
        pedir('POST', 'api/espera/visto').catch(() => {});
        fechar();
    }
    let primeiro = $state<HTMLElement>();
    onMount(() => primeiro?.focus());
    const ha = (s: number) => (duracao(s) === 'agora' ? 'agora' : `há ${duracao(s)}`);
    const NIVEL = { critico: 'crit', atencao: 'warn', marca: 'brand-text' } as const;
</script>

<Modal {fechar} rotulo="O que espera você" largura={600}>
    <header class="shrink-0 min-h-[46px] flex items-center gap-3 pl-4 pr-2 bg-head border-b border-line">
        <h2 class="font-display text-[15px] font-semibold">O que espera você</h2>
        <span class="min-w-0 truncate text-[12px] text-ink-mute">{aviso ? `${plural(itens.length, 'item pede', 'itens pedem')} ação sua` : plural(itens.length, 'aberto', 'abertos')}</span>
        <button bind:this={primeiro} type="button" onclick={fechar} aria-label="Fechar" class="ml-auto h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink"><span class="h-4 w-4"><Icone nome="fechar" /></span></button>
    </header>
    <div class="min-h-0 overflow-y-auto overscroll-contain">
        {#each itens as i (`${i.tipo}-${i.t.id}`)}
            <div data-espera={i.tipo} class="relative flex items-center gap-3 px-4 py-3.5 border-b border-rule">
                <span class="absolute left-0 inset-y-0 w-[2px]" style="background: rgb(var(--{NIVEL[i.nivel]}))"></span>
                <span class="h-7 w-7 shrink-0 rounded-tile flex items-center justify-center" style="background: rgb(var(--{NIVEL[i.nivel]}) / var(--tint-alpha)); color: rgb(var(--{NIVEL[i.nivel]}))"><span class="h-[15px] w-[15px]"><Icone nome={i.icone} /></span></span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-[14px] font-medium" title={i.t.titulo}><span class="font-mono text-[11px] text-ink-mute">#{i.t.id}</span> {i.t.titulo}</span>
                    <span class="block text-[12px] text-ink-mute">{i.motivo}{i.desde ? ` · ${ha(quadro.agora - i.desde)}` : ''}</span></span>
                <button type="button" onclick={() => ir(i.t.id, i.tipo === 'pergunta')} class="shrink-0 h-8 max-md:h-11 px-3 rounded-control border border-btn-line text-[12px] font-semibold text-ink-dim hover:text-brand hover:border-brand transition">{i.acao}</button>
            </div>
        {:else}
            <p class="flex items-center gap-3 px-4 py-6 text-[14px] text-ink-dim border-b border-rule"><span class="h-5 w-5 shrink-0 text-good"><Icone nome="certo" /></span>Nada esperando você no quadro.</p>
        {/each}
        {#if !aviso}
            <h3 class="px-4 pt-5 pb-2 flex items-baseline gap-3 border-b border-rule font-display text-[14px] font-semibold">Minhas tarefas
                <span class="font-sans font-normal text-[12px] text-ink-mute">{lista.length} em curso · as mais paradas primeiro</span></h3>
            {#each lista as m (m.t.id)}
                <button type="button" data-minha={m.t.id} onclick={() => ir(m.t.id)} class="w-full flex items-center gap-3 px-4 py-3 border-b border-rule last:border-0 text-left hover:bg-chip transition">
                    <span class="w-9 shrink-0 font-mono text-[11px] text-ink-mute">#{m.t.id}</span>
                    <span class="min-w-0 flex-1"><span class="block truncate text-[13px] text-ink-dim" title={m.t.titulo}>{m.t.titulo}</span>
                        <span class="block truncate text-[12px] text-ink-mute"><span style="color: rgb(var(--{m.etapa.cor === 'brand' ? 'brand-text' : m.etapa.cor}))">{m.etapa.rotulo}</span> · {m.papeis}</span></span>
                    <span class="shrink-0 tabular text-[12.5px]" title="Tempo nesta etapa" style="color: rgb(var(--{m.nivel === 'marca' ? 'ink-mute' : NIVEL[m.nivel]}))">{m.parada}</span>
                </button>
            {:else}<p class="px-4 py-6 text-[13px] text-ink-mute">Nenhuma tarefa em curso com você.</p>{/each}
        {/if}
    </div>
    {#if aviso}
        <footer class="shrink-0 flex items-center justify-end gap-2.5 px-4 py-3 border-t border-line">
            <button type="button" onclick={fechar} class="h-[34px] max-md:h-11 px-3 rounded-control border border-btn-line text-ink-dim text-[12.5px] hover:text-brand hover:border-brand transition">Lembrar mais tarde</button>
            <button type="button" onclick={visto} class="h-[34px] max-md:h-11 px-3 rounded-control bg-brand text-on-brand font-semibold text-[12.5px] hover:bg-brand-bright transition">Ok, vi</button>
        </footer>
    {/if}
</Modal>
