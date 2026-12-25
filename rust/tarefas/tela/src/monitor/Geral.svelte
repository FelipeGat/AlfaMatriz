<script lang="ts">
    import { quadro } from '../quadro.svelte';
    import { dataEHora, plural } from '../texto';
    import Barra from './Barra.svelte';
    import { monitor, type Pedido } from './estado.svelte';
    import { carga, de, faz, gravidade, idDoCliente, instante, inteiro, ms, noAr, pct, quando, tom } from './formato';
    import Hostinger from './Hostinger.svelte';
    import Ir from './Ir.svelte';
    import Medidor from './Medidor.svelte';
    import Numeros from './Numeros.svelte';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';
    import type { VisaoGeral } from './tipos';

    let g = $derived(monitor.geral!);
    let topo = $derived(g.topo ?? {} as NonNullable<VisaoGeral['topo']>);
    let atencao = $derived(g.atencao ?? []);
    const falta = (tem = 0, total = 0) => (tem < total ? 'crit' : 'good');
    const AGORA: Record<string, string> = { up: 'No ar', lento: 'Lento', down: 'Fora' };

    function destino(ref: NonNullable<VisaoGeral['atencao']>[number]['ref']): Pedido | null {
        const cliente = idDoCliente(ref);
        return cliente ? { cliente } : ref?.servidor ? { servidor: ref.servidor } : null;
    }
</script>

<Numeros lista={[
    { rotulo: 'Servidores online', valor: `${topo.servidores_online ?? 0} / ${topo.servidores_total ?? 0}`, tom: falta(topo.servidores_online, topo.servidores_total) },
    { rotulo: 'Sistemas no ar', valor: `${topo.monitores_no_ar ?? 0} / ${topo.monitores_total ?? 0}`, tom: falta(topo.monitores_no_ar, topo.monitores_total) },
    { rotulo: 'Dispositivos online', valor: `${topo.dispositivos_online ?? 0} / ${topo.dispositivos_total ?? 0}`, para: { ver: 'acesso' } },
    { rotulo: 'Acessos hoje', valor: inteiro(topo.acessos_hoje), para: { ver: 'acesso' } },
]} />

{#if monitor.hostinger}<Hostinger retrato={monitor.hostinger} />{/if}

<Painel titulo="Atenção" solto sub={atencao.length ? `${plural(topo.atencao_crit ?? 0, 'crítico', 'críticos')} · ${plural(topo.atencao_warn ?? 0, 'aviso', 'avisos')}` : 'nada agora'}>
    <Tabela nome="Atenção" min={760} colunas={[{ nome: 'Gravidade', largura: '110px' }, 'O quê', 'Detalhe', 'Desde']} tem={atencao.length > 0} vazio="Nada pedindo atenção agora.">
        {#each atencao as a, i (i)}
            {const para = $derived(destino(a.ref))}
            {const desde = $derived(instante(a.desde))}
            <tr>
                <td><Situacao tom={tom(a.sev)} texto={gravidade(a.sev)} /></td>
                <td>
                    {#if para}<Ir {para} classe="nome hover:text-brand-text">{a.nome ?? '—'}</Ir>{:else}<p class="nome">{a.nome ?? '—'}</p>{/if}
                    <p class="sub">{a.tipo === 'dispositivos' ? 'Aparelhos de acesso' : 'Disponibilidade'}</p>
                </td>
                <td class="max-w-[480px]"><span class="break-words">{a.detalhe ?? '—'}</span></td>
                <td class="whitespace-nowrap">{#if desde}<span title={dataEHora(desde)}>{faz(desde, quadro.agora)}</span>{:else}{a.desde ?? '—'}{/if}</td>
            </tr>
        {/each}
    </Tabela>
</Painel>

<div class="grid gap-3" style="grid-template-columns: repeat(auto-fill, minmax(min(270px, 100%), 1fr))">
    {#each g.servidores ?? [] as s, i (s.slug ?? i)}
        <Painel titulo={s.nome ?? '—'}>
            {#snippet ao_lado()}<Situacao tom={s.online ? tom(s.sev) : 'crit'} texto={s.online ? gravidade(s.sev) : 'Offline'} />{/snippet}
            <div class="flex h-full flex-col gap-3.5">
                <Medidor rotulo="CPU" valor={s.cpu_pct} detalhe="média 24h {pct(s.cpu_stat?.media_24h_pct)} · pico 1h {pct(s.cpu_stat?.pico_1h_pct)}" />
                <Medidor rotulo="Memória" valor={s.mem_pct} detalhe={de(s.mem_usada_bytes, s.mem_total_bytes)} />
                <Medidor rotulo="Disco" valor={s.disco_pct} detalhe={de(s.disco_usado_bytes, s.disco_total_bytes)} />
                {#if s.vps}<Medidor rotulo="Banda do mês" valor={s.vps.banda_pct} detalhe={de(s.vps.banda_usada_bytes, s.vps.banda_cota_bytes)} />{/if}
                <div class="mt-auto flex flex-wrap items-center gap-x-4 gap-y-1.5 border-t border-rule pt-3 text-[12px] text-ink-mute">
                    <span>carga <span class="tabular text-ink-dim">{carga(s.load)}</span></span>
                    <span title="CPU tomada pelo provedor">steal <span class="tabular text-ink-dim">{pct(s.steal_pct)}</span></span>
                    {#if s.vps}<span>VPS <Situacao ponto={false} tom={s.vps.estado_tipo === 'ok' ? 'good' : 'crit'} texto={s.vps.estado ?? '—'} /></span>{/if}
                    {#if s.slug}<Ir para={{ servidor: s.slug }} classe="ml-auto font-semibold text-brand-text hover:underline max-md:py-2">Ver servidor ›</Ir>{/if}
                </div>
            </div>
        </Painel>
    {/each}
</div>

<Painel titulo="Disponibilidade dos sistemas" solto sub={plural(g.disponibilidade?.length ?? 0, 'monitor', 'monitores')}>
    <Tabela nome="Disponibilidade dos sistemas" min={980} colunas={['Sistema', 'Agora', { n: 'Resposta' }, { n: 'No ar 24h' }, { n: 'No ar 30d' }, { nome: 'Histórico', largura: '34%' }]} tem={!!g.disponibilidade?.length} vazio="Nenhum sistema monitorado.">
        {#each g.disponibilidade ?? [] as m, i (i)}
            <tr class="meio">
                <td><p class="nome">{m.nome ?? '—'}</p><p class="sub max-w-[260px] truncate" title={m.alvo}>{[m.tipo, m.alvo].filter(Boolean).join(' · ')}</p></td>
                <td><Situacao tom={tom(m.estado)} texto={AGORA[m.estado ?? ''] ?? m.estado ?? '—'} /></td>
                <td class="n"><span class="block">{ms(m.resp_ms)}</span><span class="sub block">média {ms(m.media_24h_ms)}</span></td>
                <td class="n">{noAr(m.pct_no_ar_24h)}</td>
                <td class="n">{noAr(m.pct_no_ar_30d)}</td>
                <td><Barra barra={m.barra} /></td>
            </tr>
        {/each}
    </Tabela>
</Painel>

{#if g.acesso?.length}
    <Painel titulo="Acesso" solto sub="catracas e leitores, por sistema">
        <Tabela nome="Acesso" min={720} colunas={['Sistema', { n: 'Aparelhos online' }, { n: 'Liberados hoje' }, { n: 'Negados hoje' }, 'Última coleta', '']} tem vazio="">
            {#each g.acesso as f, i (i)}
                <tr class="meio">
                    <td><p class="nome">{f.fonte ?? '—'}</p></td>
                    <td class="n">{f.online ?? 0} / {f.total ?? 0}</td>
                    <td class="n">{inteiro(f.hoje?.liberados)}</td>
                    <td class="n">{inteiro(f.hoje?.negados)}</td>
                    <td><span>{#if f.coleta !== 'ok'}<strong class="font-semibold text-crit">coleta com problema</strong> · {/if}<span class="tabular">{quando(f.ultima_coleta)}</span></span></td>
                    <td class="n"><Ir para={{ ver: 'acesso', fonte: f.fonte ?? undefined }} classe="font-semibold text-brand-text hover:underline whitespace-nowrap max-md:py-2">Ver aparelhos ›</Ir></td>
                </tr>
            {/each}
        </Tabela>
    </Painel>
{/if}
