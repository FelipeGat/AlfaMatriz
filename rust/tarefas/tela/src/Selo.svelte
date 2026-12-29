<script lang="ts">
    import type { Snippet } from 'svelte';
    let { cor = null, dica, children }: { cor?: string | null; dica?: string; children: Snippet } = $props();
    // A marca cheia não se lê como letra; a versão de texto dela, sim.
    let tinta = $derived(cor === 'brand' ? 'brand-text' : cor);
</script>

<span title={dica} class="inline-block px-1.5 py-0.5 rounded-badge text-[11px] font-semibold whitespace-nowrap"
      style={cor ? `background: rgb(var(--${cor}) / var(--tint-alpha)); color: rgb(var(--${tinta}))` : 'background: var(--chip); color: rgb(var(--ink-mute))'}>{@render children()}</span>
