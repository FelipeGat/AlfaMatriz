<script lang="ts">
    import type { Snippet } from 'svelte';
    import Icone from '../Icone.svelte';
    import Modal from '../Modal.svelte';

    /** A janela de cadastrar e de confirmar com dados. Fechar com algo escrito avisa antes. */
    let { titulo, mexido, indo, erro = '', largura = 560, verbo = ['Cadastrar', 'Cadastrando…'], fechar, salvar, children }: {
        titulo: string; mexido: boolean; indo: boolean; erro?: string; largura?: number; verbo?: [string, string]; fechar: () => void; salvar: () => void; children: Snippet;
    } = $props();
    let descartar = $state(false);
    function sair() {
        if (indo) return;
        if (mexido && !descartar) descartar = true;
        else fechar();
    }
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

<Modal fechar={sair} fechaFora={!mexido} rotulo={titulo} {largura}>
    <form onsubmit={(e) => { e.preventDefault(); if (!indo) salvar(); }} oninput={() => (descartar = false)} class="flex min-h-0 flex-col">
        <header class="shrink-0 flex items-center gap-2 px-4 py-3 border-b border-line">
            <h2 class="min-w-0 flex-1 truncate font-display text-[15px] font-semibold">{titulo}</h2>
            <button type="button" onclick={sair} aria-label="Fechar" class="shrink-0 h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink"><span class="h-4 w-4"><Icone nome="fechar" /></span></button>
        </header>
        <div class="min-h-0 overflow-y-auto overscroll-contain px-4 py-4">{@render children()}</div>
        {#if erro}<p role="alert" class="shrink-0 flex items-start gap-2.5 px-4 py-3 border-t border-line bg-crit-tint text-[13px] leading-[1.45]"><span class="mt-0.5 h-4 w-4 shrink-0 text-crit"><Icone nome="alerta" /></span><span class="min-w-0 [overflow-wrap:anywhere]">{erro}</span></p>{/if}
        <footer class="shrink-0 flex flex-wrap items-center justify-end gap-2.5 px-4 py-3 border-t border-line bg-head max-md:pb-[calc(12px+env(safe-area-inset-bottom))]">
            {#if descartar}<p role="alert" class="min-w-0 flex-1 text-[12.5px] text-ink-dim">Fechar perde o que você escreveu.</p>{/if}
            <button type="button" onclick={sair} class="{botao} border {descartar ? 'border-crit text-crit hover:bg-crit-tint' : 'border-btn-line text-ink-dim hover:text-ink'}">{descartar ? 'Descartar' : 'Cancelar'}</button>
            <button type="submit" disabled={indo} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{verbo[indo ? 1 : 0]}</button>
        </footer>
    </form>
</Modal>
