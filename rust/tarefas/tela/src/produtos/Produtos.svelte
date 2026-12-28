<script lang="ts">
    import { onMount } from 'svelte';
    import { reais } from '../funil/formato';
    import Icone, { type Desenho } from '../Icone.svelte';
    import Escolha from '../monitor/Escolha.svelte';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import Cartoes from './Cartoes.svelte';
    import { inteiro, produtos, type Aba } from './estado.svelte';
    import Internos from './Internos.svelte';
    import Lista from './Lista.svelte';
    import Novo from './Novo.svelte';
    import Painel from './Painel.svelte';

    onMount(() => produtos.acompanhar());
    let { incluir } = $derived(quadro.eu.produtos);
    let numeros = $derived.by((): Numero[] => {
        const { mensal, licencas, pendentes } = produtos;
        const rendem = produtos.produtos.filter((p) => p.mensal > 0).length;
        return [
            { rotulo: 'Receita por mês', valor: reais(mensal), detalhe: mensal ? `${reais(mensal * 12)} por ano` : 'nenhum produto rende ainda' },
            { rotulo: 'Licenças ativas', valor: inteiro(licencas), detalhe: 'nos produtos ativos' },
            { rotulo: 'Preço médio por licença', valor: licencas ? reais(Math.round(mensal / licencas)) : '—', detalhe: `${plural(rendem, 'produto rende', 'produtos rendem')} hoje` },
            { rotulo: 'Sem preço de atacado', valor: pendentes.length, tom: pendentes.length ? 'warn' : undefined, detalhe: pendentes.length ? (produtos.soPendentes ? 'mostrando só estes' : 'ficam fora do faturamento · ver quais') : 'todos têm preço', filtro: pendentes.length ? { ligado: produtos.soPendentes, alternar: produtos.filtrarPendentes } : undefined },
        ];
    });
    const ABAS: [Aba, string, Desenho][] = [['produtos', 'Produtos', 'cubo'], ['internos', 'Sistemas internos', 'ajustes']];
</script>

{#if produtos.dados}
    <div class="shrink-0 flex items-end gap-2 border-b border-line">
        <nav aria-label="Produtos e sistemas internos" class="flex min-w-0 max-md:flex-1 gap-1">
            {#each ABAS as [aba, nome, icone] (aba)}
                {const aqui = $derived(produtos.aba === aba)}
                <button type="button" onclick={() => { if (!aqui) produtos.trocarAba(aba); }} aria-current={aqui ? 'page' : undefined}
                        class="-mb-px h-9 max-md:h-11 px-3 max-md:px-1 max-md:flex-1 inline-flex items-center justify-center gap-1.5 border-b-2 text-[13px] whitespace-nowrap transition {aqui ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-mute hover:text-ink'}">
                    <span class="h-[15px] w-[15px]"><Icone nome={icone} peso={1.7} /></span>{nome}<span class="tabular font-normal text-ink-mute">{produtos[aba].length}</span></button>
            {/each}
        </nav>
    </div>
    <!-- A folga do fim deixa o último botão da lista sair de baixo do "Conversas". -->
    <div data-corpo-dos-produtos class="pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0">
        {#if produtos.aba === 'produtos'}
            <Numeros lista={numeros} />
        {/if}
        {#if produtos.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {produtos.erro}</p>{/if}
        {#if !produtos[produtos.aba].length}
            {const interno = $derived(produtos.aba === 'internos')}
            <div class="flex flex-col items-center justify-center gap-3 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
                <p class="text-[15px] font-medium">{interno ? 'Nenhum sistema interno cadastrado' : 'Nenhum produto cadastrado'}</p>
                <p class="max-w-[400px] text-[13px] leading-[1.5] text-ink-mute">{interno ? 'São os que a Alfa usa para trabalhar e não vende. Cadastrados, as tarefas podem apontar para eles.' : 'Cadastre o que a Alfa vende e diga quanto cada revenda paga.'}</p>
                {#if incluir}<button type="button" onclick={() => (produtos.criando = interno ? 'interno' : 'produto')} class="h-[34px] max-md:h-11 px-3.5 rounded-control bg-brand text-on-brand text-[12.5px] font-semibold hover:bg-brand-bright">{interno ? '+ Novo sistema interno' : '+ Novo produto'}</button>{/if}
            </div>
        {:else if produtos.aba === 'internos'}<Internos />
        {:else}
            <div class="flex flex-wrap items-center gap-2">
                <Escolha nome="Como ver" opcoes={[['lista', 'Lista'], ['cartoes', 'Cartões']]} valor={produtos.cartoes ? 'cartoes' : 'lista'} escolher={(v) => produtos.trocarModo(v === 'cartoes')} />
                {#if produtos.soPendentes}<button type="button" onclick={produtos.filtrarPendentes} class="h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Ver todos os produtos</button>{/if}
                {#if !quadro.ligado}<span role="status" class="ml-auto text-[12px] text-warn">Sem conexão. Religando…</span>{/if}
            </div>
            {#if produtos.cartoes}<Cartoes />{:else}<Lista />{/if}
        {/if}
    </div>
{:else if produtos.erro}
    <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
        <p class="text-[14px] font-medium">Não consegui abrir os produtos.</p>
        <p class="text-[12.5px] text-ink-mute">{produtos.erro}</p>
        <button type="button" onclick={() => produtos.carregar()} disabled={produtos.carregando} class="h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{:else}<p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando…</p>{/if}

{#if produtos.dados}
    {#if produtos.aberto}{#key produtos.aberto}<Painel id={produtos.aberto} />{/key}{/if}
    {#if produtos.criando}<Novo natureza={produtos.criando} />{/if}
{/if}
