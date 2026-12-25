<script lang="ts" module>
    import type { Pedido } from './estado.svelte';
    import type { Tom } from './formato';

    export interface Numero { rotulo: string; valor: string | number; detalhe?: string | null; tom?: Tom; para?: Pedido; }
</script>

<script lang="ts">
    import Ir from './Ir.svelte';

    let { lista }: { lista: Numero[] } = $props();
</script>

{#snippet miolo(n: Numero)}
    <span class="block text-[12px] text-ink-mute">{n.rotulo}</span>
    <strong class="mt-1.5 block font-display tabular text-[25px] {String(n.valor).length > 12 ? 'max-md:text-[17px]' : 'max-md:text-[21px]'} leading-none font-semibold tracking-[-0.02em]" style={n.tom ? `color: rgb(var(--${n.tom}))` : undefined}>{n.valor}</strong>
    {#if n.detalhe}<span class="mt-2 block text-[12px] text-ink-mute">{n.detalhe}</span>{/if}
{/snippet}

<!-- Uma faixa só, dividida por fios: cartão por número pesaria mais que o número. -->
<ul data-numeros class="numeros rounded-panel border border-line bg-line overflow-hidden" style="--quantos: {lista.length}">
    {#each lista as n (n.rotulo)}
        <li class="bg-canvas"><div class="h-full bg-subtle">
            {#if n.para}<Ir para={n.para} classe="block h-full px-4 py-3.5 transition hover:bg-chip">{@render miolo(n)}</Ir>
            {:else}<div class="px-4 py-3.5">{@render miolo(n)}</div>{/if}
        </div></li>
    {/each}
</ul>
