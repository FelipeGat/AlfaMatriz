<script lang="ts">
    import { onMount } from 'svelte';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import { ui } from '../ui.svelte';
    import { arrasto } from './arrasto.svelte';
    import Coluna from './Coluna.svelte';
    import Decisao from './Decisao.svelte';
    import { aberto, funil, GANHO, PERDIDO } from './estado.svelte';
    import Filtros from './Filtros.svelte';
    import { reais } from './formato';
    import NovoLead from './NovoLead.svelte';
    import Painel from './Painel.svelte';

    onMount(() => funil.acompanhar());
    let campo = $state<HTMLInputElement>();

    let numeros = $derived.by((): Numero[] => {
        const { base } = funil;
        const soma = (l: typeof base) => l.reduce((n, x) => n + (x.valor ?? 0), 0);
        const emCurso = base.filter(aberto);
        const fechados = base.filter((l) => l.estagio === GANHO);
        const perdidos = base.filter((l) => l.estagio === PERDIDO).length;
        const comValor = fechados.filter((l) => l.valor !== null);
        const { frio } = funil.porTemperatura;
        return [
            { rotulo: 'Em negociação', valor: reais(soma(emCurso)), detalhe: plural(emCurso.length, 'lead aberto', 'leads abertos') },
            { rotulo: 'Taxa de conversão', valor: `${base.length ? Math.round((fechados.length / base.length) * 100) : 0}%`, detalhe: fechados.length ? `${fechados.length} de ${plural(base.length, 'lead', 'leads')} ${fechados.length === 1 ? 'virou' : 'viraram'} cliente` : 'ninguém virou cliente ainda' },
            { rotulo: 'Ticket médio', valor: comValor.length ? reais(Math.round(soma(comValor) / comValor.length)) : '—', detalhe: 'dos que fecharam' },
            { rotulo: 'Perdidos', valor: perdidos, detalhe: frio ? `${plural(frio, 'aberto parado', 'abertos parados')} há 15 dias ou mais` : 'nenhum aberto parado' },
        ];
    });

    function teclar(e: KeyboardEvent) {
        if (e.key !== '/' || ui.janelas.length || e.ctrlKey || e.metaKey || e.altKey || (e.target as Element).closest('input, select, textarea')) return;
        e.preventDefault();
        campo?.select();
    }
</script>

<!-- O ponteiro só volta a se mexer depois que o arrasto acaba: é a rede para quando o card some no meio. -->
<svelte:window onkeydown={teclar} onpointermove={() => { if (arrasto.lead) arrasto.largar(); }} />

{#if funil.dados}
    {#if !funil.telaCheia}<!-- No celular fica só o número: o detalhe empurraria os leads para fora da tela. -->
        <div class="shrink-0 max-md:[&_strong+span]:hidden"><Numeros lista={numeros} /></div><Filtros bind:campo />{/if}
    {#if funil.erro}<p role="status" class="shrink-0 text-[12.5px] text-warn">Não consegui atualizar: {funil.erro}</p>{/if}
    <div data-corpo-do-quadro class="relative flex-1 min-h-0 flex flex-col rounded-panel border border-line bg-board overflow-hidden">
        <!-- Na tela cheia os filtros vêm junto: sem eles, a pessoa teria de sair para procurar. -->
        {#if funil.telaCheia}<div class="shrink-0 px-3.5 pt-3"><Filtros bind:campo /></div>{/if}
        {#if !funil.dados.leads.length}
            <div class="flex-1 flex flex-col items-center justify-center gap-3 p-8 text-center">
                <p class="text-[15px] font-medium">{quadro.eu.funil.so_os_meus ? 'Nenhum lead na sua carteira' : 'Nenhum lead cadastrado'}</p>
                <p class="max-w-[360px] text-[13px] leading-[1.5] text-ink-mute">Cadastre o primeiro contato e acompanhe aqui, estágio por estágio, até virar cliente.</p>
                {#if quadro.eu.funil.incluir}<button type="button" onclick={() => (funil.criando = true)} class="h-[34px] max-md:h-11 px-3.5 rounded-control bg-brand text-on-brand text-[12.5px] font-semibold hover:bg-brand-bright">+ Novo lead</button>{/if}
            </div>
        {:else if funil.quantos && !funil.visiveis.length}
            <div data-nada-achado class="flex-1 flex flex-col items-center justify-center gap-3 p-8 text-center">
                <p class="max-w-[420px] text-[14px] text-ink-dim break-words">Nenhum lead {funil.termo ? `com “${funil.termo}”` : 'com estes filtros'}{funil.termo && funil.quantos > 1 ? ' e estes filtros' : ''}.</p>
                <button type="button" onclick={funil.limpar} class="h-[34px] max-md:h-11 px-3.5 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand">Ver todos</button>
            </div>
        {:else}
            <div role="group" aria-label="Estágio" class="lg:hidden shrink-0 flex gap-1.5 overflow-x-auto px-3 pt-3">
                {#each funil.dados.estagios as e (e.chave)}
                    {const ligado = $derived(funil.noCelular === e.chave)}
                    <button type="button" onclick={() => (funil.noCelular = e.chave)} aria-pressed={ligado} class="shrink-0 h-11 px-3 rounded-control border text-[13px] whitespace-nowrap {ligado ? 'border-brand text-ink font-semibold bg-chip' : 'border-line text-ink-mute'}">
                        {e.rotulo} <span class="ml-1 tabular text-[12px]">{funil.colunas.get(e.chave)?.length ?? 0}</span></button>
                {/each}
            </div>
            <div data-funil class="flex-1 min-h-0 max-md:flex-none flex gap-[10px] items-stretch overflow-x-auto p-3.5 max-md:p-3">
                {#each funil.dados.estagios as estagio (estagio.chave)}<Coluna {estagio} />{/each}
            </div>
        {/if}
    </div>
{:else if funil.erro}
    <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
        <p class="text-[14px] font-medium">Não consegui abrir o funil.</p>
        <p class="text-[12.5px] text-ink-mute">{funil.erro}</p>
        <button type="button" onclick={() => funil.carregar()} disabled={funil.carregando} class="h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{:else}<p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando o funil…</p>{/if}

{#if funil.dados}
    {#if funil.aberto}{#key funil.aberto}<Painel id={funil.aberto} />{/key}{/if}
    {#if funil.criando}<NovoLead />{/if}
    {#if funil.pendente}<Decisao pendente={funil.pendente} />{/if}
{/if}
