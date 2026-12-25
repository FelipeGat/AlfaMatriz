<script lang="ts">
    import { puxao } from './puxao.svelte';
    import { agenda, ultimoDia, viraANoite } from './compromissos.svelte';
    import { dias, porExtenso, semanaCurta, somarDias } from './dias';
    import PrazoNoDia from './PrazoNoDia.svelte';
    import { ui } from './ui.svelte';

    let caixa: HTMLDivElement;
    let grade = $state(0);
    // Quantas linhas cabem numa célula: o número do dia leva 24px, cada item 23.
    let cabem = $derived(Math.max(2, Math.floor((grade / 6 - 40) / 23)));
    let celulas = $derived(dias(agenda.faixa.de, agenda.faixa.ate).map((dia) => {
        const itens = agenda.doDia(dia);
        return { dia, itens, vistos: itens.length > cabem ? itens.slice(0, cabem - 1) : itens, hoje: dia === agenda.hoje, doMes: dia.slice(0, 7) === agenda.em.slice(0, 7) };
    }));
    let solta = $state('');
</script>

<div bind:this={caixa} data-mes class="min-h-0 flex-1 max-md:flex-none max-md:h-[calc(100dvh-340px)] max-md:min-h-[380px] flex flex-col overflow-hidden rounded-panel border border-line bg-board p-2 max-md:p-1.5">
    <div class="shrink-0 grid grid-cols-7 gap-1.5 pb-1 max-md:gap-1" aria-hidden="true">
        {#each Array.from({ length: 7 }, (_, i) => somarDias(agenda.faixa.de, i)) as d (d)}<span class="px-1.5 text-[12px] text-ink-mute max-md:text-center max-md:px-0">{semanaCurta(d)}</span>{/each}
    </div>
    <div bind:clientHeight={grade} class="min-h-0 flex-1 grid grid-cols-7 grid-rows-6 gap-1.5 max-md:gap-1">
        {#each celulas as c (c.dia)}
            <!-- O clique na célula toda é atalho do mouse; o teclado usa o número do dia. -->
            <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
            <div data-dia={c.dia} onclick={() => (agenda.dia = c.dia)}
                 ondragover={(e) => { e.preventDefault(); solta = c.dia; }} ondragleave={() => (solta = '')}
                 ondrop={(e) => { e.preventDefault(); solta = ''; agenda.levarPrazo(Number(e.dataTransfer?.getData('text/plain')), c.dia); }}
                 class="flex min-h-0 min-w-0 cursor-pointer flex-col gap-0.5 overflow-hidden rounded-ctl border p-1.5 max-md:p-1 transition hover:border-btn-line
                        {solta === c.dia || puxao.dias.has(c.dia) ? 'border-brand bg-brand/20' : c.hoje ? 'border-brand bg-brand/10' : 'border-line bg-panel'} {c.doMes ? '' : 'opacity-45'}">
                <button type="button" aria-label="{porExtenso(c.dia)}, {c.itens.length} na agenda" aria-current={c.hoje ? 'date' : undefined} onclick={(e) => { e.stopPropagation(); agenda.dia = c.dia; }}
                        class="shrink-0 self-start max-md:self-center h-5 min-w-5 px-1 rounded-badge text-left tabular text-[12px] {c.hoje ? 'font-semibold text-brand-text' : 'text-ink'}">{Number(c.dia.slice(8))}</button>
                <div class="min-h-0 flex flex-col gap-0.5 max-md:hidden">
                    {#each c.vistos as i (i.chave)}
                        {#if i.tarefa}<PrazoNoDia item={i} />
                        {:else}
                            {const mexe = $derived(agenda.mexe(i.compromisso!))}
                            <button type="button" data-compromisso={i.compromisso!.id} onclick={(e) => { e.stopPropagation(); ui.compromisso = i.compromisso!; }} title="{i.titulo} · {i.rotulo}{i.meta ? ` · ${i.meta}` : ''}"
                                    onpointerdown={(e) => puxao.pegar(e, i.compromisso!, c.dia, caixa, '[data-dia]')}
                                    class="group relative flex h-[21px] shrink-0 items-center gap-1.5 rounded-badge px-1.5 text-left transition hover:bg-chip {mexe ? 'cursor-grab' : ''} {puxao.c?.id === i.compromisso!.id && !puxao.copia ? 'opacity-40' : ''}">
                                <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{i.cor}))"></span>
                                <span class="min-w-0 truncate text-[11px] text-ink-dim">{#if i.compromisso!.data === c.dia}<span class="tabular text-ink-mute">{i.compromisso!.hora}</span>{/if} {i.titulo}</span>
                                {#if mexe && !viraANoite(i.compromisso!) && c.dia === ultimoDia(i.compromisso!)}<span data-puxa="dias" class="absolute inset-y-0 right-0 flex w-[9px] cursor-ew-resize items-center justify-center"><span class="h-3 w-[3px] rounded-full opacity-0 transition-opacity group-hover:opacity-100" style="background: rgb(var(--{i.cor}))"></span></span>{/if}</button>
                        {/if}
                    {/each}
                    {#if c.itens.length > c.vistos.length}<span class="shrink-0 px-1.5 text-[11px] font-medium text-ink-mute">+{c.itens.length - c.vistos.length}</span>{/if}
                </div>
                <!-- No celular a célula tem 45px: a cor diz que há algo, e o toque abre o dia. -->
                <div class="md:hidden flex flex-wrap justify-center gap-[3px]" aria-hidden="true">
                    {#each c.itens.slice(0, 6) as i (i.chave)}<span class="h-[6px] w-[6px] {i.tarefa ? 'rounded-[1px]' : 'rounded-full'}" style="background: rgb(var(--{i.cor}))"></span>{/each}
                </div>
            </div>
        {/each}
    </div>
</div>
