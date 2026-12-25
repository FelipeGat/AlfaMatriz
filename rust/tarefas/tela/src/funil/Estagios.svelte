<script lang="ts">
    import { funil } from './estado.svelte';
    import type { Lead } from './tipos';
    /** Para onde o lead pode ir: qualquer estágio, menos o de agora. */
    let { lead, escolheu }: { lead: Lead; escolheu?: () => void } = $props();
    let raiz: HTMLDivElement;
    $effect(() => {
        raiz.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        raiz.querySelector('button')?.focus({ preventScroll: true });
    });
</script>

<div bind:this={raiz} role="group" aria-label="Mover para" class="flex flex-col gap-0.5">
    {#each funil.dados!.estagios.filter((e) => e.chave !== lead.estagio) as e (e.chave)}
        <button type="button" onclick={() => { escolheu?.(); funil.mover(lead, e.chave); }} class="flex h-[30px] max-md:h-11 w-full items-center gap-2 rounded-tile px-2 text-left text-[12.5px] text-ink-dim transition hover:bg-chip hover:text-ink focus-visible:bg-chip">
            <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{e.cor}))"></span>{e.rotulo}</button>
    {/each}
</div>
