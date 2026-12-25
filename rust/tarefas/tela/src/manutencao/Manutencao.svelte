<script lang="ts">
    import { onMount, untrack } from 'svelte';
    import IconeDoSistema from '../IconeDoSistema.svelte';
    import Atualizacoes from './Atualizacoes.svelte';
    import Erros from './Erros.svelte';
    import { ABAS, manutencao, type Aba } from './estado.svelte';
    import Programadas from './Programadas.svelte';

    let corpo = $state<HTMLElement>();

    onMount(() => manutencao.acompanhar());
    $effect(() => {
        void manutencao.caminho;
        untrack(() => manutencao.carregar());
    });
    // Aba ou página nova começa do alto; filtro fica onde a pessoa está.
    $effect(() => {
        void `${manutencao.aba}${manutencao.pagina}`;
        corpo?.scrollTo(0, 0);
    });
    const da = (aba: Aba) => (aba === 'erros' ? {} : { aba });
    function ir(e: MouseEvent, aba: Aba) {
        if (e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        if (aba !== manutencao.aba) manutencao.ir(da(aba));
    }
</script>

<nav aria-label="Manutenção" class="shrink-0 flex gap-1 border-b border-line overflow-x-auto overflow-y-hidden [scrollbar-width:none] print:hidden">
    {#each ABAS as [aba, nome, icone] (aba)}
        <a href={manutencao.endereco(da(aba))} onclick={(e) => ir(e, aba)} aria-current={manutencao.aba === aba ? 'page' : undefined}
           class="-mb-px h-9 max-md:h-11 px-3 max-md:px-2.5 shrink-0 inline-flex items-center justify-center gap-1.5 border-b-2 text-[13px] whitespace-nowrap transition {manutencao.aba === aba ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-mute hover:text-ink'}">
            <span class="h-[15px] w-[15px] max-sm:hidden"><IconeDoSistema nome={icone} /></span>{nome}</a>
    {/each}
</nav>

<div bind:this={corpo} data-corpo-da-manutencao aria-busy={manutencao.carregando} class="relative flex-1 min-h-0 max-md:flex-none overflow-y-auto">
    <!-- A folga do fim deixa o último botão da lista sair de baixo do "Conversas". -->
    <div class="flex flex-col gap-4 pb-14 print:pb-0 transition-opacity {manutencao.trocando ? 'opacity-50' : ''}">
        {#if manutencao.valor !== undefined}
            {#if manutencao.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {manutencao.erro}</p>{/if}
            {#if manutencao.erros}<Erros />{:else if manutencao.atualizacoes}<Atualizacoes />{:else if manutencao.programadas}<Programadas />{/if}
        {:else if manutencao.erro}
            <div role="alert" class="rounded-panel border border-line bg-subtle px-5 py-10 text-center">
                <p class="text-[14px] font-medium">Não consegui abrir esta tela.</p>
                <p class="mt-1 text-[12.5px] text-ink-mute">{manutencao.erro}</p>
                <button type="button" onclick={() => manutencao.carregar()} disabled={manutencao.carregando} class="mt-4 h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
            </div>
        {:else}<p role="status" class="py-16 text-center text-[13px] text-ink-mute">Carregando…</p>{/if}
    </div>
</div>
