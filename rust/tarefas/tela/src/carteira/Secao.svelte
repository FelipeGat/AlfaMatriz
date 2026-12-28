<script lang="ts">
    import type { Snippet } from 'svelte';
    let { titulo, nota, ao_lado, children }: { titulo: string; nota?: string; ao_lado?: Snippet; children: Snippet } = $props();
</script>

<section aria-label={titulo}>
    <div class="flex min-h-[28px] items-center gap-2"><h3 class="text-[13.5px] font-semibold">{titulo}</h3>{#if ao_lado}<div class="ml-auto">{@render ao_lado()}</div>{/if}</div>
    {#if nota}<p class="mb-1 text-[12.5px] leading-[1.45] text-ink-mute">{nota}</p>{/if}
    <div class="mt-1.5">{@render children()}</div>
</section>
