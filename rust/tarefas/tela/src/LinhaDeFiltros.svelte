<script lang="ts">
    import { MediaQuery } from 'svelte/reactivity';
    import { filtros } from './filtros.svelte';
    import Icone from './Icone.svelte';
    import MenuDoFiltro from './MenuDoFiltro.svelte';
    import { recortes } from './recortes.svelte';
    import Sinal from './Sinal.svelte';
    import { quadro } from './quadro.svelte';
    import { PRIORIDADES } from './texto';
    import { ui } from './ui.svelte';

    /** Pessoa e prioridade à mão, num clique: é o que mais se filtra (escolha do dono, 24/12/2026). */
    const NA_FILA = 6;
    /** No celular ficam duas linhas: a busca com o "Mais", e a faixa de rostos e prioridades. */
    const largo = new MediaQuery('min-width: 768px');
    let aberto = $state('');
    let pessoas = $derived(recortes.qual('responsavel'));
    let prioridade = $derived(recortes.qual('prioridade'));
    let sistema = $derived(recortes.qual('sistema'));
    // A escolhida fica na fila mesmo que não esteja entre as primeiras.
    let fila = $derived.by(() => {
        // Sobrando uma ou duas, o rosto ocupa o mesmo que o "+2" e diz mais.
        if (pessoas.valores.length <= NA_FILA + 2) return pessoas.valores;
        const gente = pessoas.valores.filter((v) => v.pessoa);
        const l = gente.slice(0, NA_FILA);
        const fora = gente.slice(NA_FILA).find((v) => pessoas.escolhidos.includes(v.valor));
        return fora ? [...l.slice(0, -1), fora] : l;
    });
    let resto = $derived(pessoas.valores.length - fila.length);
    let outros = $derived([
        ...recortes.lista.filter((r) => r.chave !== 'prioridade' && (!largo.current || (r.chave !== 'responsavel' && r.chave !== 'sistema'))),
        ...(ui.aba === 'historico' ? [] : [recortes.agrupar]),
    ]);
    let ligadosNoMais = $derived(outros.filter((r) => r.escolhidos.length).length);
    let doSistema = $derived(sistema.valores.find((v) => sistema.escolhidos.includes(v.valor)));
    const botao = 'h-9 max-md:h-11 px-3 flex items-center gap-2 rounded-control border text-[13px] font-medium transition';
</script>

<!-- O respiro de cima e de baixo é do anel de quem está escolhido, que a rolagem cortaria. -->
<div class="md:contents max-md:order-last max-md:w-full max-md:-my-1 max-md:py-1 max-md:flex max-md:items-center max-md:gap-2 max-md:overflow-x-auto">
    <div class="shrink-0 flex items-center gap-1.5 px-1" role="group" aria-label="Responsável">
        {#each fila as v (v.valor)}
            {const ligada = $derived(pessoas.escolhidos.includes(v.valor))}
            <button type="button" aria-pressed={ligada} aria-label={v.rotulo} onclick={() => pessoas.alternar(v.valor)}
                    class="group relative rounded-full transition-[transform,opacity] duration-150 hover:z-20 hover:-translate-y-0.5 focus-visible:z-20 {ligada ? 'z-10' : pessoas.escolhidos.length ? 'opacity-45 hover:opacity-100' : ''}"
                    style="box-shadow: 0 0 0 2px rgb(var(--canvas)){ligada ? ', 0 0 0 4px rgb(var(--brand))' : ''}">
                <Sinal {v} tamanho={34} />
                <span class="pointer-events-none absolute left-1/2 top-[calc(100%+8px)] z-30 -translate-x-1/2 whitespace-nowrap rounded-tile bg-ink px-2 py-1 text-[12px] font-medium opacity-0 transition-opacity delay-150 group-hover:opacity-100 group-focus-visible:opacity-100" style="color: rgb(var(--canvas))">{v.pessoa?.id === quadro.eu.id ? 'Você' : v.rotulo}{v.n === null ? '' : ` · ${v.n}`}</span>
            </button>
        {/each}
        {#if resto > 0}
            <div class="relative max-md:hidden">
                <button type="button" onclick={() => (aberto = aberto === 'pessoas' ? '' : 'pessoas')} aria-expanded={aberto === 'pessoas'} aria-label="Mais {resto} opções de responsável"
                        class="h-[34px] min-w-[34px] px-1.5 rounded-full text-[12px] font-semibold tabular {pessoas.escolhidos.includes('sem') ? 'text-brand-text' : 'text-ink-dim'} hover:text-ink" style="background: color-mix(in srgb, rgb(var(--ink)) 9%, rgb(var(--panel))); box-shadow: 0 0 0 2px rgb(var(--canvas)){pessoas.escolhidos.includes('sem') ? ', 0 0 0 4px rgb(var(--brand))' : ''}">+{resto}</button>
                {#if aberto === 'pessoas'}<MenuDoFiltro recortes={[pessoas]} fechar={() => (aberto = '')} />{/if}
            </div>
        {/if}
    </div>

    <div role="group" aria-label="Prioridade" class="shrink-0 flex rounded-control border border-line bg-input p-[3px] gap-[2px]">
        {#each prioridade.valores as v (v.valor)}
            {const ligada = $derived(prioridade.escolhidos.includes(v.valor))}
            {const cor = $derived(v.prioridade === 'baixa' ? 'good' : PRIORIDADES[v.prioridade!].cor)}
            <button type="button" aria-pressed={ligada} onclick={() => prioridade.alternar(v.valor)} title={v.n === null ? v.rotulo : `${v.rotulo} · ${v.n}`}
                    class="h-[28px] max-md:h-10 pl-1 pr-2.5 flex items-center justify-center gap-0.5 rounded-[5px] whitespace-nowrap text-[12.5px] font-medium transition {ligada ? 'text-ink' : 'text-ink-dim hover:bg-chip hover:text-ink'}"
                    style={ligada ? `background: rgb(var(--${cor}) / 0.22); box-shadow: inset 0 0 0 1px rgb(var(--${cor}) / 0.75)` : ''}><Sinal {v} />{v.rotulo}</button>
        {/each}
    </div>
    {#if filtros.quantos}<button type="button" onclick={() => filtros.limpar()} class="shrink-0 md:order-last h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Limpar</button>{/if}
</div>

<div class="relative max-md:hidden">
    <button type="button" data-filtro="sistema" onclick={() => (aberto = aberto === 'sistema' ? '' : 'sistema')} aria-expanded={aberto === 'sistema'} class="{botao} {doSistema ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink'}">
        {#if doSistema}<Sinal v={doSistema} />{doSistema.rotulo}{:else}<span class="h-4 w-4 text-ink-mute"><Icone nome="grade" peso={1.6} /></span>Sistema{/if}<span class="h-2.5 w-2.5 text-ink-mute"><Icone nome="seta" peso={2.2} /></span></button>
    {#if aberto === 'sistema'}<MenuDoFiltro recortes={[sistema]} fechar={() => (aberto = '')} />{/if}
</div>
<div class="relative">
    <button type="button" data-filtro="mais" onclick={() => (aberto = aberto === 'mais' ? '' : 'mais')} aria-expanded={aberto === 'mais'} class="{botao} {ligadosNoMais ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink'}">
        <span class="h-4 w-4 text-ink-mute"><Icone nome="funil" peso={1.6} /></span>Mais{#if ligadosNoMais}<span class="tabular text-brand-text">{ligadosNoMais}</span>{/if}</button>
    {#if aberto === 'mais'}<MenuDoFiltro recortes={outros} fechar={() => (aberto = '')} />{/if}
</div>
