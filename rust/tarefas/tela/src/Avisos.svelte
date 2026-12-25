<script lang="ts">
    import { fly } from 'svelte/transition';
    import { prefersReducedMotion } from 'svelte/motion';
    import { avisos, dispensar } from './recados.svelte';
    import Icone from './Icone.svelte';
</script>

<div class="fixed z-[60] left-1/2 -translate-x-1/2 bottom-4 max-md:bottom-[calc(84px+env(safe-area-inset-bottom))] w-[min(440px,calc(100vw-24px))] flex flex-col gap-2" aria-live="polite">
    {#each avisos as a (a.id)}
        <div role={a.erro ? 'alert' : 'status'} transition:fly={{ y: 8, duration: prefersReducedMotion.current ? 0 : 150 }}
             class="flex items-start gap-2.5 rounded-control border bg-panel-raised px-3 py-2.5 text-[13px] leading-[1.45] text-ink shadow-xl"
             style="border-color: rgb(var(--{a.erro ? 'crit' : 'good'}) / 0.5)">
            <span class="mt-0.5 h-4 w-4 shrink-0" style="color: rgb(var(--{a.erro ? 'crit' : 'good'}))"><Icone nome={a.erro ? 'alerta' : 'certo'} /></span>
            <p class="flex-1 min-w-0 break-words">{a.texto}</p>
            {#if a.acao}<button type="button" onclick={() => { a.acao!.fazer(); dispensar(a.id); }} class="-my-1.5 h-8 max-md:h-11 shrink-0 px-1 font-semibold text-brand-text underline-offset-4 hover:underline">{a.acao.nome}</button>{/if}
            <button type="button" onclick={() => dispensar(a.id)} aria-label="Fechar o aviso"
                    class="-my-1.5 -mr-1.5 h-8 w-8 max-md:h-11 max-md:w-11 shrink-0 rounded-control flex items-center justify-center text-ink-mute hover:text-ink">
                <span class="h-3.5 w-3.5"><Icone nome="fechar" /></span></button>
        </div>
    {/each}
</div>
