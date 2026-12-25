<script lang="ts">
    import { agenda, DIAS_DA_LISTA } from './compromissos.svelte';
    import { dias, maiuscula, porExtenso } from './dias';
    import ItemDaAgenda from './ItemDaAgenda.svelte';
    import { diaEMes, plural } from './texto';

    let porDia = $derived(dias(agenda.faixa.de, agenda.faixa.ate).map((dia, i) => ({ dia, nome: i === 0 ? 'Hoje' : i === 1 ? 'Amanhã' : maiuscula(porExtenso(dia)), itens: agenda.doDia(dia) })).filter((d) => d.itens.length));
</script>

<div data-lista-da-agenda class="min-h-0 flex-1 overflow-y-auto rounded-panel border border-line bg-board p-3.5 max-md:p-2.5 flex flex-col gap-5">
    {#if agenda.atrasadas.length}
        <section>
            <h3 class="mb-1.5 text-[13px] font-semibold text-crit">{plural(agenda.atrasadas.length, 'prazo vencido', 'prazos vencidos')}</h3>
            <div class="flex flex-col gap-[5px]">{#each agenda.atrasadas as i (i.chave)}<ItemDaAgenda item={i} antes={diaEMes(i.dia)} />{/each}</div>
        </section>
    {/if}
    {#each porDia as d (d.dia)}
        <section>
            <h3 class="mb-1.5 text-[13px] font-semibold {d.dia === agenda.hoje ? 'text-brand-text' : 'text-ink-dim'}">{d.nome}</h3>
            <div class="flex flex-col gap-[5px]">{#each d.itens as i (i.chave)}<ItemDaAgenda item={i} />{/each}</div>
        </section>
    {:else}<p class="py-10 text-center text-[13px] text-ink-mute">Nada marcado para os próximos {DIAS_DA_LISTA} dias{agenda.pessoas.length ? ' com estas pessoas' : ''}.</p>{/each}
</div>
