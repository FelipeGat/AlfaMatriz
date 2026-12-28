<script lang="ts">
    import type { Snippet } from 'svelte';
    /** Uma casa da ficha: o nome em cima, o valor embaixo. `casas` é a largura, de 6: no celular e no computador. */
    let { rotulo, vazio = false, editavel = false, casas = 'col-span-6 sm:col-span-3', children }: {
        rotulo: string; vazio?: boolean; editavel?: boolean; casas?: string; children: Snippet;
    } = $props();
</script>

<!-- Editável, o valor se lê como texto e o controle de verdade fica por cima, transparente. -->
<div class="{casas} min-w-0 bg-panel">
    <svelte:element this={editavel ? 'label' : 'div'} class="relative block h-full px-3.5 py-2.5 {editavel ? 'transition hover:bg-chip focus-within:shadow-[inset_0_0_0_1px_rgb(var(--brand))]' : ''}">
        <span class="block text-[12px] leading-[16px] text-ink-mute">{rotulo}</span>
        <span class="mt-0.5 flex min-h-[22px] max-md:min-h-[26px] min-w-0 items-center gap-2 text-[13.5px] max-md:text-[16px] {vazio ? 'text-ink-faint' : 'font-medium text-ink'}">{@render children()}</span>
    </svelte:element>
</div>
