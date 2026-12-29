<script lang="ts">
    import IconeDoSistema from './IconeDoSistema.svelte';
    import { moldura } from './moldura.svelte';

    let { classe }: { classe: string } = $props();
    let n = $derived(moldura.sino.nao_lidos);
</script>

<button type="button" onclick={() => moldura.trocarPainel()} aria-expanded={moldura.painel} title="Notificações" aria-label={n ? `Notificações: ${n} não ${n === 1 ? 'lida' : 'lidas'}` : 'Notificações'}
        class="relative {classe} {moldura.painel || moldura.chama ? 'bg-chip !text-ink' : ''}">
    <!-- O anel é o aviso de que algo acabou de chegar; abrir o sino o apaga. -->
    {#if moldura.chama}<span data-sino-chama class="pointer-events-none absolute inset-0 rounded-ctl ring-2 ring-crit/70 motion-safe:animate-ping"></span>{/if}
    <span class="h-[18px] w-[18px] {moldura.chama ? 'text-crit' : ''}"><IconeDoSistema nome="bell" /></span>
    {#if n}<span data-sino-numero class="absolute -top-1 -right-1 max-md:top-0.5 max-md:right-0.5 min-w-[15px] h-[15px] px-1 rounded-full bg-crit-solid text-white tabular text-[9px] font-semibold leading-[15px] text-center">{n > 99 ? '99+' : n}</span>{/if}
</button>
