<script lang="ts">
    import type { PorPeriodo } from './periodo.svelte';
    /** Antes da primeira resposta: carregando, ou não deu. */
    let { lista }: { lista: PorPeriodo<any> } = $props();
</script>

{#if lista.erro}
    <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
        <p class="text-[14px] font-medium">Não consegui abrir {lista.nome}.</p>
        <p class="text-[12.5px] text-ink-mute">{lista.erro}</p>
        <button type="button" onclick={() => lista.carregar()} disabled={lista.carregando} class="h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{:else}<p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando…</p>{/if}
