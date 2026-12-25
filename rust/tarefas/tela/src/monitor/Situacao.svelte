<script lang="ts">
    import Selo from '../Selo.svelte';
    import type { Tom } from './formato';

    let { tom, texto, ponto = true, dica }: { tom: Tom; texto: string; ponto?: boolean; dica?: string } = $props();
</script>

<Selo cor={tom} {dica}>{#if ponto}<span aria-hidden="true" class="mr-1.5 inline-block h-[6px] w-[6px] rounded-full align-[1px]" style="background: {tom ? `rgb(var(--${tom}))` : 'rgb(var(--ink-faint))'}"></span>{/if}{texto}</Selo>
