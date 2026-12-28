<script lang="ts">
    import type { Snippet } from 'svelte';
    let { children }: { children: Snippet } = $props();
</script>

<!-- O fio entre as casas é o fundo aparecendo: cada linha precisa somar 6. -->
<div class="grid grid-cols-6 gap-px overflow-hidden rounded-lg border border-line bg-[color:var(--rule)] bg-clip-padding">{@render children()}</div>
