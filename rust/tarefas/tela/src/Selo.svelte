<script lang="ts">
    import type { Snippet } from 'svelte';
    let { cor = null, dica, children }: { cor?: string | null; dica?: string; children: Snippet } = $props();
</script>

<span title={dica} class="inline-block px-1.5 py-0.5 rounded-badge text-[11px] font-semibold whitespace-nowrap"
      style={cor ? `background: rgb(var(--${cor}) / var(--tint-alpha)); color: rgb(var(--${cor}))` : 'background: var(--chip); color: rgb(var(--ink-mute))'}>{@render children()}</span>
