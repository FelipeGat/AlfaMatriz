<script lang="ts">
    import { onMount } from 'svelte';
    import { mesFalado } from '../faturamento/estado.svelte';
    import { quandoVence } from '../financeiro/lancamentos.svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import { somarDias } from '../dias';
    import { quadro } from '../quadro.svelte';
    import { diaEMes, diaInteiro, plural } from '../texto';
    import Dados from './Dados.svelte';
    import Emitir from './Emitir.svelte';
    import { cobrancas, FALTAS, somaDe, vivo } from './estado.svelte';
    import Lista from './Lista.svelte';
    import Produto from './Produto.svelte';

    onMount(() => cobrancas.acompanhar());
    let r = $derived(cobrancas.revenda);
    let eu = $derived(quadro.eu.boletos);
    let largura = $state(0);
    let corpo = $state<HTMLElement>();
    let grupos = $derived([['Pagam por cliente', cobrancas.revendas.filter((x) => x.por_cliente)], ['Não pagam por cliente', cobrancas.revendas.filter((x) => !x.por_cliente)]] as const);
    let vivas = $derived(cobrancas.abertas.filter(vivo));
    let vencidas = $derived(cobrancas.abertas.filter((c) => c.vencimento < cobrancas.hoje));
    // As mesmas cobranças duas vezes não dizem nada de novo. Valor igual não basta: mensalidade costuma repetir.
    let outrasVencidas = $derived(vencidas.length !== cobrancas.perdidas.length || vencidas.some((c) => !cobrancas.perdidas.some((x) => x.id === c.id)) ? vencidas.length : 0);
    let emitindo = $derived(r?.cobrancas.find((c) => c.id === cobrancas.emitindo));
    let contados = $derived(r?.produtos.filter((p) => p.quantos) ?? []);
    let semPreco = $derived(contados.filter((p) => p.preco === null && !p.outro_preco));
    const lista = (l: string[]) => new Intl.ListFormat('pt-BR').format(l);
    function preencher() {
        const dados = corpo?.querySelector('[data-dados-do-boleto]');
        dados?.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        const rotulo = [...(dados?.querySelectorAll('label') ?? [])].find((l) => l.textContent?.includes('Falta'));
        rotulo?.querySelector<HTMLElement>('input, select')?.focus({ preventScroll: true });
    }

    let trocando = $state<'pergunta' | 'indo' | null>(null);
    $effect(() => { void r?.id; trocando = null; });
    async function trocarModo() {
        if (trocando !== 'pergunta') return void (trocando = 'pergunta');
        trocando = 'indo';
        await cobrancas.gravar(String(r!.id), { por_cliente: !r!.por_cliente });
        trocando = null;
    }
    const botao = 'h-[34px] max-md:h-11 max-sm:w-full px-3.5 rounded-control text-[12.5px] font-semibold whitespace-nowrap transition border border-btn-line bg-panel hover:border-brand hover:text-brand disabled:opacity-60';
    const aviso = 'flex flex-wrap items-center gap-x-4 gap-y-2 rounded-panel border border-[color:var(--warn-line)] bg-[color:var(--warn-tint)] px-4 py-2.5 text-[13px] leading-[1.5]';
</script>

{#if cobrancas.dados && r}
    <div class="shrink-0 flex flex-wrap items-center gap-x-4 gap-y-2">
        <select aria-label="Revenda" value={r.id} onchange={(e) => cobrancas.escolher(Number(e.currentTarget.value))}
                class="h-9 max-md:h-11 w-[320px] max-w-full max-md:w-full py-0 pl-3 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] font-medium text-ellipsis">
            {#each grupos as [nome, l] (nome)}{#if l.length}<optgroup label={nome}>{#each l as x (x.id)}<option value={x.id}>{x.nome}</option>{/each}</optgroup>{/if}{/each}
        </select>
        {#if !quadro.ligado}<span role="status" class="text-[12px] text-warn">Sem conexão. Religando…</span>{/if}
    </div>
    <!-- A folga do fim deixa a última linha sair de baixo do "Conversas". -->
    <div bind:this={corpo} bind:clientWidth={largura} data-corpo-da-cobranca class="pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0">
        {#if cobrancas.erro}<p role="status" class="text-[12.5px] text-warn">Não consegui atualizar: {cobrancas.erro}</p>{/if}
        {#key r.id}
            {#if cobrancas.sumiu}<p role="status" class="text-[12.5px] text-warn">A revenda pedida não está ativa. Esta é {r.nome}.</p>{/if}
            {#if !r.por_cliente}
                <div data-modo class={aviso}><span class="h-4 w-4 shrink-0 text-warn"><Icone nome="alerta" /></span>
                    <p class="min-w-0 flex-1 basis-[260px] [overflow-wrap:anywhere]">{#if trocando}As próximas cobranças de <strong class="font-semibold">{r.nome}</strong> passam a somar os clientes marcados abaixo, com boleto automático. As que já saíram não mudam.{:else}<strong class="font-semibold">{r.nome}</strong> não paga por cliente. A cobrança dela usa os preços gerais de Produtos, e o boleto não sai sozinho.{/if}</p>
                    {#if eu.editar}{#if trocando}<button type="button" onclick={() => (trocando = null)} disabled={trocando === 'indo'} class={botao}>Deixar como está</button>{/if}<button type="button" onclick={trocarModo} disabled={trocando === 'indo'} class={botao}>{trocando === 'indo' ? 'Mudando…' : trocando ? 'Confirmar' : 'Cobrar por cliente'}</button>{/if}
                </div>
            {:else}
                {#if !cobrancas.dados.configurado}<div class={aviso}><span class="h-4 w-4 shrink-0 text-warn"><Icone nome="alerta" /></span><p class="min-w-0 flex-1">O Mercado Pago não está ligado neste servidor: nenhum boleto sai daqui.</p></div>{/if}
                {#if r.falta.length}
                    <div data-falta class={aviso}><span class="h-4 w-4 shrink-0 text-warn"><Icone nome="alerta" /></span>
                        <p class="min-w-0 flex-1 basis-[260px]">O boleto não sai enquanto faltar {lista(r.falta.map((f) => FALTAS[f]))}.</p>
                        {#if eu.editar}<button type="button" onclick={preencher} class={botao}>Preencher</button>{/if}
                    </div>
                {/if}
            {/if}

            <div class="grid overflow-hidden rounded-panel border border-line bg-subtle" style={largura >= 760 ? 'grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr)' : undefined}>
                <section aria-label="Próximo boleto" class="min-w-0 px-4 py-3.5 {largura >= 760 ? 'border-r' : 'border-b'} border-line">
                    <h2 class="text-[12.5px] text-ink-mute">{r.por_cliente ? 'Próximo boleto' : 'Quanto daria por cliente'}{r.proximo ? `, de ${mesFalado(r.proximo.competencia)}` : ''}</h2>
                    <p data-proximo class="mt-1.5 font-display tabular text-[34px] max-md:text-[28px] font-semibold leading-none tracking-[-0.025em] [overflow-wrap:anywhere]">{r.proximo?.total ? reais(r.proximo.total) : '—'}</p>
                    {#if r.proximo && r.por_cliente}<p class="mt-2 text-[12.5px] leading-[1.45] text-ink-dim">Fecha em {diaEMes(somarDias(r.proximo.sai_em, -1))}, sai na manhã seguinte e vence em {diaInteiro(r.proximo.vencimento)}.</p>{/if}
                    {#if contados.length}
                        <dl class="mt-3 flex flex-col gap-1.5 text-[13px]">
                            {#each contados as p (p.sistema)}
                                <div class="flex items-baseline gap-3"><dt class="min-w-0 flex-1 [overflow-wrap:anywhere]">{p.nome} <span class="tabular text-ink-mute">{p.preco === null ? plural(p.quantos, 'cliente', 'clientes') : `${p.quantos} × ${reais(p.preco)}`}</span></dt>
                                    <dd class="shrink-0 tabular font-medium">{p.fechado ? 'já cobrado' : p.preco === null && !p.outro_preco ? 'sem preço' : reais(p.valor)}</dd></div>
                            {/each}
                        </dl>
                        {#if semPreco.length}<p class="mt-2.5 text-[12.5px] leading-[1.45] text-warn">{lista(semPreco.map((p) => p.nome))} {semPreco.length === 1 ? 'fica' : 'ficam'} fora da conta até ter preço.</p>{/if}
                    {:else}<p class="mt-3 text-[13px] text-ink-mute">Nenhum cliente a cobrar.</p>{/if}
                </section>
                <section aria-label="Em aberto" class="min-w-0 px-4 py-3.5">
                    <h2 class="text-[12.5px] text-ink-mute">Falta receber</h2>
                    <p data-aberto class="mt-1.5 font-display tabular text-[25px] max-md:text-[22px] font-semibold leading-[1.1] tracking-[-0.02em] [overflow-wrap:anywhere]">{reais(somaDe(cobrancas.abertas))}</p>
                    {#if cobrancas.abertas.length}
                        <dl class="mt-3 flex flex-col gap-1.5 text-[13px]">
                            {#if vivas.length}<div class="flex items-baseline gap-3"><dt class="min-w-0 flex-1">Com boleto a pagar{vivas.length === 1 ? ` · ${quandoVence(vivas[0]!.vencimento, cobrancas.hoje)}` : ''}</dt><dd class="shrink-0 tabular font-medium">{reais(somaDe(vivas))}</dd></div>{/if}
                            {#if cobrancas.perdidas.length}<div data-perdidas class="flex items-baseline gap-3 text-warn"><dt class="min-w-0 flex-1">{plural(cobrancas.perdidas.length, 'cobrança', 'cobranças')} sem boleto válido</dt><dd class="shrink-0 tabular font-medium">{reais(somaDe(cobrancas.perdidas))}</dd></div>{/if}
                            {#if outrasVencidas}<div class="flex items-baseline gap-3 text-ink-dim"><dt class="min-w-0 flex-1">Já vencido</dt><dd class="shrink-0 tabular font-medium">{reais(somaDe(vencidas))}</dd></div>{/if}
                        </dl>
                        {#if cobrancas.perdidas.some((c) => c.emitir) && eu.emitir}<p class="mt-2.5 text-[12.5px] leading-[1.45] text-ink-mute">Sem boleto válido a revenda não tem como pagar. Emita outro na lista abaixo.</p>{/if}
                    {:else}<p class="mt-2 text-[13px] text-ink-mute">Nada em aberto.</p>{/if}
                </section>
            </div>

            <Lista {r} />

            <section aria-label="Clientes e preços" class="min-w-0 overflow-hidden rounded-panel border border-line bg-subtle">
                <header class="px-4 py-3"><h2 class="text-[14px] font-semibold">Clientes e preços</h2><p class="mt-0.5 text-[12.5px] text-ink-mute">Desmarque quem não entra na conta, como teste ou cortesia. O cliente continua usando.</p></header>
                {#if r.produtos.length}<div class="divide-y divide-[color:var(--rule)] border-t border-line">{#each r.produtos as p (p.sistema)}<Produto {r} {p} />{/each}</div>
                {:else}<p class="border-t border-line px-4 py-4 text-[13px] text-ink-mute">Esta revenda não tem cliente ativo usando os produtos.</p>{/if}
            </section>

            <Dados {r} />
            {#if r.por_cliente && eu.editar}
                <div data-modo class="flex flex-wrap items-center gap-x-4 gap-y-2 text-[12.5px] leading-[1.45] text-ink-mute">
                    {#if trocando}<p role="status" class="min-w-0 flex-1 basis-[260px] text-ink-dim">As próximas cobranças voltam aos preços gerais de Produtos, sem boleto. As que já saíram e os boletos delas continuam valendo.</p>
                        <button type="button" onclick={() => (trocando = null)} disabled={trocando === 'indo'} class={botao}>Deixar como está</button>{/if}
                    <button type="button" onclick={trocarModo} disabled={trocando === 'indo'} class={trocando ? `${botao} !border-crit !text-crit` : 'max-md:min-h-11 font-medium underline-offset-4 hover:text-crit hover:underline'}>{trocando === 'indo' ? 'Mudando…' : trocando ? 'Parar de cobrar por cliente' : 'Parar de cobrar esta revenda por cliente'}</button>
                </div>
            {/if}
        {/key}
    </div>
    {#if emitindo}<Emitir {r} c={emitindo} />{/if}
{:else if cobrancas.dados}<div class="flex-1 flex flex-col items-center justify-center gap-2 text-center"><p class="text-[15px] font-medium">Nenhuma revenda ativa</p><p class="text-[13px] text-ink-mute">Cadastre a revenda em Revendas e clientes.</p></div>
{:else if cobrancas.erro}
    <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
        <p class="text-[14px] font-medium">Não consegui abrir a cobrança de revendas.</p>
        <p class="text-[12.5px] text-ink-mute">{cobrancas.erro}</p>
        <button type="button" onclick={() => cobrancas.carregar()} disabled={cobrancas.carregando} class="h-[34px] max-md:h-11 px-4 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-60">Tentar de novo</button>
    </div>
{:else}<p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando…</p>{/if}
