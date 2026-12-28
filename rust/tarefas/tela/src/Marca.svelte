<script lang="ts" module>
    // Os mesmos arquivos de `public/marcas`, achados pelo nome do sistema.
    const marcas = import.meta.glob<string>('../../../../public/marcas/*.{svg,png}', {
        eager: true, query: '?url', import: 'default',
    });
    const de = (slug: string) =>
        marcas[`../../../../public/marcas/${slug}.svg`] ?? marcas[`../../../../public/marcas/${slug}.png`];
</script>

<script lang="ts">
    import type { Sistema } from './tipos';
    /** O ícone que alguém enviou vale mais que o que veio no programa. */
    let { sistema, tamanho = 'h-[21px] w-[21px]' }: { sistema: Pick<Sistema, 'nome' | 'slug' | 'marca'> | undefined; tamanho?: string } = $props();
    let imagem = $derived(sistema && ((sistema.marca ? `marcas/${sistema.slug}?v=${sistema.marca}` : de(sistema.slug))));
</script>

<span title={sistema?.nome ?? 'Sem sistema'}
      class="shrink-0 {tamanho} rounded-full flex items-center justify-center overflow-hidden text-[9px] font-semibold text-ink-mute
             {sistema ? 'bg-chip' : 'border border-dashed border-ink-faint'}">
    {#if imagem}
        <img src={imagem} alt="" class="h-full w-full object-contain" />
    {:else if sistema}
        <!-- Sem o "Alfa", que é igual em quase todos e não diria qual é. -->
        <span class="font-display text-[12.5px] text-brand-text">{sistema.nome.replaceAll('Alfa', '').slice(0, 2).toUpperCase()}</span>
    {/if}
</span>
