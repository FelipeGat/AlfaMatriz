<script lang="ts">
    import { quadro } from '../quadro.svelte';
    import { diaIso, plural } from '../texto';
    import { monitor } from './estado.svelte';
    import { duracao, inteiro, noAr, quando, tom } from './formato';
    import GraficoDosDias from './GraficoDosDias.svelte';
    import Ir from './Ir.svelte';
    import Numeros from './Numeros.svelte';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';

    let c = $derived(monitor.cliente!);
    let quedas = $derived([...(c.quedas_lista_7d ?? [])].sort((a, b) => ((b.inicio ?? '') > (a.inicio ?? '') ? 1 : -1)));
</script>

<Numeros lista={[
    ...([['hoje', 'Hoje'], ['d7', '7 dias'], ['d30', '30 dias']] as const).map(([j, nome]) => ({ rotulo: `Liberados · ${nome}`, valor: inteiro(c.acessos?.[j]?.liberados), detalhe: `${inteiro(c.acessos?.[j]?.negados)} negados` })),
    { rotulo: 'No ar · 24h', valor: noAr(c.pct_no_ar_24h), detalhe: plural(c.quedas_24h ?? 0, 'queda', 'quedas') },
    { rotulo: 'No ar · 7 dias', valor: noAr(c.pct_no_ar_7d), detalhe: plural(c.quedas_7d ?? 0, 'queda', 'quedas') + (c.quedas_descontadas_7d ? ` · ${plural(c.quedas_descontadas_7d, 'descontada', 'descontadas')}` : '') },
]} />

<Painel titulo="Acessos por dia" sub="liberados e negados, últimos 30 dias"><GraficoDosDias serie={c.serie_30d ?? []} ate={diaIso(monitor.geradoEm ?? quadro.agora)} /></Painel>

<Painel titulo="Aparelhos" solto sub={plural(c.aparelhos?.length ?? 0, 'aparelho', 'aparelhos')}>
    <Tabela nome="Aparelhos" min={760} colunas={['Aparelho', 'Agora', { n: 'No ar 24h' }, { n: 'No ar 7 dias' }, { n: 'Quedas 7 dias' }]} tem={!!c.aparelhos?.length} vazio="Nenhum aparelho de acesso.">
        {#each c.aparelhos ?? [] as a, i (a.id ?? i)}
            <tr class="meio">
                <td><p class="nome">{a.nome ?? '—'}</p><p class="sub">{a.fonte ?? ''}</p></td>
                <td><Situacao tom={tom(a.estado)} texto={a.estado === 'online' ? 'Online' : 'Offline'} /></td>
                <td class="n">{noAr(a.pct_no_ar_24h)}</td>
                <td class="n">{noAr(a.pct_no_ar_7d)}</td>
                <td class="n">{a.quedas_7d ?? 0}</td>
            </tr>
        {/each}
    </Tabela>
</Painel>

<div class="grid items-start gap-4 lg:grid-cols-2">
    <Painel titulo="Quedas da semana" solto sub={plural(quedas.length, 'queda', 'quedas')}>
        <Tabela nome="Quedas da semana" min={420} colunas={['Aparelho', 'Caiu', { n: 'Fora por' }]} tem={quedas.length > 0} vazio="Nenhuma queda nos últimos 7 dias.">
            {#each quedas as q, i (i)}
                <tr class="curta">
                    <td><p class="nome">{q.aparelho ?? '—'}</p></td>
                    <td class="tabular whitespace-nowrap">{quando(q.inicio)}</td>
                    <td class="n">{q.fim ? duracao(q.duracao_s) : 'ainda fora'}</td>
                </tr>
            {/each}
        </Tabela>
    </Painel>
    <Painel titulo="Infraestrutura e horário">
        <dl class="flex flex-col gap-3.5 text-[13px] text-ink-dim">
            <div><dt class="text-[12px] text-ink-mute">Horário de funcionamento</dt><dd class="mt-0.5">{c.horario ?? 'Não cadastrado no monitor'}</dd></div>
            <div><dt class="text-[12px] text-ink-mute">Servidores ligados</dt><dd class="mt-1 flex flex-wrap gap-2">
                {#each c.servidores ?? [] as s, i (i)}
                    {const selo = $derived({ tom: s.online ? tom(s.sev) : 'crit' as const, texto: s.nome ?? '—' })}
                    {#if s.slug}<Ir para={{ servidor: s.slug }} classe="hover:brightness-125 max-md:py-2" dica="Ver servidor"><Situacao {...selo} /></Ir>{:else}<Situacao {...selo} />{/if}
                {:else}Nenhum{/each}</dd></div>
            <div><dt class="text-[12px] text-ink-mute">Monitores ligados</dt><dd class="mt-1 flex flex-wrap gap-2">
                {#each c.monitores ?? [] as m, i (i)}<Situacao tom={tom(m.estado)} texto={m.nome ?? '—'} />{:else}Nenhum{/each}</dd></div>
        </dl>
    </Painel>
</div>
