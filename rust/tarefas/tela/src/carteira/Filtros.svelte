<script lang="ts">
    import Icone from '../Icone.svelte';
    import MenuDoFiltro from '../MenuDoFiltro.svelte';
    import Escolha from '../monitor/Escolha.svelte';
    import { quadro } from '../quadro.svelte';
    import type { Recorte } from '../recortes.svelte';
    import { ATENCAO, carteira, LICENCAS, NOMES_DAS_ORDENS } from './estado.svelte';

    let { campo = $bindable() }: { campo?: HTMLInputElement } = $props();
    let aberto = $state('');
    let noMais = $derived(carteira.outros.filter((r) => r.escolhidos.length));
    const botao = 'h-9 max-md:h-11 px-3 max-md:px-2.5 flex items-center gap-2 rounded-control border text-[13px] font-medium whitespace-nowrap transition';
    const estado = (ligado: boolean) => (ligado ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink');
    const abrir = (qual: string) => (aberto = aberto === qual ? '' : qual);
    let dica = $derived(carteira.aba === 'clientes' ? 'Buscar cliente, CNPJ ou cidade' : 'Buscar revenda ou CNPJ');
</script>

{#snippet lista(r: Recorte)}
    {const escolhido = $derived(r.valores.find((v) => r.escolhidos.includes(v.valor)))}
    <div class="relative min-w-0">
        <button type="button" data-filtro={r.chave} onclick={() => abrir(r.chave)} aria-expanded={aberto === r.chave} class="{botao} max-w-[220px] {estado(!!escolhido)}">
            <span class="min-w-0 truncate">{escolhido?.rotulo ?? r.rotulo}</span><span class="h-2.5 w-2.5 shrink-0 text-ink-mute"><Icone nome="seta" peso={2.2} /></span></button>
        {#if aberto === r.chave}<MenuDoFiltro recortes={[r]} fechar={() => (aberto = '')} />{/if}
    </div>
{/snippet}

<div data-filtros-da-carteira class="flex flex-wrap items-center gap-2">
    <label class="flex-1 min-w-[220px] max-md:min-w-full md:max-w-[320px] flex items-center gap-2 h-9 max-md:h-11 pl-3 pr-1.5 rounded-control bg-input border text-ink-faint focus-within:border-brand transition {carteira.termo ? 'border-brand' : 'border-btn-line'}">
        <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
        <!-- O campo guarda o digitado, com os espaços; quem procura é `carteira.termo`, sem eles. -->
        <input type="search" bind:this={campo} value={carteira.pedido.busca ?? ''} oninput={(e) => carteira.filtrar({ busca: e.currentTarget.value || undefined })} aria-label={dica} placeholder={dica} autocomplete="off"
               onkeydown={(e) => { if (e.key === 'Escape' && carteira.pedido.busca) { e.preventDefault(); e.stopPropagation(); carteira.filtrar({ busca: undefined }); } }}
               class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[14px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
        {#if carteira.pedido.busca}<button type="button" onclick={() => { carteira.filtrar({ busca: undefined }); campo?.focus(); }} aria-label="Limpar a busca" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
    </label>
    {#if carteira.aba === 'clientes'}
        <div role="group" aria-label="Situação da licença" class="max-w-full flex rounded-control border border-line bg-input p-[3px] gap-[2px] overflow-x-auto">
            {#each ATENCAO as chave (chave)}
                {const l = $derived(LICENCAS[chave])}
                {const ligada = $derived(carteira.pedido.licenca === chave)}
                <button type="button" aria-pressed={ligada} title={l.dica} onclick={() => carteira.filtrar({ licenca: ligada ? undefined : chave })}
                        class="h-[28px] max-md:h-10 shrink-0 px-2.5 flex items-center justify-center gap-1.5 rounded-[5px] whitespace-nowrap text-[12.5px] font-medium transition {ligada ? 'text-ink' : 'text-ink-dim hover:bg-chip hover:text-ink'}"
                        style={ligada ? `background: rgb(var(--${l.cor}) / 0.22); box-shadow: inset 0 0 0 1px rgb(var(--${l.cor}) / 0.75)` : ''}>
                    <span class="h-2.5 w-2.5 rounded-[3px]" style="background: rgb(var(--{l.cor}))"></span>{l.varias}<span class="tabular font-normal text-ink-mute">{carteira.quantosCom(chave)}</span></button>
            {/each}
        </div>
        {@render lista(carteira.daRevenda)}
        {@render lista(carteira.doSistema)}
        <div class="relative">
            <button type="button" data-filtro="mais" onclick={() => abrir('mais')} aria-expanded={aberto === 'mais'} class="{botao} {estado(!!noMais.length)}">
                <span class="h-4 w-4 text-ink-mute"><Icone nome="funil" peso={1.6} /></span>Mais{#if noMais.length}<span class="tabular text-brand-text">{noMais.length}</span>{/if}</button>
            {#if aberto === 'mais'}<MenuDoFiltro recortes={carteira.outros} fechar={() => (aberto = '')} />{/if}
        </div>
    {:else}
        <Escolha nome="Situação" opcoes={[['', 'Todas'], ['ativo', 'Ativas'], ['inativo', 'Inativas']]} valor={carteira.pedido.status ?? ''} escolher={(status) => carteira.filtrar({ status: status || undefined })} />
        <Escolha nome="Ordem" opcoes={NOMES_DAS_ORDENS} valor={carteira.ordem} escolher={(ordem) => carteira.filtrar({ ordem: ordem === 'mensal' ? undefined : ordem })} />
    {/if}
    {#if carteira.quantos}<button type="button" onclick={carteira.limpar} class="h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Limpar</button>{/if}
    {#if !quadro.ligado}<span role="status" class="ml-auto text-[12px] text-warn">Sem conexão. Religando…</span>{/if}
</div>
