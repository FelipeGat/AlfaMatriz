<script lang="ts">
    import { untrack } from 'svelte';
    import Cabeca from '../carteira/Cabeca.svelte';
    import Campo from '../carteira/Campo.svelte';
    import Secao from '../carteira/Secao.svelte';
    import Historia from '../financeiro/Historia.svelte';
    import { mesCurto, pago, quandoVence } from '../financeiro/lancamentos.svelte';
    import { comoDocumento, reais } from '../funil/formato';
    import Texto from '../funil/Texto.svelte';
    import Icone from '../Icone.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import { frase } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { data, diaInteiro } from '../texto';
    import Dados from './Dados.svelte';
    import { despesas, venceEm } from './estado.svelte';
    import type { Despesa, FichaDaRecorrente } from './tipos';

    let { id }: { id: number } = $props();
    let f = $state.raw<FichaDaRecorrente | null>(null);
    let erro = $state('');
    let indo = $state(false);
    let eu = $derived(quadro.eu.despesas);
    $effect(() => {
        void despesas.dados;
        const desistir = new AbortController();
        despesas.ler<FichaDaRecorrente>(`recorrentes/${untrack(() => id)}`, desistir.signal).then((v) => { f = v; erro = ''; }, (e) => { if (!desistir.signal.aborted) { erro = frase(e); f = null; } });
        return () => desistir.abort();
    });
    let x = $derived(f?.recorrente);
    let acabou = $derived(!!x?.fim && x.fim.slice(0, 7) < despesas.atual);
    let documento = $derived(f?.lancadas.find((d) => d.fornecedor?.id === x?.fornecedor?.id)?.documento);
    const fechar = () => despesas.abrirFixa(null);
    const salvar = (corpo: object) => despesas.mandar('PUT', `recorrentes/${id}`, corpo);
    async function remover() { if (await despesas.mandar('DELETE', `recorrentes/${id}`)) fechar(); }
    async function com(fazer: () => Promise<boolean>) {
        if (indo) return;
        indo = true;
        await fazer();
        indo = false;
    }
    const DIAS = Array.from({ length: 31 }, (_, i) => [String(i + 1), `Todo dia ${i + 1}`] as const);
    const estado = (d: Despesa): [string, string | null] => (d.status === 'pago' ? ['Paga', 'good'] : d.status === 'cancelado' ? ['Cancelada', null] : d.vencimento < despesas.hoje ? ['Em atraso', 'crit'] : ['Em aberto', 'brand-text']);
    const fino = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition inline-flex items-center justify-center gap-1.5 border border-btn-line text-ink-dim hover:border-brand hover:text-brand disabled:opacity-60';
</script>

<Modal {fechar} rotulo={x ? `Recorrente: ${x.descricao}` : 'Recorrente'} lado largura={640}>
    <Cabeca titulo={f?.criada_em ? `Recorrente · cadastrada em ${data(f.criada_em)}` : 'Recorrente'} {fechar} remover={x && eu.excluir ? remover : undefined} oQue="recorrente"
            avisoDeRemover="Não nasce mais nenhuma conta dela. As que já foram lançadas continuam na lista." />
    <div data-corpo-da-recorrente class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6 [&>*]:shrink-0">
        {#if x && f}
            <div>
                <Texto valor={x.descricao} salvar={(v) => salvar({ descricao: v })} rotulo="Do que é" maximo={255} linha edita={eu.editar} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                <p class="mt-1 text-[13px] text-ink-mute [overflow-wrap:anywhere]">{x.fornecedor?.nome ?? 'Sem fornecedor'}{documento ? ` · ${comoDocumento(documento)}` : ''}</p>
                <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-3 rounded-lg border border-line bg-panel px-3.5 py-3">
                    <div class="min-w-0 flex-1 basis-[200px]">
                        <p class="font-display tabular text-[26px] font-semibold leading-none tracking-[-0.02em] [overflow-wrap:anywhere] {x.ativa && !acabou ? '' : 'text-ink-mute'}">{reais(x.valor)}<span class="ml-1.5 font-sans text-[13px] font-normal tracking-normal text-ink-mute">por mês</span></p>
                        <p class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-[12.5px] text-ink-dim">
                            {#if acabou}<Selo>Terminada</Selo>acabou em {mesCurto(x.fim!)}{:else if !x.ativa}<Selo cor="warn">Pausada</Selo>não lança mais nada até ser reativada{:else}<Selo cor="good">Ativa</Selo>entra sozinha todo dia 1º{/if}</p>
                    </div>
                    {#if eu.editar && !acabou}<button type="button" onclick={() => com(() => salvar({ ativa: !x!.ativa }))} disabled={indo} class="{fino} max-sm:w-full"><span class="h-3.5 w-3.5"><Icone nome={x.ativa ? 'pausar' : 'tocar'} peso={1.9} /></span>{x.ativa ? 'Pausar' : 'Reativar'}</button>{/if}
                    {#if despesas.faltaLancar(x)}
                        <div class="flex basis-full flex-wrap items-center gap-x-3 gap-y-2 border-t border-rule pt-3 text-[12.5px] leading-[1.45] text-ink-dim"><p class="min-w-0 flex-1 basis-[220px]">A conta deste mês ainda não foi lançada. Venceria em {diaInteiro(venceEm(despesas.atual, x.dia))}.</p>
                            {#if eu.incluir}<button type="button" onclick={() => com(() => despesas.lancar(despesas.atual, [id]))} disabled={indo} class="{fino} max-sm:w-full">Lançar agora</button>{/if}</div>
                    {/if}
                </div>
            </div>

            <Secao titulo="Dados" nota={eu.editar ? 'O que mudar vale para as próximas contas. As já lançadas ficam como estão.' : undefined}>
                <Dados {x} edita={eu.editar} {salvar}>
                    {#snippet datas()}
                        <Campo rotulo="Vence" valor={String(x!.dia)} opcoes={DIAS} salvar={(v) => salvar({ dia: Number(v) })} edita={eu.editar} />
                        <Campo rotulo="Começa em" valor={x!.inicio} mostrar={diaInteiro} tipo="date" salvar={async (v) => (v ? salvar({ inicio: v }) : false)} edita={eu.editar} />
                        <Campo rotulo="Termina em" valor={x!.fim} mostrar={diaInteiro} tipo="date" salvar={(v) => salvar({ fim: v })} edita={eu.editar} />
                    {/snippet}
                </Dados>
                {#if x.dia > 28}<p class="mt-2 text-[12.5px] leading-[1.45] text-ink-mute">Em mês mais curto, vence no último dia dele.</p>{/if}
            </Secao>

            <Secao titulo="Contas já lançadas">
                {#if f.lancadas.length}
                    <ul class="overflow-hidden rounded-lg border border-line divide-y divide-[color:var(--rule)]">
                        {#each f.lancadas as d (d.id)}
                            {const [nome, cor] = $derived(estado(d))}
                            <li><button type="button" onclick={() => despesas.abrir(d.id)} class="flex w-full items-center gap-3 px-3.5 py-2.5 max-md:min-h-11 text-left transition hover:bg-chip">
                                <span class="min-w-0 flex-1"><span class="block text-[13.5px] font-medium">{d.competencia ? `Mês ${mesCurto(d.competencia)}` : diaInteiro(d.vencimento)}</span><span class="block text-[12.5px] text-ink-mute">{d.status === 'pago' && d.pago_em ? `paga em ${diaInteiro(d.pago_em)}` : `vencimento ${diaInteiro(d.vencimento)}${d.status === 'em_aberto' ? `, ${quandoVence(d.vencimento, despesas.hoje)}` : ''}`}</span></span>
                                <Selo {cor}>{nome}</Selo><span class="min-w-[84px] shrink-0 text-right tabular text-[13.5px] font-medium {d.status === 'cancelado' ? 'text-ink-mute line-through' : ''}">{reais(d.status === 'pago' ? pago(d) : d.valor)}</span></button></li>
                        {/each}
                    </ul>
                {:else}<p class="text-[13px] text-ink-mute">Nenhuma ainda.</p>{/if}
            </Secao>
            <Historia {f} busca={x.descricao} criou="cadastrou esta recorrente" />
        {:else}<p role="status" class="text-[13.5px] text-ink-dim">{erro || 'Carregando…'}</p>{/if}
    </div>
</Modal>
