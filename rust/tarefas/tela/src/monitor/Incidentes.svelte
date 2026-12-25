<script lang="ts">
    import { achatar, plural } from '../texto';
    import Escolha from './Escolha.svelte';
    import { monitor } from './estado.svelte';
    import { duracao, gravidade, idDoCliente, quando, tom } from './formato';
    import Ir from './Ir.svelte';
    import Origens from './Origens.svelte';
    import Paginas from './Paginas.svelte';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';
    import type { Incidente } from './tipos';

    const POR = 50;
    const SEM = 'Sem cliente (disponibilidade)';
    let lista = $derived([...monitor.incidentes].sort((a, b) => ((b.inicio ?? '') > (a.inicio ?? '') ? 1 : (b.inicio ?? '') < (a.inicio ?? '') ? -1 : 0)));
    let pagina = $derived(Math.min(monitor.pagina, Math.max(1, Math.ceil(lista.length / POR))));
    let grupos = $derived.by<[string, Incidente[]][]>(() => {
        if (!monitor.porCliente) return lista.length ? [['', lista.slice((pagina - 1) * POR, pagina * POR)]] : [];
        const por = new Map<string, Incidente[]>();
        for (const i of lista) { const nome = i.cliente?.nome ?? SEM; por.set(nome, [...(por.get(nome) ?? []), i]); }
        return [...por].sort((a, b) => (achatar(a[0]) < achatar(b[0]) ? -1 : 1));
    });
</script>

<div class="flex flex-wrap items-center gap-x-3 gap-y-2">
    <Origens />
    <Escolha nome="Quais" opcoes={[['aberto', 'Em aberto'], ['historico', 'Histórico']]} valor={monitor.estado} escolher={(estado) => monitor.filtrar({ estado })} />
    {#if monitor.estado === 'historico'}<Escolha nome="Período" opcoes={[['1', '1 dia'], ['7', '7 dias'], ['30', '30 dias']]} valor={String(monitor.dias)} escolher={(dias) => monitor.filtrar({ dias })} />{/if}
    <Escolha nome="Gravidade" opcoes={[['', 'Críticos e avisos'], ['crit', 'Só críticos'], ['warn', 'Só avisos']]} valor={monitor.sev} escolher={(sev) => monitor.filtrar({ sev })} />
    <Escolha nome="Como ver" opcoes={[['lista', 'Em lista'], ['cliente', 'Por cliente']]} valor={monitor.porCliente ? 'cliente' : 'lista'} escolher={(visao) => monitor.filtrar({ visao })} />
</div>
<p class="-mt-1 text-[12px] text-ink-mute">Fora do horário e silenciados ficam de fora, como no monitor.</p>

{#each grupos as [grupo, incidentes] (grupo)}
    <Painel titulo={grupo || (monitor.estado === 'aberto' ? 'Em aberto' : 'Histórico')} solto sub={plural(grupo ? incidentes.length : lista.length, 'incidente', 'incidentes')}>
        <Tabela nome={grupo || 'Incidentes'} min={monitor.porCliente ? 820 : 980} tem vazio=""
                colunas={[{ nome: 'Gravidade', largura: '110px' }, 'O quê', ...(monitor.porCliente ? [] : ['Cliente']), 'Caiu', 'Voltou', { n: 'Fora por' }, { n: 'Na semana' }]}>
            {#each incidentes as i, n (i.id ?? n)}
                {const cliente = $derived(idDoCliente(i.cliente))}
                <tr>
                    <!-- A gravidade fica depois de resolvido, sem cor: cor é para o que está fora agora. -->
                    <td><Situacao tom={i.aberto ? tom(i.sev) : null} texto={i.sev === 'crit' || i.sev === 'warn' ? gravidade(i.sev) : 'Resolvido'} /></td>
                    <td><p class="nome">{i.nome ?? '—'}</p><p class="sub">{i.tipo === 'dispositivos' ? `Aparelho · ${i.origem ?? ''}` : 'Disponibilidade'}</p></td>
                    {#if !monitor.porCliente}<td>{#if cliente}<Ir para={{ cliente }} classe="hover:text-brand-text">{i.cliente?.nome ?? '—'}</Ir>{:else}—{/if}</td>{/if}
                    <td class="tabular whitespace-nowrap">{quando(i.inicio)}</td>
                    <td class="tabular whitespace-nowrap">{i.fim ? quando(i.fim) : 'ainda fora'}</td>
                    <td class="n">{duracao(i.duracao_s)}</td>
                    <td class="n" title="Outras quedas da mesma coisa nos últimos 7 dias, além desta">{i.recorrencia_7d ?? 0}×</td>
                </tr>
            {/each}
        </Tabela>
    </Painel>
{:else}
    <p class="rounded-panel border border-line bg-subtle px-5 py-10 text-center text-[13px] text-ink-mute">{monitor.estado === 'aberto' ? 'Nenhum incidente em aberto.' : 'Nenhum incidente neste período.'}</p>
{/each}
{#if !monitor.porCliente}<Paginas trocar={(p) => monitor.filtrar(p)} {pagina} por={POR} total={lista.length} nome="incidentes" />{/if}
