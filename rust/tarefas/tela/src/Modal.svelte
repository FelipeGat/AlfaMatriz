<script lang="ts">
    import { onMount, type Snippet } from 'svelte';
    import Avisos from './Avisos.svelte';
    import { ui } from './ui.svelte';

    let { fechar, rotulo, lado = false, largura = 480, fechaFora = true, children }: {
        fechar: () => void;
        rotulo: string;
        /** Encostada à direita, na altura toda. */
        lado?: boolean;
        largura?: number;
        /** Clicar fora fecha? Não, quando há texto que se perderia. */
        fechaFora?: boolean;
        children: Snippet;
    } = $props();

    const id = $props.id();
    let caixa: HTMLDialogElement;
    let comecouFora = false;
    onMount(() => {
        caixa.showModal();
        // No painel lateral o foco fica na janela, e não no primeiro botão que calhar de vir.
        if (lado) caixa.focus();
        ui.janelas.push(id);
        return () => {
            ui.janelas = ui.janelas.filter((j) => j !== id);
        };
    });
</script>

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
<dialog bind:this={caixa} {id} tabindex="-1" aria-label={rotulo} style="width: min({largura}px, 100vw)"
        oncancel={(e) => { if (e.target === caixa) { e.preventDefault(); fechar(); } }}
        onclose={(e) => { if (e.target === caixa) fechar(); }}
        onpointerdown={(e) => (comecouFora = e.target === caixa)}
        onclick={(e) => { if (e.target === caixa && comecouFora && fechaFora) fechar(); }}
        class="p-0 outline-none text-ink bg-panel border-line backdrop:bg-black/50 max-w-none
               {lado ? 'm-0 ml-auto h-dvh max-h-none border-l' : 'm-auto max-h-[min(860px,calc(100dvh-32px))] rounded-panel border shadow-xl max-md:mb-0 max-md:rounded-b-none max-md:max-h-[92dvh]'}">
    <!-- O miolo cobre a caixa inteira: só o que está fora dela conta como clique fora. -->
    <div class="flex flex-col {lado ? 'h-full' : 'max-h-[inherit]'}">{@render children()}</div>
    {#if ui.janelas.at(-1) === id}<Avisos />{/if}
</dialog>
