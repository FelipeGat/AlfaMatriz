<script lang="ts">
    import type { Snippet } from 'svelte';
    import { monitor, type Pedido } from './estado.svelte';

    /** Um link para outra tela do Monitor. Com Ctrl ou ⌘, outra aba do navegador. */
    let { para, classe = '', dica, atual, children }: { para: Pedido; classe?: string; dica?: string; atual?: boolean; children: Snippet } = $props();

    function ir(e: MouseEvent) {
        if (e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        monitor.ir(para);
    }
</script>

<a href={monitor.endereco(para)} onclick={ir} title={dica} aria-current={atual ? 'page' : undefined} class={classe}>{@render children()}</a>
