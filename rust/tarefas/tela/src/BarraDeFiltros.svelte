<script lang="ts">
    import Escolha, { type Opcao } from './Escolha.svelte';
    import { filtros, SITUACOES, type Raias, type Situacao } from './filtros.svelte';
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import { NATUREZAS, PRIORIDADES, TIPOS } from './texto';
    import type { Prioridade } from './tipos';
    import { ui } from './ui.svelte';

    let { campoDeBusca = $bindable() }: { campoDeBusca?: HTMLInputElement } = $props();

    // Só quem tem tarefa no quadro: escolher outra pessoa devolveria sempre o vazio.
    let responsaveis = $derived.by((): Opcao[] => {
        const ids = new Set([...quadro.tarefas.values()].map((t) => t.responsavel));
        const pessoas = [...quadro.pessoas.values()].filter((p) => ui.aba !== 'quadro' || ids.has(p.id) || String(p.id) === filtros.responsavel);
        // O que mais se procura é o próprio trabalho: vem primeiro.
        return [
            ...pessoas.filter((p) => p.id === quadro.eu.id).map((p) => ({ valor: String(p.id), rotulo: `Eu (${p.nome})` })),
            { valor: 'sem', rotulo: 'Sem responsável' },
            ...pessoas.filter((p) => p.id !== quadro.eu.id).map((p) => ({ valor: String(p.id), rotulo: p.nome })),
        ];
    });
    let sistemas = $derived.by((): Opcao[] => {
        const grupos = [...Map.groupBy(quadro.sistemas.values(), (s) => s.natureza)];
        return [
            { valor: 'sem', rotulo: 'Sem sistema' },
            ...grupos.flatMap(([n, l]) => l.map((s) => ({ valor: String(s.id), rotulo: s.nome, grupo: grupos.length > 1 ? NATUREZAS[n] ?? n : undefined }))),
        ];
    });
    const pares = (o: Record<string, string>): Opcao[] => Object.entries(o).map(([valor, rotulo]) => ({ valor, rotulo }));
    const prioridades = Object.entries(PRIORIDADES).map(([valor, { rotulo }]) => ({ valor, rotulo }));
    const RAIAS: Opcao[] = [{ valor: 'nenhuma', rotulo: 'Nada' }, { valor: 'responsavel', rotulo: 'Responsável' }, { valor: 'sistema', rotulo: 'Sistema' }];
    const um = (v: string) => (v ? [v] : []);
    let semBusca = $derived(filtros.quantos - (filtros.termo ? 1 : 0));
</script>

<div data-barra-de-filtros data-aberta={ui.filtros ? '' : null} class="shrink-0">
<div class="flex flex-wrap items-center gap-2">
    <label class="group flex items-center gap-2 h-[34px] max-md:h-11 flex-1 min-w-[220px] md:max-w-[340px] pl-3 pr-1.5 rounded-control bg-input border
                  text-ink-faint focus-within:border-brand transition {filtros.termo ? 'border-brand' : 'border-line'}">
        <span class="h-4 w-4 shrink-0"><Icone nome="busca" peso={1.5} /></span>
        <input type="search" bind:this={campoDeBusca} bind:value={filtros.busca} aria-label="Buscar tarefas"
               placeholder="Buscar título, número, conversa…"
               class="flex-1 min-w-0 !bg-transparent !border-0 p-0 text-[13px] max-md:text-[16px] text-ink placeholder-ink-faint focus:!ring-0 [&::-webkit-search-cancel-button]:hidden">
        {#if filtros.busca}
            <button type="button" onclick={() => { filtros.busca = ''; campoDeBusca?.focus(); }} aria-label="Limpar a busca" title="Limpar a busca"
                    class="shrink-0 h-6 w-6 max-md:h-11 max-md:w-9 flex items-center justify-center text-ink-mute hover:text-ink"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>
        {:else}
            <kbd class="max-md:hidden group-focus-within:hidden shrink-0 mr-1 px-1.5 rounded-badge border border-line font-mono text-[11px] text-ink-mute" title="A tecla / vem direto para cá">/</kbd>
        {/if}
    </label>

    <button type="button" onclick={() => (ui.filtros = !ui.filtros)} aria-expanded={ui.filtros}
            class="md:hidden h-11 px-3 rounded-control border flex items-center gap-1.5 text-[12.5px] font-semibold
                   {ui.filtros || semBusca ? 'border-brand text-brand-text' : 'border-btn-line text-ink-dim'}">
        <span class="h-3.5 w-3.5"><Icone nome="funil" /></span>Filtros
        {#if semBusca}<span class="tabular text-[11px]">{semBusca}</span>{/if}
    </button>

    <div role="group" aria-label="Filtros" class="flex-wrap items-center gap-2 max-md:w-full max-md:grid-cols-2 md:contents {ui.filtros ? 'max-md:grid' : 'max-md:hidden'}">
        <Escolha rotulo="Responsável" chave="responsavel" opcoes={responsaveis} escolhidos={um(filtros.responsavel)} mudar={([v = '']) => (filtros.responsavel = v)} />
        <Escolha rotulo="Sistema" chave="sistema" opcoes={sistemas} escolhidos={um(filtros.sistema)} mudar={([v = '']) => (filtros.sistema = v)} />
        <Escolha rotulo="Prioridade" chave="prioridade" varios opcoes={prioridades} escolhidos={filtros.prioridades} mudar={(v) => (filtros.prioridades = v as Prioridade[])} />
        <Escolha rotulo="Tipo" chave="tipo" opcoes={pares(TIPOS)} escolhidos={um(filtros.tipo)} mudar={([v = '']) => (filtros.tipo = v)} />
        {#if ui.aba === 'quadro'}
            <Escolha rotulo="Situação" chave="situacao" opcoes={pares(SITUACOES)} escolhidos={um(filtros.situacao)} mudar={([v = '']) => (filtros.situacao = v as Situacao | '')} />
        {:else if ui.aba === 'arquivadas'}
            <Escolha rotulo="Motivo" chave="motivo" opcoes={quadro.motivosDoArquivo.map(([valor, rotulo]) => ({ valor, rotulo }))} escolhidos={um(filtros.motivo)} mudar={([v = '']) => (filtros.motivo = v)} />
        {:else}
            <Escolha rotulo="Desfecho" chave="desfecho" opcoes={pares({ concluida: 'Concluída', cancelada: 'Cancelada' })} escolhidos={um(filtros.desfecho)} mudar={([v = '']) => (filtros.desfecho = v as typeof filtros.desfecho)} />
        {/if}
        {#if semBusca}
            <button type="button" onclick={() => filtros.limpar()} class="h-[34px] max-md:h-11 px-2 text-[12.5px] text-ink-mute hover:text-brand transition">Limpar tudo</button>
        {/if}
        {#if ui.aba !== 'historico'}
            <div class="md:ml-auto min-w-0"><Escolha rotulo="Agrupar por" chave="raias" neutro="nenhuma" opcoes={RAIAS} escolhidos={[filtros.raias]} mudar={([v = 'nenhuma']) => (filtros.raias = v as Raias)} /></div>
        {/if}
    </div>
</div>
</div>
