<script lang="ts">
    import IconeDoSistema from '../IconeDoSistema.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import Escolha from './Escolha.svelte';
    import { JANELAS, monitor } from './estado.svelte';
    import { duracao, gravidade, inteiro, ms, noAr, pct, quando, tom, type Tom } from './formato';
    import Ir from './Ir.svelte';
    import Numeros from './Numeros.svelte';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';
    import type { Medida, Num, Relatorio } from './tipos';

    let r = $derived(monitor.relatorio!);
    let resumo = $derived(r.resumo ?? {} as NonNullable<Relatorio['resumo']>);
    let incidentes = $derived([...(r.incidentes ?? [])].sort((a, b) => ((b.inicio ?? '') > (a.inicio ?? '') ? 1 : -1)));
    const daSaude = (v: Num): Tom => (typeof v !== 'number' ? null : v >= 90 ? 'good' : v >= 70 ? 'warn' : 'crit');
    const daMargem = (v: Num): Tom => (typeof v !== 'number' ? null : v >= 100 ? 'crit' : v >= 75 ? 'warn' : 'good');
    const CONFIANCA: Record<string, string> = { High: 'confiança alta', Medium: 'confiança média', Low: 'confiança baixa' };
    const botao = 'h-[34px] max-md:h-11 px-3 inline-flex items-center gap-1.5 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand';

    /** O papel é branco: no tema escuro a letra clara sumiria nele. */
    function imprimir() {
        const raiz = document.documentElement.classList;
        const claro = raiz.contains('theme-light');
        raiz.add('theme-light');
        window.addEventListener('afterprint', () => raiz.toggle('theme-light', claro), { once: true });
        window.print();
    }
</script>

{#snippet medida(m: Medida | null | undefined)}
    <td class="tabular">{#if m}<span class="block">{pct(m.media_pct)}</span><span class="sub block">pico {pct(m.pico_pct)}{m.pico_em ? ` em ${m.pico_em}` : ''}</span>{:else}—{/if}</td>
{/snippet}

<div class="flex flex-wrap items-center gap-2 print:hidden">
    <Escolha nome="Período" opcoes={JANELAS} valor={monitor.janela} escolher={(janela) => monitor.filtrar({ janela })} />
    <div class="ml-auto flex gap-2">
        {#if quadro.eu.monitor.exportar}<a href="api/monitor/relatorio/exportar?janela={monitor.janela}" download class={botao}><span class="h-3.5 w-3.5"><IconeDoSistema nome="download" /></span>Exportar CSV</a>{/if}
        <button type="button" onclick={imprimir} class={botao}><span class="h-3.5 w-3.5"><IconeDoSistema nome="printer" /></span>Imprimir</button>
    </div>
</div>

<Numeros lista={[
    { rotulo: 'Saúde geral', valor: typeof resumo.saude_geral === 'number' ? `${resumo.saude_geral} / 100` : '—', tom: daSaude(resumo.saude_geral) },
    { rotulo: 'Disponibilidade média', valor: noAr(resumo.disponibilidade_media_pct), detalhe: `fora do ar ${duracao(resumo.fora_do_ar_s)}` },
    { rotulo: 'Incidentes', valor: inteiro(resumo.incidentes), detalhe: plural(resumo.monitores_total ?? 0, 'sistema monitorado', 'sistemas monitorados') },
    { rotulo: 'Resposta média', valor: ms(resumo.resposta_media_ms) },
    { rotulo: 'Servidores saudáveis', valor: `${resumo.servidores_saudaveis ?? 0} / ${resumo.servidores_total ?? 0}`, detalhe: `${resumo.servidores_atencao ?? 0} em atenção · ${plural(resumo.servidores_criticos ?? 0, 'crítico', 'críticos')}` },
]} />

<Painel titulo="Servidores" solto sub="média e pico no período">
    <Tabela nome="Servidores" min={900} colunas={['Servidor', 'Saúde', 'CPU', 'Memória', 'Disco', 'Steal']} tem={!!r.servidores?.length} vazio="Nenhum servidor no período.">
        {#each r.servidores ?? [] as s, i (i)}
            <tr>
                <td>{#if s.slug}<Ir para={{ servidor: s.slug }} classe="nome hover:text-brand-text">{s.nome ?? '—'}</Ir>{:else}<p class="nome">{s.nome ?? '—'}</p>{/if}<p class="sub">{inteiro(s.amostras)} amostras{s.online === false ? ' · offline agora' : ''}</p></td>
                <td><Situacao ponto={false} tom={daSaude(s.saude)} texto={String(s.saude ?? '—')} /></td>
                {@render medida(s.cpu)}{@render medida(s.mem)}{@render medida(s.disco)}{@render medida(s.steal)}
            </tr>
        {/each}
    </Tabela>
</Painel>

<Painel titulo="Disponibilidade e SLA" solto>
    <Tabela nome="Disponibilidade e SLA" min={1000} colunas={['Sistema', { n: 'No ar' }, { n: 'Meta (SLO)' }, { n: 'Margem de erro usada' }, { n: 'Quedas' }, { n: 'Fora do ar' }, { n: 'Recuperação média' }, { n: 'Resposta média' }]} tem={!!r.disponibilidade?.length} vazio="Nenhum sistema no período.">
        {#each r.disponibilidade ?? [] as d, i (i)}
            <tr class="meio">
                <td><p class="nome">{d.nome ?? '—'}</p><p class="sub max-w-[240px] truncate" title={d.alvo}>{d.alvo ?? ''}</p></td>
                <td class="n !text-ink">{noAr(d.pct_no_ar)}</td>
                <td class="n">{pct(d.slo_pct)}</td>
                <td class="n"><Situacao ponto={false} tom={daMargem(d.orcamento_usado_pct)} texto={pct(d.orcamento_usado_pct)} /></td>
                <td class="n">{d.quedas ?? 0}</td>
                <td class="n">{duracao(d.fora_do_ar_s)}</td>
                <td class="n">{d.quedas ? duracao(d.mttr_s) : '—'}</td>
                <td class="n">{ms(d.media_ms)}</td>
            </tr>
        {/each}
    </Tabela>
</Painel>

<div class="grid items-start gap-4 lg:grid-cols-2">
    <Painel titulo="Aparelhos de acesso" solto>
        <ul class="divide-y divide-[var(--rule)]">
            {#each r.dispositivos ?? [] as f, i (i)}
                <li class="px-4 py-3">
                    <p class="text-[13px] font-semibold">{f.fonte ?? ''} <span class="ml-1 tabular text-[12.5px] font-normal text-ink-dim">{f.online ?? 0} de {f.total ?? 0} online</span></p>
                    {#if f.offline_agora?.length}<p class="mt-1 text-[12px] text-ink-mute">Offline agora: {f.offline_agora.map((o) => `${o.aparelho ?? '?'} (${o.cliente ?? '?'})`).join(', ')}</p>{/if}
                </li>
            {:else}<li class="px-4 py-6 text-center text-[13px] text-ink-mute">Sem aparelhos no período.</li>{/each}
        </ul>
    </Painel>
    <Painel titulo="Incidentes" solto sub="{incidentes.length} no período">
        <Tabela nome="Incidentes" min={420} colunas={['Sistema', 'Caiu', { n: 'Fora por' }]} tem={incidentes.length > 0} vazio="Nenhum incidente no período.">
            {#each incidentes as x, i (i)}
                <tr class="curta"><td><p class="nome">{x.monitor ?? '—'}{x.http ? ` · HTTP ${x.http}` : ''}</p></td><td class="tabular whitespace-nowrap">{quando(x.inicio)}</td><td class="n">{x.fim ? duracao(x.duracao_s) : 'ainda fora'}</td></tr>
            {/each}
        </Tabela>
    </Painel>
</div>

{#if r.recomendacoes?.length}
    <Painel titulo="Recomendações" solto sub={plural(r.recomendacoes.length, 'achado', 'achados')}>
        <ul class="divide-y divide-[var(--rule)]">
            {#each r.recomendacoes as x, i (i)}
                <li class="px-4 py-3 text-[12.5px]">
                    <div class="flex flex-wrap items-center gap-1.5"><Situacao ponto={false} tom={tom(x.severidade)} texto={gravidade(x.severidade)} />{#if x.categoria}<Situacao ponto={false} tom={null} texto={x.categoria} />{/if}
                        <strong class="text-[13px] font-semibold">{x.titulo ?? ''}</strong><span class="text-ink-mute">{[x.escopo, CONFIANCA[x.confianca ?? ''] ?? x.confianca].filter(Boolean).join(' · ')}</span></div>
                    {#if x.detalhe}<p class="mt-1 max-w-[80ch] text-ink-dim">{x.detalhe}</p>{/if}
                    {#each x.evidencias ?? [] as e, n (n)}<p class="mt-0.5 text-ink-mute">— {e}</p>{/each}
                    {#if x.acao}<p class="mt-1 max-w-[80ch]"><strong class="font-semibold">O que fazer:</strong> {x.acao}</p>{/if}
                </li>
            {/each}
        </ul>
    </Painel>
{/if}
