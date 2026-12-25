<script lang="ts">
    import { untrack } from 'svelte';
    import { puxao } from './puxao.svelte';
    import { agenda, CATEGORIAS, DIAS_DA_LISTA, porInteiro, type Visao } from './compromissos.svelte';
    import AgendaLista from './AgendaLista.svelte';
    import AgendaMes from './AgendaMes.svelte';
    import AgendaSemana from './AgendaSemana.svelte';
    import { mesEAno, semanaFalada } from './dias';
    import DiaDaAgenda from './DiaDaAgenda.svelte';
    import Icone from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import Rosto from './Rosto.svelte';

    const TECLA = /Mac|iPhone|iPad/.test(navigator.platform) ? 'Option' : 'Alt';
    const VISOES: [Visao, string][] = [['semana', 'Semana'], ['mes', 'Mês'], ['lista', 'Lista']];

    $effect(() => {
        const { de, ate } = agenda.faixa;
        // Rele também quando o servidor avisa que mudou e a leitura daquela hora falhou.
        void agenda.marca;
        untrack(() => agenda.cobrir(de, ate));
    });
    $effect(() => history.replaceState(null, '', agenda.endereco));

    let equipe = $derived.by(() => {
        // Quem está no filtro continua à vista mesmo que já não veja a Agenda: senão não há como tirar.
        const ids = [...new Set([...agenda.equipe, ...agenda.pessoas])];
        return ids.flatMap((id) => quadro.pessoas.get(id) ?? []);
    });
    let periodo = $derived(agenda.visao === 'semana' ? semanaFalada(agenda.faixa.de) : agenda.visao === 'mes' ? mesEAno(agenda.em) : `Próximos ${DIAS_DA_LISTA} dias`);
    let noHoje = $derived(agenda.visao === 'mes' ? agenda.em.slice(0, 7) === agenda.hoje.slice(0, 7) : agenda.hoje >= agenda.faixa.de && agenda.hoje <= agenda.faixa.ate);
    const seta = 'h-9 w-9 max-md:h-11 max-md:w-11 flex items-center justify-center rounded-control border border-btn-line text-ink-mute transition hover:border-brand hover:text-brand';
</script>

<div data-barra-da-agenda class="shrink-0 flex flex-wrap items-center gap-x-3 gap-y-2">
    <div role="group" aria-label="Como ver" class="shrink-0 flex rounded-control border border-line bg-input p-[3px] gap-[2px]">
        {#each VISOES as [visao, nome] (visao)}
            <button type="button" aria-pressed={agenda.visao === visao} onclick={() => agenda.olhar({ visao })}
                    class="h-[28px] max-md:h-10 px-3 rounded-[5px] text-[12.5px] font-medium transition {agenda.visao === visao ? 'bg-nav-active text-brand-text' : 'text-ink-dim hover:bg-chip hover:text-ink'}">{nome}</button>
        {/each}
    </div>
    {#if agenda.visao !== 'lista'}
        <div class="shrink-0 flex items-center gap-1">
            <button type="button" onclick={() => agenda.andar(-1)} aria-label={agenda.visao === 'mes' ? 'Mês anterior' : 'Semana anterior'} class={seta}><span class="h-3.5 w-3.5"><Icone nome="anterior" /></span></button>
            <button type="button" onclick={() => agenda.olhar({ em: agenda.hoje })} disabled={noHoje} class="{seta} !w-auto px-3 text-[12.5px] font-medium disabled:opacity-45 disabled:pointer-events-none">Hoje</button>
            <button type="button" onclick={() => agenda.andar(1)} aria-label={agenda.visao === 'mes' ? 'Próximo mês' : 'Próxima semana'} class={seta}><span class="h-3.5 w-3.5"><Icone nome="proxima" /></span></button>
        </div>
    {/if}
    <h2 aria-live="polite" class="shrink-0 whitespace-nowrap font-display text-[14.5px] font-semibold">{periodo}</h2>
    {#if equipe.length > 1}
        <div class="md:ml-auto flex items-center gap-2 max-md:w-full max-md:-my-1 max-md:py-1 max-md:overflow-x-auto">
            <div role="group" aria-label="Pessoas" class="shrink-0 flex items-center gap-1.5 px-1">
                {#each equipe as p (p.id)}
                    {const ligada = $derived(agenda.pessoas.includes(p.id))}
                    <Rosto v={{ valor: String(p.id), rotulo: p.nome, pessoa: p, n: null }} {ligada} apagado={!ligada && !!agenda.pessoas.length} alternar={() => agenda.alternarPessoa(p.id)} />
                {/each}
            </div>
            {#if agenda.pessoas.length}<button type="button" onclick={() => (agenda.pessoas = [])} class="shrink-0 h-9 max-md:h-11 px-2 text-[13px] font-medium text-brand-text hover:underline underline-offset-4">Todos</button>{/if}
        </div>
    {/if}
</div>

{#if agenda.erro}
    <div role="alert" class="shrink-0 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-ink-dim">
        <span>Não consegui ler a Agenda{agenda.pronta ? ' de novo: o que está na tela pode ter mudado' : ''}. {agenda.erro}</span>
        <button type="button" onclick={() => agenda.tentarDeNovo()} class="font-semibold text-brand-text hover:underline max-md:min-h-11">Tentar de novo</button>
    </div>
{/if}
{#if agenda.pronta}
    {#if agenda.visao === 'semana'}<AgendaSemana />{:else if agenda.visao === 'mes'}<AgendaMes />{:else}<AgendaLista />{/if}
    <!-- A legenda guarda o lugar dela: se a grade mudasse de altura, o que está na mão pularia. -->
    <div class="shrink-0 relative max-md:hidden">
    {#if puxao.previa}
        <p data-dica class="absolute inset-0 flex flex-wrap items-center gap-x-3 px-0.5 text-[11.5px] text-ink-dim"><strong class="tabular font-semibold text-ink">{puxao.copia ? 'Duplicar para ' : ''}{porInteiro(puxao.previa)}</strong>
            {#if puxao.gesto === 'mover' && quadro.eu.agenda.incluir}<span>{puxao.copia ? 'Solte' : 'Segure'} {TECLA} para {puxao.copia ? 'só mover' : 'duplicar'}</span>{/if}<span>Esc cancela</span></p>
    {/if}
    <ul aria-label="O que cada cor quer dizer" class="flex flex-wrap gap-x-4 gap-y-1 px-0.5 {puxao.previa ? 'invisible' : ''}">
        {#each Object.values(CATEGORIAS) as c (c.rotulo)}
            <li class="flex items-center gap-1.5 whitespace-nowrap text-[11.5px] text-ink-mute"><span class="h-2 w-2 shrink-0 rounded-full" style="background: rgb(var(--{c.cor}))"></span>{c.rotulo}</li>
        {/each}
        {#if agenda.visao !== 'lista' && quadro.eu.agenda.editar}<li class="whitespace-nowrap border-l border-line pl-4 text-[11.5px] text-ink-mute">Arraste para mover. Puxe a borda para estender.</li>{/if}
    </ul>
    </div>
{:else if !agenda.erro}
    <p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando a Agenda…</p>
{/if}

{#if agenda.dia}<DiaDaAgenda dia={agenda.dia} />{/if}
