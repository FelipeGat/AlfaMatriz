<script lang="ts">
    import { untrack } from 'svelte';
    import { agenda } from './compromissos.svelte';
    import { maiuscula, porExtenso, somarDias } from './dias';
    import Icone from './Icone.svelte';
    import ItemDaAgenda from './ItemDaAgenda.svelte';
    import Modal from './Modal.svelte';
    import { quadro } from './quadro.svelte';
    import Sinal from './Sinal.svelte';
    import { nomeCurto } from './texto';

    /** Tudo o que há num dia, e quanto cada pessoa tem nele. */
    let { dia }: { dia: string } = $props();
    let itens = $derived(agenda.doDia(dia));
    let carga = $derived([...agenda.carga(dia)].flatMap(([id, n]) => { const p = quadro.pessoas.get(id); return p ? [{ p, n }] : []; }).sort((a, b) => b.n - a.n || a.p.nome.localeCompare(b.p.nome)));
    $effect(() => {
        const d = dia;
        untrack(() => agenda.cobrir(d, d));
    });
    const botao = 'shrink-0 h-[30px] w-[30px] max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute transition hover:bg-chip hover:text-ink';
</script>

<Modal fechar={() => (agenda.dia = null)} rotulo="Agenda de {porExtenso(dia)}" lado largura={380}>
    <header class="shrink-0 flex h-[52px] items-center gap-1 border-b border-rule pl-4 pr-2.5">
        <h2 class="min-w-0 flex-1 truncate font-display text-[15px] font-semibold" aria-live="polite">{dia === agenda.hoje ? 'Hoje, ' : ''}{dia === agenda.hoje ? porExtenso(dia).split(', ')[1] : maiuscula(porExtenso(dia))}</h2>
        <button type="button" onclick={() => (agenda.dia = somarDias(dia, -1))} aria-label="Dia anterior" class={botao}><span class="h-3.5 w-3.5"><Icone nome="anterior" /></span></button>
        <button type="button" onclick={() => (agenda.dia = somarDias(dia, 1))} aria-label="Próximo dia" class={botao}><span class="h-3.5 w-3.5"><Icone nome="proxima" /></span></button>
        <button type="button" onclick={() => (agenda.dia = null)} aria-label="Fechar" class={botao}><span class="h-[17px] w-[17px]"><Icone nome="fechar" /></span></button>
    </header>
    <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 py-4 flex flex-col gap-1.5">
        <!-- Com uma pessoa só não há o que comparar. -->
        {#if carga.length > 1}
            <ul aria-label="Quanto cada pessoa tem neste dia" class="mb-2.5 flex flex-wrap gap-1.5">
                {#each carga as { p, n } (p.id)}
                    <li class="flex h-7 items-center gap-1.5 rounded-full pl-1 pr-2.5 text-[12px] font-medium {n >= 3 ? 'text-warn' : 'text-ink-dim'}" style="background: {n >= 3 ? 'rgb(var(--warn) / var(--tint-alpha))' : 'var(--chip)'}" title={n >= 3 ? 'Dia cheio' : undefined}>
                        <Sinal v={{ valor: '', rotulo: p.nome, pessoa: p, n: null }} tamanho={20} />{nomeCurto(p.nome)}<span class="tabular font-semibold">{n}</span></li>
                {/each}
            </ul>
        {/if}
        {#each itens as i (i.chave)}<ItemDaAgenda item={i} emPe />
        {:else}<p class="py-10 text-center text-[13px] text-ink-mute">Nada agendado neste dia{agenda.pessoas.length ? ' com estas pessoas' : ''}.</p>{/each}
    </div>
    {#if quadro.eu.agenda.incluir}
        <footer class="shrink-0 border-t border-line px-4 py-3 max-md:pb-[calc(12px+env(safe-area-inset-bottom))]">
            <button type="button" onclick={() => agenda.novo({ data: dia })} class="h-[34px] max-md:h-11 w-full rounded-control bg-brand text-[12.5px] font-semibold text-on-brand transition hover:bg-brand-bright">+ Novo compromisso</button>
        </footer>
    {/if}
</Modal>
