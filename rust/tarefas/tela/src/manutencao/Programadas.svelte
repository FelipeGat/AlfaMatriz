<script lang="ts">
    import { agenda } from '../compromissos.svelte';
    import { semanaCurta } from '../dias';
    import Marca from '../Marca.svelte';
    import { faz } from '../monitor/formato';
    import Painel from '../monitor/Painel.svelte';
    import Situacao from '../monitor/Situacao.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import { data, diaIso, hora, plural } from '../texto';
    import { ui } from '../ui.svelte';
    import { manutencao, nomeDoSistema } from './estado.svelte';
    import Tarefa from './Tarefa.svelte';

    let lista = $derived(manutencao.programadas!);
    // "Sem sistema" por último: é o que falta alguém dizer de quem é.
    let grupos = $derived([...Map.groupBy(lista, (p) => p.sistema)].sort(([a], [b]) => Number(a === null) - Number(b === null) || nomeDoSistema(a)!.localeCompare(nomeDoSistema(b)!, 'pt-BR')));

    const naAgenda = (em: number) => `agenda?visao=semana&em=${diaIso(em)}`;
    function abrir(e: MouseEvent, em: number) {
        if (e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        ui.irPara('agenda', naAgenda(em));
        agenda.lerEndereco();
    }
</script>

{#each grupos as [sistema, janelas] (sistema)}
    <Painel titulo={nomeDoSistema(sistema) ?? 'Sem sistema'} solto sub={plural(janelas.length, 'janela', 'janelas')}>
        {#snippet antes()}<Marca sistema={sistema ? quadro.sistemas.get(sistema) : undefined} />{/snippet}
        <Tabela nome={nomeDoSistema(sistema) ?? 'Sem sistema'} min={960} fixa tem vazio=""
                colunas={['Janela', { nome: 'Quando', largura: '250px' }, { nome: 'Tarefa', largura: '100px' }, { nome: 'Quem participa', largura: '220px' }, ...(quadro.eu.agenda.ler ? [{ nome: '', largura: '160px' }] : [])]}>
            {#each janelas as p (p.id)}
                {const comecou = $derived(p.inicio <= quadro.agora)}
                <tr data-janela={p.id}>
                    <td><p class="nome [overflow-wrap:anywhere]">{p.titulo}</p>{#if p.descricao}<p class="sub mt-0.5 line-clamp-2 [overflow-wrap:anywhere]" title={p.descricao}>{p.descricao}</p>{/if}</td>
                    <td class="tabular">
                        <p class="font-medium text-ink">{semanaCurta(diaIso(p.inicio)).replace('.', '')}, {data(p.inicio)}</p>
                        <p>{hora(p.inicio)}–{hora(p.fim)}{diaIso(p.fim) === diaIso(p.inicio) ? '' : ` (termina em ${data(p.fim).slice(0, 5)})`}</p>
                        {#if comecou}<p class="mt-1"><Situacao tom="warn" texto="acontecendo agora" /></p>{:else}<p class="sub">{faz(p.inicio, quadro.agora)}</p>{/if}
                    </td>
                    <td>{#if p.tarefa}<Tarefa t={p.tarefa} />{:else}—{/if}</td>
                    <td>{p.pessoas.join(', ') || '—'}</td>
                    {#if quadro.eu.agenda.ler}<td class="n"><a href={naAgenda(p.inicio)} onclick={(e) => abrir(e, p.inicio)} class="inline-flex h-[28px] max-md:h-11 items-center rounded-control border border-btn-line px-2.5 max-md:px-4 text-[12px] font-semibold text-ink-dim whitespace-nowrap transition hover:border-brand hover:text-brand">Abrir na Agenda</a></td>{/if}
                </tr>
            {/each}
        </Tabela>
    </Painel>
{:else}
    <div class="rounded-panel border border-line bg-subtle px-5 py-10 text-center">
        <p class="text-[13.5px] font-medium">Nenhuma janela de manutenção marcada.</p>
        <p class="mx-auto mt-1 max-w-[56ch] text-[12.5px] text-ink-mute">As janelas são compromissos da Agenda na categoria Deploy / manutenção. Escolha o sistema ao marcar, e ela aparece aqui até terminar.</p>
    </div>
{/each}
