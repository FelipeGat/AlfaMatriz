<script lang="ts">
    import Icone from '../Icone.svelte';
    import type { PorPeriodo } from './periodo.svelte';

    let { lista, dica }: { lista: PorPeriodo<any>; dica: string } = $props();
    let campo = $state<HTMLInputElement>();
</script>

<label class="flex-1 min-w-[220px] max-md:min-w-full md:max-w-[300px] flex items-center gap-2 h-9 max-md:h-11 pl-3 pr-1.5 rounded-control bg-input border text-ink-faint focus-within:border-brand transition {lista.termo ? 'border-brand' : 'border-btn-line'}">
    <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
    <input type="search" bind:this={campo} value={lista.pedido.busca ?? ''} oninput={(e) => lista.filtrar({ busca: e.currentTarget.value || undefined })} aria-label={dica} placeholder={dica} autocomplete="off"
           onkeydown={(e) => { if (e.key === 'Escape' && lista.pedido.busca) { e.preventDefault(); e.stopPropagation(); lista.filtrar({ busca: undefined }); } }}
           class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[14px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
    {#if lista.pedido.busca}<button type="button" onclick={() => { lista.filtrar({ busca: undefined }); campo?.focus(); }} aria-label="Limpar a busca" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
</label>
