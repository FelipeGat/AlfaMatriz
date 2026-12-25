<script lang="ts">
    import Icone from '../Icone.svelte';
    import IconeDoSistema from '../IconeDoSistema.svelte';
    import { quadro } from '../quadro.svelte';
    import Realce from '../Realce.svelte';
    import { achatar, dataEHora } from '../texto';
    import Barra from './Barra.svelte';
    import Busca from './Busca.svelte';
    import Escolha from './Escolha.svelte';
    import { FONTES, monitor } from './estado.svelte';
    import { diaEHora, faz, instante, inteiro, ms, noAr, tom, type Tom } from './formato';
    import Ir from './Ir.svelte';
    import Numeros from './Numeros.svelte';
    import Situacao from './Situacao.svelte';
    import { rotular } from './Tabela.svelte';
    import type { ClienteNaFonte } from './tipos';

    let f = $derived(monitor.acesso);
    let coleta = $derived(instante(f?.ultima_coleta));
    let termo = $derived(achatar(monitor.busca));

    let clientes = $derived((f?.clientes ?? []).flatMap((c, i) => {
        const ele = !termo || achatar(c.nome ?? '').includes(termo);
        const aparelhos = (c.aparelhos ?? []).filter((a) => (monitor.situacao === 'todos' || (a.estado === 'online') === (monitor.situacao === 'online'))
            && (ele || achatar(`${a.nome ?? ''} ${a.modelo ?? ''} ${a.ip ?? ''}`).includes(termo)));
        return aparelhos.length ? [montar(c, aparelhos, i)] : [];
    }));

    function montar(c: ClienteNaFonte, aparelhos: NonNullable<ClienteNaFonte['aparelhos']>, i: number) {
        const [online, total] = [c.online ?? 0, c.total ?? 0];
        const ping = aparelhos.reduce<number | null>((m, a) => { const t = instante(a.ultimo_ping); return t !== null && (m === null || t > m) ? t : m; }, null);
        // Fechado agora fica neutro: fora do horário, offline é o esperado, e vermelho seria alarme falso.
        const cor: Tom = c.fechado_agora ? null : total > 0 && online >= total ? 'good' : online === 0 ? 'crit' : 'warn';
        // Todo offline e sem ping há um dia: começa recolhido. Quem busca quer ver o que achou.
        const parado = online === 0 && (ping === null || ping < quadro.agora - 86_400);
        const id = c.cliente_id == null ? null : `${monitor.fonte}:${c.cliente_id}`;
        const chave = id ?? `${monitor.fonte}:${c.nome ?? i}`;
        return { c, aparelhos, online, total, ping, cor, parado, id, chave };
    }
    const aberto = (x: { chave: string; parado: boolean }) => !x.parado || (termo ? true : monitor.abertos[x.chave] ?? false);
    const COLUNAS: [string, string][] = [['Aparelho', '20%'], ['Modelo', '13%'], ['IP', '11%'], ['Agora', '21%'], ['Histórico', '20%'], ['No ar 24h', '7%'], ['Sino', '8%']];
</script>

<div class="flex flex-wrap items-center gap-x-3 gap-y-2">
    <Escolha nome="Sistema" opcoes={FONTES.map((x) => [x, x] as const)} valor={monitor.fonte} escolher={(fonte) => monitor.filtrar({ fonte })} />
    <Busca dica="Buscar cliente, aparelho ou IP" />
    <Escolha nome="Situação" opcoes={[['todos', 'Todos'], ['online', 'Online'], ['offline', 'Offline']]} valor={monitor.situacao} escolher={(situacao) => monitor.filtrar({ situacao })} />
    {#if f && f.coleta !== 'ok'}<p class="ml-auto text-[12.5px] font-semibold text-crit">a coleta do {monitor.fonte} está com problema</p>
    {:else if coleta}<p class="ml-auto tabular text-[12px] text-ink-mute">última coleta {diaEHora(coleta)}</p>{/if}
</div>

<Numeros lista={([['hoje', 'Hoje'], ['d7', '7 dias'], ['d30', '30 dias']] as const).map(([j, nome]) => ({ rotulo: `Liberados · ${nome}`, valor: inteiro(f?.totais?.[j]?.liberados), detalhe: `${inteiro(f?.totais?.[j]?.negados)} negados` }))} />

{#if clientes.length}
    <div class="overflow-x-auto">
        <div class="md:min-w-[980px] flex flex-col gap-3">
            <!-- O nome das colunas uma vez só: repetido em cada cliente, ele pesava tanto quanto o nome do cliente. -->
            <div aria-hidden="true" class="max-md:hidden flex rounded-control border border-line bg-head py-2 text-[12px] font-semibold text-ink-mute">
                {#each COLUNAS as [nome, largura] (nome)}<span class="px-4 {nome === 'No ar 24h' ? 'text-right whitespace-nowrap' : ''}" style="width: {largura}">{nome}</span>{/each}
            </div>
            {#each clientes as x (x.chave)}
                {const mostra = $derived(aberto(x))}
                <section aria-label={x.c.nome ?? '—'} data-cliente={x.chave} class="rounded-panel border border-line bg-subtle overflow-hidden" style="border-left: 3px solid {x.cor ? `rgb(var(--${x.cor}))` : 'rgb(var(--ink-faint))'}">
                    <header class="min-h-[42px] flex flex-wrap md:flex-nowrap items-center gap-x-3 gap-y-1 px-4 py-2 bg-head {mostra ? 'border-b border-line' : ''}">
                        <h2 class="min-w-0 truncate font-display text-[15px] font-semibold" title={x.c.nome}><Realce texto={x.c.nome ?? '—'} termo={monitor.busca} /></h2>
                        <p class="md:shrink-0 text-[12px] text-ink-mute"><strong class="font-semibold" style="color: {x.cor ? `rgb(var(--${x.cor}))` : 'rgb(var(--ink-dim))'}">{x.online} de {x.total} online</strong> · {x.parado ? `último ping ${x.ping === null ? 'nunca' : faz(x.ping, quadro.agora)}` : x.c.acessos_hoje == null && x.c.negados_hoje == null ? 'sem acessos hoje' : `${inteiro(x.c.acessos_hoje)} acessos hoje · ${inteiro(x.c.negados_hoje)} negados`}</p>
                        <div class="ml-auto shrink-0 flex items-center gap-3">
                            {#if x.c.horario}<span class="max-md:hidden text-[12px] text-ink-mute">{x.c.horario}</span>{/if}
                            {#if x.c.fechado_agora}<Situacao ponto={false} tom={null} texto="fechado agora" />{/if}
                            {#if x.parado && !termo}
                                <button type="button" onclick={() => (monitor.abertos[x.chave] = !mostra)} aria-expanded={mostra}
                                        class="h-[28px] max-md:h-11 px-2.5 inline-flex items-center gap-1 rounded-control border border-btn-line text-[12px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand">{mostra ? 'Recolher' : `Mostrar ${x.aparelhos.length}`}<span class="h-3.5 w-3.5 transition-transform {mostra ? 'rotate-180' : ''}"><Icone nome="seta" /></span></button>
                            {/if}
                            {#if x.id}<Ir para={{ cliente: x.id }} classe="text-[12px] font-semibold text-brand-text hover:underline whitespace-nowrap max-md:py-2">Ver cliente ›</Ir>{/if}
                        </div>
                    </header>
                    {#if mostra}
                        <table data-cartoes data-tabela="aparelhos" aria-label="Aparelhos de {x.c.nome ?? '—'}" {@attach rotular} class="tabela-zebrada w-full table-fixed border-collapse text-left">
                            <colgroup>{#each COLUNAS as [nome, largura] (nome)}<col style="width: {largura}">{/each}</colgroup>
                            <thead class="sr-only"><tr>{#each COLUNAS as [nome] (nome)}<th scope="col">{nome}</th>{/each}</tr></thead>
                            <tbody>
                                {#each x.aparelhos as a, i (a.id ?? i)}
                                    {const ping = $derived(instante(a.ultimo_ping))}
                                    <tr class="meio curta">
                                        <td><p class="nome truncate" title={a.nome}><Realce texto={a.nome ?? '—'} termo={monitor.busca} /></p></td>
                                        <td><p class="truncate" title={a.modelo}><Realce texto={a.modelo ?? '—'} termo={monitor.busca} /></p></td>
                                        <td><p class="truncate tabular"><Realce texto={a.ip ?? '—'} termo={monitor.busca} /></p></td>
                                        <td><div class="flex min-w-0 items-center gap-2"><Situacao tom={tom(a.estado)} texto={a.estado === 'online' ? 'Online' : 'Offline'} />{#if ping}<span class="sub min-w-0 truncate" title={dataEHora(ping)}>ping {faz(ping, quadro.agora)}{typeof a.ping_ms === 'number' ? ` · ${ms(a.ping_ms)}` : ''}</span>{/if}</div></td>
                                        <td><Barra barra={a.barra} /></td>
                                        <td class="n">{noAr(a.pct_no_ar_24h)}</td>
                                        <td><span class="flex items-center gap-1 {a.sino ? '' : 'text-ink-mute'}" title={a.sino ? 'O monitor avisa quando este aparelho cai' : 'O monitor não avisa quando este aparelho cai'}><span class="h-3.5 w-3.5 shrink-0"><IconeDoSistema nome={a.sino ? 'bell' : 'speaker-x-mark'} /></span>{a.sino ? 'ligado' : 'desligado'}</span></td>
                                    </tr>
                                {/each}
                            </tbody>
                        </table>
                    {/if}
                </section>
            {/each}
        </div>
    </div>
{:else}
    <p class="rounded-panel border border-line bg-subtle px-5 py-10 text-center text-[13px] text-ink-mute">Nenhum aparelho {monitor.situacao === 'todos' ? '' : `${monitor.situacao} `}{monitor.busca ? `com “${monitor.busca}” ` : ''}no {monitor.fonte}.</p>
{/if}
