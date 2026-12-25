<script lang="ts">
    import { quadro } from '../quadro.svelte';
    import { dataEHora, plural } from '../texto';
    import Escolha from './Escolha.svelte';
    import { monitor } from './estado.svelte';
    import { diaEHora, faz, gravidade, intervalo, tom } from './formato';
    import Numeros from './Numeros.svelte';
    import Origens from './Origens.svelte';
    import Paginas from './Paginas.svelte';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';
    import type { OQue } from './tipos';

    let a = $derived(monitor.recebidos!);
    const TIPOS: [string, string][] = [['monitor', 'Disponibilidade'], ['metric', 'Servidor'], ['device', 'Dispositivo de acesso'], ['source', 'Fonte de dispositivos'], ['hostinger', 'Hostinger']];
    const campo = 'h-9 max-md:h-11 rounded-control border-line bg-input py-0 text-[13px] text-ink-dim';
</script>

{#snippet oQue(o: OQue)}
    {#if o.link}<a href={o.link} target="_blank" rel="noopener" class="nome block truncate hover:text-brand-text" title="Abrir no AlfaMonitor">{o.nome}</a>{:else}<p class="nome truncate" title={o.nome}>{o.nome}</p>{/if}
    <p class="sub mt-0.5 flex min-w-0 items-center gap-1.5"><Situacao ponto={false} tom={null} texto={TIPOS.find((t) => t[0] === o.kind)?.[1] ?? o.kind} /><span class="min-w-0 truncate font-mono" title={o.entity}>{o.entity}</span></p>
{/snippet}

<div class="flex flex-wrap items-center gap-x-3 gap-y-2">
    <Origens />
    {#if a.ultimo_recebido}
        <select aria-label="Tipo" value={monitor.kind} onchange={(e) => monitor.filtrar({ kind: e.currentTarget.value })} class={campo}>
            <option value="">Todos os tipos</option>{#each TIPOS as [v, nome] (v)}<option value={v}>{nome}</option>{/each}
        </select>
        <Escolha nome="Histórico de" opcoes={[['7', '7 dias'], ['30', '30 dias'], ['90', '90 dias']]} valor={monitor.periodo} escolher={(periodo) => monitor.filtrar({ periodo })} />
        <label class="h-9 max-md:h-11 inline-flex cursor-pointer items-center gap-2 text-[13px] text-ink-dim"><input type="checkbox" checked={monitor.lembretes} onchange={(e) => monitor.filtrar({ lembretes: e.currentTarget.checked ? '1' : undefined })} class="rounded border-line bg-input text-brand">Mostrar lembretes</label>
        <p class="ml-auto pr-0.5 tabular text-[12px] text-ink-mute">último alerta recebido {diaEHora(a.ultimo_recebido)} ({faz(a.ultimo_recebido, quadro.agora)})</p>
    {/if}
</div>

<Numeros lista={[
    { rotulo: 'Fora agora', valor: a.fora, tom: a.fora ? 'crit' : null },
    { rotulo: 'Críticos agora', valor: a.criticos, tom: a.criticos ? 'crit' : null },
    { rotulo: 'Quedas em 7 dias', valor: a.quedas_7d, detalhe: 'lembretes não contam' },
    { rotulo: 'Voltaram em 24h', valor: a.voltas_24h },
]} />

{#if !a.ultimo_recebido}
    <div class="rounded-panel border border-line bg-subtle px-5 py-10 text-center">
        <p class="text-[14px] font-medium">O AlfaMonitor ainda não mandou nenhum alerta.</p>
        <p class="mt-1 text-[12.5px] text-ink-mute">{#if a.ligado}O token já foi emitido; falta o monitor mandar o primeiro alerta pelo webhook “AlfaMatriz”.{:else}O monitor manda os alertas com o token do <span class="font-mono">alfa:monitor-token</span>, cadastrado no webhook “AlfaMatriz” dele.{/if}</p>
    </div>
{:else}
    <Painel titulo="Fora agora" solto sub={plural(a.abertos.length, 'item', 'itens')}>
        <Tabela nome="Fora agora" min={980} colunas={['O quê', 'Cliente', 'Gravidade', 'Detalhe', 'Fora desde', 'Último aviso']} tem={a.abertos.length > 0} vazio="Nada fora do ar{monitor.kind ? ' neste tipo' : ''}.">
            {#each a.abertos as x (x.id)}
                <tr>
                    <td class="max-w-[300px]">{@render oQue(x.o_que)}</td>
                    <td>{x.cliente ?? '—'}</td>
                    <td><Situacao ponto={false} tom={tom(x.gravidade)} texto={gravidade(x.gravidade)} /></td>
                    <td class="max-w-[360px]"><p class="truncate max-md:whitespace-normal" title={x.detalhe}>{x.detalhe ?? '—'}</p></td>
                    <td class="whitespace-nowrap">{#if x.caiu_em}<span class="tabular block">{dataEHora(x.caiu_em)}</span><span class="sub block">há {intervalo(x.caiu_em, quadro.agora)}</span>{:else}—{/if}</td>
                    <td class="tabular whitespace-nowrap">{diaEHora(x.avisado_em)}</td>
                </tr>
            {/each}
        </Tabela>
    </Painel>

    <Painel titulo="Histórico" solto sub="últimos {monitor.periodo} dias · {plural(a.total, 'evento', 'eventos')}">
        <Tabela nome="Histórico" min={1000} colunas={['Quando', 'O quê', 'Evento', 'Gravidade', 'Detalhe']} tem={a.eventos.length > 0} vazio="Nenhum evento neste recorte.">
            {#each a.eventos as e (e.id)}
                <tr>
                    <td class="tabular whitespace-nowrap">{e.em ? dataEHora(e.em) : '—'}</td>
                    <td class="max-w-[300px]">{@render oQue(e.o_que)}</td>
                    <td>
                        <span class="flex flex-wrap gap-1.5"><Situacao ponto={false} tom={e.lembrete ? null : e.voltou ? 'good' : 'crit'} texto={e.lembrete ? 'Lembrete' : e.voltou ? 'Voltou' : 'Caiu'} />
                            {#if e.fora_de_ordem}<Situacao ponto={false} tom={null} texto="fora de ordem" dica="Chegou depois de um evento mais novo da mesma coisa" />{/if}</span>
                        {#if e.caiu_em && e.em}<span class="sub mt-1 block whitespace-nowrap">ficou fora {intervalo(e.caiu_em, e.em)}</span>{:else if e.voltou && !e.lembrete}<span class="sub mt-1 block whitespace-nowrap">sem queda registrada</span>{/if}
                    </td>
                    <td><Situacao ponto={false} tom={tom(e.gravidade)} texto={gravidade(e.gravidade)} /></td>
                    <td class="max-w-[380px]"><p class="truncate max-md:whitespace-normal" title={e.detalhe}>{e.detalhe ?? '—'}</p></td>
                </tr>
            {/each}
        </Tabela>
    </Painel>
    <Paginas trocar={(p) => monitor.filtrar(p)} pagina={a.pagina} por={30} total={a.total} nome="alertas recebidos" />
{/if}
