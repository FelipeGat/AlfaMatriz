<script lang="ts">
    import type { Snippet } from 'svelte';
    import Icone from '../Icone.svelte';

    /** A barra de cima dos painéis: o que é, as ações e fechar. Remover pede dois cliques e diz o que acontece. */
    let { titulo, fechar, remover, avisoDeRemover = '', oQue, itens }: {
        titulo: string; fechar: () => void; remover?: () => Promise<void>; avisoDeRemover?: string; oQue: string; itens?: Snippet;
    } = $props();
    let menu = $state(false);
    let removendo = $state<'pergunta' | 'indo' | null>(null);
    let lugar = $state<HTMLElement>();
    const recolher = () => { menu = false; removendo = null; };
    async function seguir() {
        if (removendo === 'indo') return;
        if (!removendo) return void (removendo = 'pergunta');
        removendo = 'indo';
        await remover!();
        removendo = null;
    }
    const botao = 'h-[30px] max-md:h-11 w-[30px] max-md:w-11 rounded-control inline-flex items-center justify-center text-ink-dim transition hover:bg-chip hover:text-ink';
</script>

<svelte:window onclick={(e) => { if (menu && !lugar?.contains(e.target as Node)) recolher(); }} />

<header class="shrink-0 flex h-[52px] items-center gap-1 border-b border-rule pl-4 pr-2.5 sm:pl-5">
    <p class="min-w-0 flex-1 truncate text-[12.5px] text-ink-mute">{titulo}</p>
    {#if itens || remover}
        <!-- svelte-ignore a11y_no_static_element_interactions -->
        <div class="relative" bind:this={lugar} onkeydown={(e) => { if (e.key === 'Escape' && menu) { e.preventDefault(); e.stopPropagation(); recolher(); } }}>
            <button type="button" onclick={() => { menu = !menu; removendo = null; }} aria-label="Mais ações" title="Mais ações" aria-expanded={menu} class={botao}><span class="h-[18px] w-[18px]"><Icone nome="reticencias" peso={2} /></span></button>
            {#if menu}
                <div class="absolute right-0 top-full z-20 mt-1 w-[260px] rounded-panel border border-line bg-panel-raised overflow-hidden shadow-xl">
                    <!-- Escolheu, o menu sai da frente. -->
                    <!-- svelte-ignore a11y_click_events_have_key_events -->
                    <div onclick={(e) => { if ((e.target as Element).closest('button')) recolher(); }}>{@render itens?.()}</div>
                    {#if remover}
                        <button type="button" onclick={seguir} disabled={removendo === 'indo'} class="flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium transition"
                                style={removendo ? 'background: rgb(var(--crit)); color: rgb(var(--on-brand))' : 'color: rgb(var(--crit))'}>
                            <span class="h-4 w-4 shrink-0"><Icone nome="lixo" peso={1.7} /></span>{removendo === 'indo' ? 'Removendo…' : removendo ? 'Confirmar' : `Remover ${oQue}`}</button>
                        {#if removendo}<p class="px-3 py-2 text-[12px] leading-[1.4] text-ink-dim">{avisoDeRemover}</p>{/if}
                    {/if}
                </div>
            {/if}
        </div>
    {/if}
    <button type="button" onclick={fechar} aria-label="Fechar" class={botao}><span class="h-[17px] w-[17px]"><Icone nome="fechar" /></span></button>
</header>
