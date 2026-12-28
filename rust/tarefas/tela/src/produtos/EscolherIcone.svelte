<script lang="ts">
    import type { Snippet } from 'svelte';
    import { recusaDoIcone } from './estado.svelte';

    /** O botão que abre a escolha de arquivo e já confere o que veio. */
    let { escolher, desligado = false, children }: { escolher: (f: File) => void; desligado?: boolean; children: Snippet } = $props();
    let campo: HTMLInputElement;
    let erro = $state('');
    function veio() {
        const f = campo.files?.[0];
        campo.value = '';
        if (!f) return;
        erro = recusaDoIcone(f) ?? '';
        if (!erro) escolher(f);
    }
</script>

<input bind:this={campo} type="file" accept="image/png,image/webp,image/jpeg" onchange={veio} class="hidden" tabindex="-1" aria-label="Arquivo do ícone">
<button type="button" onclick={() => campo.click()} disabled={desligado} class="h-[34px] max-md:h-11 px-3.5 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">{@render children()}</button>
{#if erro}<p role="alert" class="w-full text-[12.5px] text-crit">{erro}</p>{/if}
