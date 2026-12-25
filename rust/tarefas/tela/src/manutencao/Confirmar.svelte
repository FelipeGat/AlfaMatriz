<script lang="ts" module>
    export interface Pergunta { titulo: string; texto: string; trecho?: string; acao: string; fazer: () => Promise<unknown> }
</script>

<script lang="ts">
    import Modal from '../Modal.svelte';

    let { p, fechar }: { p: Pergunta; fechar: () => void } = $props();
    let indo = $state(false);
    async function confirmar() {
        indo = true;
        await p.fazer();
        fechar();
    }
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

<Modal {fechar} rotulo={p.titulo} largura={460}>
    <div class="min-h-0 overflow-y-auto px-4 py-4">
        <h2 class="font-display text-[15px] font-semibold break-words">{p.titulo}</h2>
        {#if p.trecho}<p class="mt-2.5 max-h-[120px] overflow-y-auto rounded-control bg-chip px-2.5 py-2 font-mono text-[12px] leading-[1.5] text-ink-dim whitespace-pre-wrap break-words [overflow-wrap:anywhere]">{p.trecho}</p>{/if}
        <p class="mt-2.5 text-[13px] leading-[1.5] text-ink-dim">{p.texto}</p>
    </div>
    <footer class="shrink-0 flex items-center justify-end gap-2.5 px-4 py-3 border-t border-line bg-head max-md:pb-[calc(12px+env(safe-area-inset-bottom))]">
        <button type="button" onclick={fechar} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Cancelar</button>
        <button type="button" onclick={confirmar} disabled={indo} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{p.acao}</button>
    </footer>
</Modal>
