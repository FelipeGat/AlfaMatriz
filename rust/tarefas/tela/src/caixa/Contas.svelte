<script lang="ts">
    import Icone from '../Icone.svelte';
    import Selo from '../Selo.svelte';
    import { caixa, falado, tipoDaConta } from './estado.svelte';
    import type { Conta } from './tipos';

    let antigas = $derived(caixa.contas.filter((c) => !c.ativa));
    let abertas = $state(false);
    // Com uma conta só, escolher não muda nada: o clique abre a ficha dela.
    let escolhe = $derived(caixa.contas.length > 1);
    let vistas = $derived(abertas || (caixa.escolhida && !caixa.escolhida.ativa) ? caixa.contas : caixa.ativas);
    const sobre = (c: Conta) => [tipoDaConta(c.tipo), c.banco && `banco ${c.banco}`, c.agencia && `ag. ${c.agencia}`, c.numero && `conta ${c.numero}`].filter(Boolean).join(' · ');
</script>

<section aria-label="Contas" class="min-w-0">
    <h2 class="px-4 pt-3.5 text-[12px] text-ink-mute">{caixa.escolhida ? 'Mostrando só a conta marcada' : 'Contas'}</h2>
    <ul class="mt-1 pb-1.5">
        {#each vistas as c (c.id)}
            {const marcada = $derived(caixa.escolhida?.id === c.id)}
            <li data-conta={c.id} class="flex items-center pr-2 transition {marcada ? 'bg-nav-active' : 'hover:bg-chip'}">
                <button type="button" onclick={() => (escolhe ? caixa.escolher(c.id) : caixa.abrir(c.id))} aria-pressed={escolhe ? marcada : undefined} title={escolhe ? (marcada ? 'Voltar a todas as contas' : 'Ver só esta conta') : 'Abrir a conta'} class="flex min-w-0 flex-1 items-center gap-3 py-2.5 pl-4 pr-1.5 text-left">
                    <span class="min-w-0 flex-1"><span class="flex min-w-0 items-center gap-2"><span class="min-w-0 truncate text-[14px] font-semibold" title={c.nome}>{c.nome}</span>{#if !c.ativa}<Selo>Desativada</Selo>{/if}</span><span class="block truncate text-[12px] text-ink-mute" title={sobre(c)}>{sobre(c)}</span></span>
                    <span class="shrink-0 tabular text-[14px] font-semibold {c.saldo < 0 ? 'text-crit' : ''}">{falado(c.saldo)}</span>
                </button>
                <button type="button" onclick={() => caixa.abrir(c.id)} aria-label="Abrir {c.nome}" title="Abrir a conta" class="flex h-9 w-9 max-md:h-11 max-md:w-11 shrink-0 items-center justify-center rounded-control text-ink-mute transition hover:text-brand"><span class="h-4 w-4"><Icone nome="proxima" /></span></button>
            </li>
        {/each}
    </ul>
    {#if antigas.length && !(caixa.escolhida && !caixa.escolhida.ativa)}<button type="button" onclick={() => (abertas = !abertas)} aria-expanded={abertas} class="mb-2 ml-4 min-h-[28px] max-md:min-h-11 text-[12.5px] font-medium text-brand-text underline-offset-4 hover:underline">{abertas ? 'Esconder as desativadas' : antigas.length === 1 ? 'Ver a desativada' : `Ver as ${antigas.length} desativadas`}</button>{/if}
</section>
