<script lang="ts">
    import { untrack } from 'svelte';
    import Cabeca from '../carteira/Cabeca.svelte';
    import Campo from '../carteira/Campo.svelte';
    import Quadro from '../carteira/Quadro.svelte';
    import Secao from '../carteira/Secao.svelte';
    import Historia from '../financeiro/Historia.svelte';
    import Texto from '../funil/Texto.svelte';
    import Icone from '../Icone.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import { frase } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { data, plural } from '../texto';
    import { caixa, falado, tipoDaConta, TIPOS_DE_CONTA } from './estado.svelte';
    import type { Ficha } from './tipos';

    let { id }: { id: number } = $props();
    let f = $state.raw<Ficha | null>(null);
    let erro = $state('');
    let indo = $state(false);
    let eu = $derived(quadro.eu.caixa);
    $effect(() => {
        void caixa.dados;
        const desistir = new AbortController();
        caixa.ler<Ficha>(`contas/${untrack(() => id)}`, desistir.signal).then((v) => { f = v; erro = ''; }, (e) => { if (!desistir.signal.aborted) { erro = frase(e); f = null; } });
        return () => desistir.abort();
    });
    let c = $derived(f?.conta);
    const fechar = () => caixa.abrir(null);
    const salvar = (corpo: object) => caixa.mandar('PUT', `contas/${id}`, corpo);
    async function remover() { if (await caixa.mandar('DELETE', `contas/${id}`)) fechar(); }
    async function trocar() {
        if (indo) return;
        indo = true;
        await salvar({ ativa: !c!.ativa });
        indo = false;
    }
    /** "2 receitas em aberto, 1 recorrente e 1 revenda". */
    let usada = $derived.by(() => {
        const u = f?.usos;
        const l = u ? [u.receitas && plural(u.receitas, 'receita em aberto', 'receitas em aberto'), u.despesas && plural(u.despesas, 'despesa em aberto', 'despesas em aberto'), u.recorrentes && plural(u.recorrentes, 'recorrente', 'recorrentes'), u.revendas && plural(u.revendas, 'revenda', 'revendas')].filter(Boolean) : [];
        return l.length > 1 ? `${l.slice(0, -1).join(', ')} e ${l.at(-1)}` : l[0] || '';
    });
    const fino = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition inline-flex items-center justify-center gap-1.5 border border-btn-line text-ink-dim hover:border-brand hover:text-brand disabled:opacity-60';
</script>

<Modal {fechar} rotulo={c ? `Conta: ${c.nome}` : 'Conta'} lado largura={600}>
    <Cabeca titulo={f?.criada_em ? `Conta · cadastrada em ${data(f.criada_em)}` : 'Conta'} {fechar} remover={c && !c.lancamentos && eu.excluir ? remover : undefined} oQue="conta"
            avisoDeRemover={usada ? `Ficam sem conta: ${usada}.` : 'Ela não tem nenhum lançamento.'} />
    <div data-corpo-da-conta class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6 [&>*]:shrink-0">
        {#if c && f}
            <div>
                <Texto valor={c.nome} salvar={(v) => salvar({ nome: v })} rotulo="Nome da conta" maximo={255} linha edita={eu.editar} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                <div class="mt-4 rounded-lg border border-line bg-panel px-3.5 py-3">
                    <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-1.5"><p class="font-display tabular text-[26px] font-semibold leading-none tracking-[-0.02em] [overflow-wrap:anywhere] {c.saldo < 0 ? 'text-crit' : ''}">{falado(c.saldo)}</p><Selo cor={c.ativa ? 'good' : null}>{c.ativa ? 'Ativa' : 'Desativada'}</Selo></div>
                    <p class="mt-2 text-[12.5px] leading-[1.45] text-ink-dim">{c.lancamentos ? `Saldo de agora, com ${plural(c.lancamentos, 'lançamento', 'lançamentos')}.` : 'Nenhum lançamento ainda.'}{c.lancamentos && !c.acertada ? ' Ninguém disse ainda quanto já havia nela.' : ''}</p>
                    <div class="mt-3 flex flex-wrap gap-2 [&>*]:max-sm:flex-1">
                        {#if eu.editar}<button type="button" onclick={() => caixa.acertar(id)} class={fino}>Acertar saldo</button>{/if}
                        {#if c.lancamentos}<button type="button" onclick={() => caixa.filtrar({ conta: String(id), ver: undefined, mes: 'todos', de: undefined, ate: undefined })} class={fino}>Ver o extrato</button>{/if}
                        {#if eu.editar}<button type="button" onclick={trocar} disabled={indo} class={fino}><span class="h-3.5 w-3.5"><Icone nome={c.ativa ? 'pausar' : 'tocar'} peso={1.9} /></span>{c.ativa ? 'Desativar' : 'Reativar'}</button>{/if}
                    </div>
                </div>
            </div>
            <Secao titulo="Dados">
                <Quadro>
                    <Campo rotulo="Tipo" valor={c.tipo} opcoes={TIPOS_DE_CONTA.slice()} falado={tipoDaConta(c.tipo)} salvar={(v) => salvar({ tipo: v })} edita={eu.editar} />
                    <Campo rotulo="Código do banco" valor={c.banco} maximo={10} exemplo="001" salvar={(v) => salvar({ banco: v })} edita={eu.editar} />
                    <Campo rotulo="Agência" valor={c.agencia} maximo={20} salvar={(v) => salvar({ agencia: v })} edita={eu.editar} />
                    <Campo rotulo="Número da conta" valor={c.numero} maximo={30} salvar={(v) => salvar({ numero: v })} edita={eu.editar} />
                </Quadro>
            </Secao>
            <Secao titulo="Onde ela é usada">
                <p class="text-[13px] leading-[1.5] text-ink-dim">{usada ? `Está escolhida em ${usada}.` : 'Nada em aberto está ligado a ela.'}{c.lancamentos && eu.excluir ? ' Como tem lançamentos, só pode ser desativada: remover apagaria o extrato.' : ''}</p>
                {#if !c.ativa}<p class="mt-1 text-[13px] leading-[1.5] text-ink-dim">Desativada, não aparece para escolher em Receitas e em Despesas, nem entra no saldo do alto.</p>{/if}
            </Secao>
            <Historia {f} busca={c.nome} criou="cadastrou esta conta" />
        {:else}<p role="status" class="text-[13.5px] text-ink-dim">{erro || 'Carregando…'}</p>{/if}
    </div>
</Modal>
