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
    let { sistema }: { sistema: Sistema | undefined } = $props();
    let imagem = $derived(sistema && (de(sistema.slug) ?? (sistema.marca ? `marcas/${sistema.slug}` : undefined)));
</script>

<span title={sistema?.nome ?? 'Sem sistema'}
      class="shrink-0 h-[21px] w-[21px] rounded-full flex items-center justify-center overflow-hidden text-[9px] font-semibold text-ink-mute
             {sistema ? 'bg-chip' : 'border border-dashed border-ink-faint'}">
    {#if imagem}
        <img src={imagem} alt="" class="h-full w-full object-contain" />
    {:else if sistema}
        <!-- Sem o "Alfa", que é igual em quase todos e não diria qual é. -->
        <span class="font-display text-[12.5px] text-brand-text">{sistema.nome.replaceAll('Alfa', '').slice(0, 2).toUpperCase()}</span>
    {/if}
</span>
