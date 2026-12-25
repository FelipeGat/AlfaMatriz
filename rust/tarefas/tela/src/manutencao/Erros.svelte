<script lang="ts">
    import Marca from '../Marca.svelte';
    import Escolha from '../monitor/Escolha.svelte';
    import { faz, inteiro } from '../monitor/formato';
    import Numeros from '../monitor/Numeros.svelte';
    import Painel from '../monitor/Painel.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { data, dataEHora, hora, tituloLegivel } from '../texto';
    import Confirmar, { type Pergunta } from './Confirmar.svelte';
    import { manutencao, nomeDoSistema } from './estado.svelte';
    import Regras from './Regras.svelte';
    import Semana from './Semana.svelte';
    import Sistemas from './Sistemas.svelte';
    import Tarefa from './Tarefa.svelte';
    import type { Erro, Regra } from './tipos';

    let e = $derived(manutencao.erros!);
    let calibra = $derived(quadro.eu.manutencao.editar);
    let abertos = $state<Record<number, boolean>>({});
    let pergunta = $state.raw<Pergunta | null>(null);
    let regras = $derived(new Map(e.regras.map((r) => [r.id, r])));
    let grupos = $derived(e.sistemas.filter((s) => !manutencao.sistema || s.id === manutencao.sistema).map((s) => ({ ...s, erros: e.erros.filter((x) => x.sistema === s.id) })));
    let comErro = $derived(grupos.filter((g) => g.erros.length));
    // Cheio de painéis vazios, o que tem erro se perderia. Mas "ligado e sem erro" é notícia, e fica dita.
    let emPaz = $derived(grupos.filter((g) => !g.quantos));

    const primeiraLinha = (t: string) => tituloLegivel(t.split('\n')[0]!).slice(0, 160);
    const classe = (x: string) => x.split(/[\\.]/).at(-1)!;
    const doErro = (n: number) => `${inteiro(n)} ${n === 1 ? 'erro' : 'erros'}`;

    function ignorar(x: Erro) {
        pergunta = {
            titulo: `Ignorar este erro no ${nomeDoSistema(x.sistema)}?`,
            trecho: primeiraLinha(x.mensagem),
            texto: 'Ele continua contado, mas deixa de abrir tarefa e de avisar. Dá para desfazer em “O que o vigia ignora”, no fim desta tela.',
            acao: 'Ignorar',
            fazer: () => manutencao.mandar('POST', `erros/${x.id}/ignorar`),
        };
    }
    function vigiar(r: Regra) {
        pergunta = {
            titulo: 'Voltar a vigiar?',
            trecho: r.padrao,
            texto: `Esta regra vale ${r.sistema ? `no ${nomeDoSistema(r.sistema)}` : 'em todos os sistemas'} e cala ${doErro(r.calados)}. Sem ela, o que aparecer de novo abre tarefa.`,
            acao: 'Voltar a vigiar',
            fazer: () => manutencao.mandar('DELETE', `ignorados/${r.id}`),
        };
    }
    const acao = 'h-[28px] max-md:h-11 px-2.5 max-md:px-4 rounded-control border border-btn-line text-[12px] font-semibold text-ink-dim whitespace-nowrap transition hover:border-brand hover:text-brand';
</script>

<Numeros lista={[
    { rotulo: 'Erros vigiados', valor: inteiro(e.numeros.vigiados), detalhe: 'abrem tarefa quando aparecem' },
    { rotulo: 'Vezes em 24 horas', valor: inteiro(e.numeros.vezes_24h), detalhe: 'os ignorados entram na conta' },
    { rotulo: 'Picos na semana', valor: inteiro(e.numeros.picos), detalhe: 'muito acima do normal deles', tom: e.numeros.picos ? 'warn' : null },
    { rotulo: 'Ignorados', valor: inteiro(e.numeros.ignorados), detalhe: 'contados, sem tarefa nem aviso' },
]} />

{#if e.sistemas.length}
    <div class="flex flex-col gap-2.5">
        <Sistemas lista={e.sistemas} oQue="erros" />
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <Escolha nome="Situação" opcoes={[['vigiados', 'Vigiados'], ['ignorados', 'Ignorados'], ['todos', 'Todos']]} valor={manutencao.situacao} escolher={(situacao) => manutencao.filtrar({ situacao })} />
            <Escolha nome="Ambiente" opcoes={[['', 'Produção e staging'], ['producao', 'Produção'], ['staging', 'Staging']]} valor={manutencao.ambiente} escolher={(ambiente) => manutencao.filtrar({ ambiente })} />
            {#if calibra || e.regras.length}<button type="button" onclick={() => document.getElementById('regras')?.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })}
                class="ml-auto max-md:ml-0 max-md:min-h-11 text-[12.5px] font-medium text-brand-text hover:underline">O que o vigia ignora ({e.regras.length})</button>{/if}
        </div>
    </div>
{:else}
    <div class="rounded-panel border border-line bg-subtle px-5 py-10 text-center">
        <p class="text-[13.5px] font-medium">Nenhum sistema manda erros ao vigia ainda.</p>
        <p class="mt-1 text-[12.5px] text-ink-mute">O vigia é ligado em cada servidor, com a chave do sistema.</p>
    </div>
{/if}

{#each comErro as g (g.id)}
    <Painel titulo={nomeDoSistema(g.id)!} solto sub="{g.erros.length < g.quantos ? `${g.erros.length} de ` : ''}{doErro(g.quantos)} · {inteiro(g.erros.reduce((n, x) => n + x.dias.reduce((a, b) => a + b, 0), 0))} vezes na semana">
        {#snippet antes()}<Marca sistema={quadro.sistemas.get(g.id)} />{/snippet}
        <Tabela nome={nomeDoSistema(g.id)!} min={calibra ? 1140 : 990} fixa tem vazio=""
                colunas={['Erro', { nome: 'Última semana', largura: '185px' }, { n: 'Vezes', largura: '132px' }, { nome: 'Última vez', largura: '147px' }, { nome: 'Primeira vez', largura: '110px' }, { nome: 'Tarefa', largura: '130px' }, ...(calibra ? [{ nome: '', largura: '142px' }] : [])]}>
            {#each g.erros as x (x.id)}
                {const regra = $derived(x.regra ? regras.get(x.regra) : undefined)}
                {const semana = $derived(x.dias.reduce((a, b) => a + b, 0))}
                <tr data-erro={x.id}>
                    <td>
                        <button type="button" onclick={() => (abertos[x.id] = !abertos[x.id])} aria-expanded={!!abertos[x.id]} title={abertos[x.id] ? 'Recolher' : 'Ver a mensagem inteira'}
                                class="nome block w-full text-left hover:text-brand-text [overflow-wrap:anywhere] {x.ignorado ? '!text-ink-mute' : ''}"><span class={abertos[x.id] ? '' : 'line-clamp-2 max-md:line-clamp-3'}>{primeiraLinha(x.mensagem)}</span></button>
                        <span class="mt-1 flex min-w-0 flex-wrap items-center gap-1.5">
                            <Selo cor={x.ambiente === 'staging' ? 'amber' : null}>{x.ambiente === 'staging' ? 'staging' : 'produção'}</Selo>
                            {#if x.ignorado}<Selo>ignorado</Selo>{/if}
                            {#if x.excecao}<span class="sub min-w-0 truncate" title={x.excecao}>{classe(x.excecao)}</span>{/if}
                        </span>
                        {#if abertos[x.id]}<p data-mensagem class="mt-2 max-h-[260px] overflow-y-auto rounded-control border border-line bg-input px-3 py-2.5 font-mono text-[12px] leading-[1.55] text-ink-dim whitespace-pre-wrap [overflow-wrap:anywhere]">{x.excecao ? `${x.excecao}\n` : ''}{x.mensagem}</p>{/if}
                    </td>
                    <td>
                        <div class="flex items-end gap-2"><Semana dias={x.dias} pico={!!x.pico_em} />{#if x.pico_em}<Selo cor="crit" dica="Aviso de pico em {dataEHora(x.pico_em)}">pico</Selo>{/if}</div>
                        {#if x.hora_mais_cheia}<p class="sub mt-1 whitespace-nowrap" title="A hora em que ele mais apareceu na semana">mais às {hora(x.hora_mais_cheia.em).slice(0, 2)}h de {data(x.hora_mais_cheia.em).slice(0, 5)}: {inteiro(x.hora_mais_cheia.total)}</p>{/if}
                    </td>
                    <td class="n"><p class="nome">{inteiro(x.total)}</p><p class="sub">{inteiro(semana)} na semana</p></td>
                    <td class="tabular whitespace-nowrap">{#if x.ultima_vez}<p>{dataEHora(x.ultima_vez)}</p><p class="sub">{faz(x.ultima_vez, quadro.agora)}</p>{:else}—{/if}</td>
                    <td class="tabular whitespace-nowrap">{#if x.primeira_vez}<p title={dataEHora(x.primeira_vez)}>{data(x.primeira_vez)}</p><p class="sub">{hora(x.primeira_vez)}</p>{:else}—{/if}</td>
                    <td>{#if x.tarefa}<div><Tarefa t={x.tarefa} etapa /></div>{:else}—{/if}</td>
                    {#if calibra}<td class="n">{#if !x.ignorado}<button type="button" onclick={() => ignorar(x)} class={acao}>Ignorar</button>{:else if regra}<button type="button" onclick={() => vigiar(regra)} class={acao}>Voltar a vigiar</button>{/if}</td>{/if}
                </tr>
            {/each}
        </Tabela>
    </Painel>
{/each}

{#if emPaz.length}
    <p data-em-paz class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-panel border border-line bg-subtle px-4 py-3 text-[12.5px] text-ink-dim">
        <span>{manutencao.situacao === 'ignorados' ? 'Nada ignorado em' : 'O vigia está ligado e não trouxe nada neste recorte em'}</span>
        {#each emPaz as s (s.id)}<span class="inline-flex items-center gap-1.5 font-medium text-ink"><Marca sistema={quadro.sistemas.get(s.id)} />{nomeDoSistema(s.id)}</span>{/each}
    </p>
{/if}
{#if e.cortou}<p class="text-[12.5px] text-ink-mute">A lista mostra os {e.erros.length} erros vistos por último. Escolha um sistema para chegar aos outros.</p>{/if}

{#if calibra || e.regras.length}<div id="regras" class="scroll-mt-2"><Regras regras={e.regras} {calibra} {vigiar} {acao} /></div>{/if}
{#if pergunta}<Confirmar p={pergunta} fechar={() => (pergunta = null)} />{/if}
