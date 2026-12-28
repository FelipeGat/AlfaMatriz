<script lang="ts" module>
    /** O nome desenhado de cada produto. `-claro` é o do tema claro, para as marcas que têm letra branca. */
    const desenhados = import.meta.glob<string>('../../../../../public/marcas/*-wordmark*.png', { eager: true, query: '?url', import: 'default' });
    const de = (nome: string) => desenhados[`../../../../../public/marcas/${nome}.png`];
</script>

<script lang="ts">
    import Marca from '../Marca.svelte';
    import { achatar } from '../texto';
    import { ui } from '../ui.svelte';
    import type { Produto } from './tipos';
    let { p }: { p: Produto } = $props();
    // Sistema que mudou de nome tem o desenho do nome antigo: aí vale o nome escrito.
    let mesmo = $derived(achatar(p.nome).replace(/[^a-z0-9]/g, '') === p.slug.replace(/[^a-z0-9]/g, ''));
    let imagem = $derived(mesmo && ((ui.claro && de(`${p.slug}-wordmark-claro`)) || de(`${p.slug}-wordmark`)));
</script>

{#if imagem}<img src={imagem} alt={p.nome} decoding="async" class="h-[26px] w-auto max-w-full object-contain object-left">
{:else}<span class="flex min-h-[26px] min-w-0 items-center gap-2 font-display text-[17px] font-semibold leading-[1.25]"><Marca sistema={p} /><span class="min-w-0 [overflow-wrap:anywhere]">{p.nome}</span></span>{/if}
