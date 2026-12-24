<script lang="ts">
    import type { Snippet } from 'svelte';
    let { rotulo, vazio = false, editavel = false, dica, children }: {
        rotulo: string; vazio?: boolean; editavel?: boolean; dica?: string; children: Snippet;
    } = $props();
</script>

<!-- Editável, o valor se lê como texto e o controle de verdade fica por cima, transparente. -->
<div class="grid grid-cols-[98px_minmax(0,1fr)] items-center min-h-[34px] max-md:min-h-11" title={dica}>
    <span class="text-[12.5px] text-ink-mute">{rotulo}</span>
    <div class="relative flex min-h-[30px] max-md:min-h-11 min-w-0 items-center gap-[7px] rounded-control text-[13px]
                {vazio ? 'text-ink-faint' : 'font-medium text-ink'} {editavel ? '-mx-2 px-2 transition hover:bg-chip focus-within:ring-1 focus-within:ring-brand' : ''}">
        {@render children()}
    </div>
</div>
