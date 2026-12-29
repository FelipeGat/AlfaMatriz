<script lang="ts">
    import type { Snippet } from 'svelte';
    import Icone from '../Icone.svelte';
    import MenuDoFiltro from '../MenuDoFiltro.svelte';
    import type { Recorte } from '../recortes.svelte';
    import Busca from './Busca.svelte';
    import type { Lista } from './lancamentos.svelte';
    import EscolherPeriodo from './EscolherPeriodo.svelte';

    /** `mais`: o que só uma das telas filtra, com a cara dos outros botões. */
    let { lista, dica, recortes, mais }: { lista: Lista; dica: string; recortes: Recorte[]; mais?: Snippet<[string]> } = $props();
    let aberto = $state('');
    const botao = 'h-9 max-md:h-11 px-3 max-md:px-2.5 flex items-center gap-2 rounded-control border text-[13px] font-medium whitespace-nowrap transition';
    const estado = (ligado: boolean) => (ligado ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink');
</script>

<div {...{ [`data-filtros-das-${lista.modo.tela}`]: '' }} class="shrink-0 flex flex-wrap items-center gap-2">
    <EscolherPeriodo {lista} nome="Mês das {lista.modo.varios}" />
    <Busca {lista} {dica} />
    <select aria-label="Situação" value={lista.situacao ?? ''} onchange={(e) => lista.filtrar({ situacao: e.currentTarget.value || undefined })} class="{botao} py-0 !pr-8 {estado(!!lista.situacao)}">
        <option value="">Situação: todas</option>{#each Object.entries(lista.situacoes) as [v, nome] (v)}<option value={v}>{nome}</option>{/each}
    </select>
    {#each recortes as r (r.chave)}
        {const escolhido = $derived(r.valores.find((v) => r.escolhidos.includes(v.valor)))}
        <div class="relative min-w-0">
            <button type="button" data-filtro={r.chave} onclick={() => (aberto = aberto === r.chave ? '' : r.chave)} aria-expanded={aberto === r.chave} class="{botao} max-w-[210px] {estado(!!escolhido)}">
                <span class="min-w-0 truncate">{escolhido?.rotulo ?? r.rotulo}</span><span class="h-2.5 w-2.5 shrink-0 text-ink-mute"><Icone nome="seta" peso={2.2} /></span></button>
            {#if aberto === r.chave}<MenuDoFiltro recortes={[r]} fechar={() => (aberto = '')} />{/if}
        </div>
    {/each}
    {@render mais?.(`${botao} max-w-[260px] ${estado(true)}`)}
    {#if lista.filtrando}<button type="button" onclick={lista.limpar} class="h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Limpar</button>{/if}
</div>
