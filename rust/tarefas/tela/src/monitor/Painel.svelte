<script lang="ts">
    import type { Snippet } from 'svelte';

    let { titulo, sub, solto = false, antes, ao_lado, children }: { titulo: string; sub?: string | null; solto?: boolean; antes?: Snippet; ao_lado?: Snippet; children: Snippet } = $props();
</script>

<section aria-label={titulo} class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
    <header class="min-h-[42px] flex flex-wrap items-center gap-x-3 gap-y-0.5 px-4 py-2 bg-head border-b border-line">
        {@render antes?.()}
        <h2 class="min-w-0 truncate font-display text-[15px] font-semibold" title={titulo}>{titulo}</h2>
        {#if sub}<span class="min-w-0 text-[12px] text-ink-mute">{sub}</span>{/if}
        {#if ao_lado}<div class="ml-auto shrink-0 flex items-center gap-2">{@render ao_lado()}</div>{/if}
    </header>
    <div class={solto ? '' : 'p-4'}>{@render children()}</div>
</section>
