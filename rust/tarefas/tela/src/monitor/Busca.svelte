<script lang="ts">
    import Icone from '../Icone.svelte';
    import { monitor } from './estado.svelte';

    let { dica }: { dica: string } = $props();
</script>

<label class="relative w-[260px] max-md:w-full">
    <span class="sr-only">{dica}</span>
    <span class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-mute"><Icone nome="busca" /></span>
    <!-- O valor do campo é o digitado, com os espaços; quem procura é `monitor.busca`, sem eles. -->
    <input type="search" value={monitor.pedido.busca ?? ''} oninput={(e) => monitor.filtrar({ busca: e.currentTarget.value })} onkeydown={(e) => { if (e.key === 'Escape' && monitor.pedido.busca) { e.stopPropagation(); monitor.filtrar({ busca: '' }); } }}
           placeholder={dica} class="h-9 max-md:h-11 w-full rounded-control border-line bg-input py-0 pl-8 pr-2 text-[13px] max-md:text-[16px] placeholder:text-ink-mute">
</label>
