<script lang="ts">
    import { untrack } from 'svelte';
    import Cabeca from '../carteira/Cabeca.svelte';
    import Campo from '../carteira/Campo.svelte';
    import Secao from '../carteira/Secao.svelte';
    import Anexos from '../financeiro/Anexos.svelte';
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
    import { despesas, valeEm } from './estado.svelte';
    import type { Ficha } from './tipos';

    let { id }: { id: number } = $props();
    let f = $state.raw<Ficha | null>(null);
    let erro = $state('');
    let eu = $derived(quadro.eu.despesas);
    // Lê de novo quando algo muda: com o painel aberto, o que o outro escreveu também chega.
    $effect(() => {
        void despesas.dados;
        const desistir = new AbortController();
        despesas.ler<Ficha>(untrack(() => id), desistir.signal).then((v) => { f = v; erro = ''; }, (e) => { if (!desistir.signal.aborted) { erro = frase(e); f = null; } });
        return () => desistir.abort();
    });

    let r = $derived(f?.despesa);
    let atrasada = $derived(r?.status === 'em_aberto' && r.vencimento < despesas.hoje);
    /** O que já saiu do Caixa só muda depois de desfazer. */
    let solto = $derived(eu.editar && r?.status !== 'pago');
    let deOnde = $derived(despesas.dados?.recorrentes.find((x) => x.id === r?.recorrente));
    /** Sem ela, a recorrente volta a prever a conta deste mês. */
    let voltaria = $derived(!!deOnde && !!r?.competencia && r.competencia >= despesas.atual && valeEm(deOnde, r.competencia));
    const fechar = () => despesas.abrir(null);
    const salvar = (corpo: object) => despesas.mandar('PUT', String(id), corpo);
    async function mudarVencimento(v: string | null) { return v ? salvar({ vencimento: v }) : false; }

    let desfazendo = $state<'pergunta' | 'indo' | null>(null);
    async function desfazer() {
        if (!desfazendo) return void (desfazendo = 'pergunta');
        if (desfazendo === 'indo') return;
        desfazendo = 'indo';
        await despesas.mandar('POST', `${id}/desfazer`);
        desfazendo = null;
    }
    async function remover() { if (await despesas.mandar('DELETE', String(id))) fechar(); }
    const trocarCancelada = () => despesas.mandar('POST', `${id}/${r!.status === 'cancelado' ? 'reabrir' : 'cancelar'}`);
    function outraIgual() {
        const x = r!;
        fechar();
        despesas.criando = { descricao: x.descricao, valor: x.valor, conta: x.conta, categoria: x.categoria, centro: x.centro, fornecedor: x.fornecedor?.id, forma: x.forma };
    }

    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition inline-flex items-center justify-center gap-1.5';
    const fino = `${botao} border border-btn-line text-ink-dim hover:border-brand hover:text-brand`;
    const item = 'flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink';
    const link = 'font-medium text-brand-text underline-offset-4 hover:underline';
</script>

{#snippet itens()}
    {#if eu.incluir}<button type="button" onclick={outraIgual} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome="mais" peso={1.7} /></span>Lançar outra igual</button>{/if}
    {#if solto}<button type="button" onclick={trocarCancelada} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome={r!.status === 'cancelado' ? 'voltou' : 'arquivo'} peso={1.7} /></span>{r!.status === 'cancelado' ? 'Reabrir' : 'Cancelar despesa'}</button>{/if}
{/snippet}

<Modal {fechar} rotulo={r ? `Despesa: ${r.descricao}` : 'Despesa'} lado largura={640}>
    <Cabeca titulo={r ? `${r.repete ? `Recorrente${r.competencia ? `, mês ${mesCurto(r.competencia)}` : ''}` : 'Despesa avulsa'}${f?.criada_em ? ` · lançada em ${data(f.criada_em)}` : ''}` : 'Despesa'} {fechar} remover={r && eu.excluir && r.status !== 'pago' ? remover : undefined} oQue="despesa"
            avisoDeRemover={voltaria ? 'Some com os anexos, mas volta sozinha, porque se repete todo mês. Para pular este mês, cancele em vez de remover.' : 'Some de vez, com os anexos.'} itens={r && (eu.incluir || solto) ? itens : undefined} />
    <div data-corpo-da-despesa class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6 [&>*]:shrink-0">
        {#if r && f}
            <div>
                <Texto valor={r.descricao} salvar={(v) => salvar({ descricao: v })} rotulo="Do que é" maximo={255} linha edita={eu.editar} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                <p class="mt-1 text-[13px] text-ink-mute [overflow-wrap:anywhere]">{r.fornecedor?.nome ?? 'Sem fornecedor'}{r.documento ? ` · ${comoDocumento(r.documento)}` : ''}</p>
                <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-3 rounded-lg border border-line bg-panel px-3.5 py-3">
                    <div class="min-w-0 flex-1 basis-[200px]">
                        <p class="font-display tabular text-[26px] font-semibold leading-none tracking-[-0.02em] [overflow-wrap:anywhere] {r.status === 'cancelado' ? 'text-ink-mute line-through' : ''}">{reais(r.status === 'pago' ? pago(r) : r.valor)}</p>
                        <p class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-[12.5px] text-ink-dim">
                            {#if r.status === 'pago'}<Selo cor="good">Paga</Selo>{r.pago_em ? `em ${diaInteiro(r.pago_em)}` : ''}{pago(r) !== r.valor ? `, de ${reais(r.valor)}` : ''}
                            {:else if r.status === 'cancelado'}<Selo>Cancelada</Selo>
                            {:else}<Selo cor={atrasada ? 'crit' : 'brand-text'}>{atrasada ? 'Em atraso' : 'Em aberto'}</Selo>{atrasada ? `venceu ${quandoVence(r.vencimento, despesas.hoje)}` : quandoVence(r.vencimento, despesas.hoje)}{/if}</p>
                    </div>
                    {#if eu.editar}
                        {#if r.status === 'em_aberto'}<button type="button" onclick={() => (despesas.baixando = [r!])} class="{botao} max-sm:w-full bg-brand text-on-brand hover:bg-brand-bright">Dar baixa</button>
                        {:else if r.status === 'cancelado'}<button type="button" onclick={trocarCancelada} class="{fino} max-sm:w-full">Reabrir</button>
                        {:else}<button type="button" onclick={desfazer} disabled={desfazendo === 'indo'} class="{desfazendo ? `${botao} border border-crit text-crit hover:bg-crit-tint` : fino} max-sm:w-full">{desfazendo === 'indo' ? 'Desfazendo…' : desfazendo ? 'Confirmar' : 'Desfazer pagamento'}</button>{/if}
                    {/if}
                    {#if desfazendo}<p role="status" class="basis-full text-[12.5px] leading-[1.45] text-ink-dim">{r.conta ? 'A saída é tirada do Caixa, o saldo da conta é refeito, e a despesa volta a ficar em aberto.' : 'A despesa volta a ficar em aberto. Ela foi paga por fora, então o Caixa não muda.'} <button type="button" onclick={() => (desfazendo = null)} class={link}>Deixar como está</button></p>{/if}
                </div>
                {#if r.status === 'pago'}<p class="mt-2 text-[12.5px] leading-[1.45] text-ink-mute">{r.conta ? '' : 'Paga por fora: não passou pelo Caixa daqui. '}{eu.editar ? 'Para mudar o valor ou a conta, desfaça o pagamento antes.' : ''}</p>{/if}
            </div>

            {#if deOnde}
                <button type="button" onclick={() => despesas.abrirFixa(deOnde.id)} class="group flex w-full items-center gap-3 rounded-lg border border-line px-3.5 py-2.5 text-left transition hover:border-brand">
                    <span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome="repete" peso={1.7} /></span>
                    <span class="min-w-0 flex-1 text-[13px] leading-[1.4]"><span class="font-medium">Se repete todo dia {deOnde.dia}</span><span class="block text-[12.5px] text-ink-mute">{deOnde.ativa ? 'O que mudar aqui vale só para esta conta.' : 'A recorrente está pausada.'}</span></span>
                    <span class="shrink-0 text-[12.5px] font-medium text-brand-text group-hover:underline underline-offset-4">Ver a recorrente</span></button>
            {/if}

            <Secao titulo="Dados">
                <Dados x={r} edita={eu.editar} {solto} {salvar}>
                    {#snippet datas()}<Campo rotulo="Vencimento" valor={r!.vencimento} mostrar={diaInteiro} tipo="date" salvar={mudarVencimento} edita={eu.editar} />{/snippet}
                </Dados>
            </Secao>
            <Anexos lista={despesas} {id} anexos={f.anexos} {eu} />
            <Historia {f} busca={r.descricao} criou="lançou esta despesa" />
        {:else}<p role="status" class="text-[13.5px] text-ink-dim">{erro || 'Carregando…'}</p>{/if}
    </div>
</Modal>
