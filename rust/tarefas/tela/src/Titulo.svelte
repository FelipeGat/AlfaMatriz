<script lang="ts">
    import type { Snippet } from 'svelte';
    import Icone, { type Desenho } from './Icone.svelte';
    let { icone, dica, children, ao_lado }: { icone: Desenho; dica?: string; children: Snippet; ao_lado?: Snippet } = $props();
</script>

<div class="flex items-center gap-2">
    <span class="h-[15px] w-[15px] shrink-0 text-ink-mute"><Icone nome={icone} peso={1.7} /></span>
    <h3 class="text-[13px] font-semibold" title={dica}>{@render children()}</h3>
    {@render ao_lado?.()}
</div>
