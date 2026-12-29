<script lang="ts">
    import { untrack } from 'svelte';
    import Cabeca from '../carteira/Cabeca.svelte';
    import Campo from '../carteira/Campo.svelte';
    import Quadro from '../carteira/Quadro.svelte';
    import Secao from '../carteira/Secao.svelte';
    import { comoDocumento, emCentavos, reais } from '../funil/formato';
    import Texto from '../funil/Texto.svelte';
    import Icone from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import { avisar, frase } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { data, dataEHora, diaInteiro, plural } from '../texto';
    import Anexos from './Anexos.svelte';
    import { boletoDe, boletoPerdido, boletoVivo, deQuem, mesCurto, opcoesDe, quandoVence, recebido, receitas, TIPOS } from './estado.svelte';
    import type { Evento, Ficha, Listas } from './tipos';

    let { id }: { id: number } = $props();
    let f = $state.raw<Ficha | null>(null);
    let erro = $state('');
    let listas = $state.raw<Listas | null>(null);
    let eu = $derived(quadro.eu.receitas);
    // Lê de novo quando algo muda: com o painel aberto, o que o outro escreveu também chega.
    $effect(() => {
        void receitas.dados;
        const desistir = new AbortController();
        receitas.ficha(untrack(() => id), desistir.signal).then((v) => { f = v; erro = ''; }, (e) => { if (!desistir.signal.aborted) { erro = frase(e); f = null; } });
        return () => desistir.abort();
    });
    $effect(() => { if (eu.editar) receitas.listas().then((l) => (listas = l), () => {}); });

    let r = $derived(f?.receita);
    let b = $derived(r && boletoDe(r));
    let atrasada = $derived(r?.status === 'pendente' && r.vencimento < receitas.hoje);
    let edita = $derived(eu.editar);
    /** O que já está no Caixa só muda depois de desfazer. */
    let solto = $derived(edita && r?.status !== 'pago');
    /** O boleto ainda pode ser pago, ou já foi e falta a baixa: cancelar ou remover perderia o dinheiro de vista. */
    let preso = $derived(!!r?.boleto && r.status === 'pendente' && !boletoPerdido(r));
    const fechar = () => receitas.abrir(null);
    const salvar = (corpo: object) => receitas.mandar('PUT', String(id), corpo);
    const numero = (chave: string) => (v: string | null) => salvar({ [chave]: Number(v) || null });
    async function mudarValor(v: string | null) {
        const n = emCentavos(v ?? '');
        if (n) return salvar({ valor: n });
        avisar('Escreva o valor assim: 199 ou 199,90.', true);
        return false;
    }
    /** "12/2026" e "2026-12" valem; o resto o servidor recusa com a frase dele. */
    const comoMes = (t: string) => t.trim().replace(/^(\d{1,2})[/-](\d{4})$/, (_, m, a) => `${a}-${m.padStart(2, '0')}`);
    async function mudarVencimento(v: string | null) { return v ? salvar({ vencimento: v }) : false; }

    let desfazendo = $state<'pergunta' | 'indo' | null>(null);
    async function desfazer() {
        if (!desfazendo) return void (desfazendo = 'pergunta');
        if (desfazendo === 'indo') return;
        desfazendo = 'indo';
        await receitas.mandar('POST', `${id}/desfazer`);
        desfazendo = null;
    }
    async function remover() { if (await receitas.mandar('DELETE', String(id))) fechar(); }
    function outraIgual() {
        const x = r!;
        fechar();
        receitas.criando = { descricao: x.descricao, tipo: x.tipo, valor: x.valor, competencia: x.competencia, conta: x.conta, sistema: x.sistema, revenda: x.revenda?.id, cliente: x.cliente?.id, forma: x.boleto ? null : x.forma };
    }
    async function copiar() {
        try {
            await navigator.clipboard.writeText(f!.linha_digitavel!);
            avisar('Número do boleto copiado.');
        } catch { avisar('Não consegui copiar. Selecione o número e copie.', true); }
    }
    // A conta, a revenda ou o cliente que saiu da lista continua nesta receita, senão o campo mostraria outro.
    const comEste = (l: { id: number; nome: string }[], este: { id: number; nome: string } | null | undefined) => (este && !l.some((x) => x.id === este.id) ? [...l, este] : l);
    let contas = $derived(opcoesDe(comEste(receitas.ativas, receitas.conta(r?.conta ?? null)), 'Escolher na baixa'));
    let sistemas = $derived(listas?.sistemas ?? []);

    const VERBOS: Record<string, string> = { criou: 'lançou esta receita', alterou: 'mudou', excluiu: 'removeu', baixou: 'baixou o arquivo' };
    const feito = (e: Evento) => (e.arquivo ? `${VERBOS.baixou} ${e.arquivo}` : VERBOS[e.acao] ?? e.acao);
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition inline-flex items-center justify-center gap-1.5';
    const fino = `${botao} border border-btn-line text-ink-dim hover:border-brand hover:text-brand`;
    const item = 'flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink';
    const link = 'font-medium text-brand-text underline-offset-4 hover:underline';
</script>

{#snippet itens()}
    {#if eu.incluir}<button type="button" onclick={outraIgual} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome="mais" peso={1.7} /></span>Lançar outra igual</button>{/if}
    {#if solto && !preso}<button type="button" onclick={() => receitas.mandar('POST', `${id}/${r!.status === 'cancelado' ? 'reabrir' : 'cancelar'}`)} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome={r!.status === 'cancelado' ? 'voltou' : 'arquivo'} peso={1.7} /></span>{r!.status === 'cancelado' ? 'Reabrir' : 'Cancelar receita'}</button>{/if}
{/snippet}

<Modal {fechar} rotulo={r ? `Receita: ${r.descricao}` : 'Receita'} lado largura={640}>
    <Cabeca titulo={r ? `${TIPOS[r.tipo]}${f?.criada_em ? ` · lançada em ${data(f.criada_em)}` : ''}` : 'Receita'} {fechar} remover={r && eu.excluir && r.status !== 'pago' && !preso ? remover : undefined} oQue="receita"
            avisoDeRemover="Some de vez, com os anexos.{r?.tipo === 'locacao_sistema' ? ' O Faturamento não gera outra neste mês.' : ''}" itens={r && (eu.incluir || (solto && !preso)) ? itens : undefined} />
    <div data-corpo-da-receita class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6 [&>*]:shrink-0">
        {#if r && f}
            <div>
                <Texto valor={r.descricao} salvar={(v) => salvar({ descricao: v })} rotulo="Do que é" maximo={255} linha {edita} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                <p class="mt-1 text-[13px] text-ink-mute [overflow-wrap:anywhere]">{deQuem(r)}{r.documento ? ` · ${comoDocumento(r.documento)}` : ''}</p>
                <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-3 rounded-lg border border-line bg-panel px-3.5 py-3">
                    <div class="min-w-0 flex-1 basis-[200px]">
                        <p class="font-display tabular text-[26px] font-semibold leading-none tracking-[-0.02em] [overflow-wrap:anywhere] {r.status === 'cancelado' ? 'text-ink-mute line-through' : ''}">{reais(r.status === 'pago' ? recebido(r) : r.valor)}</p>
                        <p class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-[12.5px] text-ink-dim">
                            {#if r.status === 'pago'}<Selo cor="good">Recebida</Selo>{r.pago_em ? `em ${diaInteiro(r.pago_em)}` : ''}{recebido(r) !== r.valor ? `, de ${reais(r.valor)}` : ''}
                            {:else if r.status === 'cancelado'}<Selo>Cancelada</Selo>
                            {:else}<Selo cor={atrasada ? 'crit' : 'brand-text'}>{atrasada ? 'Em atraso' : 'Em aberto'}</Selo>{atrasada ? `venceu ${quandoVence(r.vencimento, receitas.hoje)}` : quandoVence(r.vencimento, receitas.hoje)}{/if}</p>
                    </div>
                    {#if edita}
                        {#if r.status === 'pendente'}<button type="button" onclick={() => (receitas.recebendo = [r!])} class="{botao} max-sm:w-full bg-brand text-on-brand hover:bg-brand-bright">Dar baixa</button>
                        {:else if r.status === 'cancelado'}<button type="button" onclick={() => receitas.mandar('POST', `${id}/reabrir`)} class="{fino} max-sm:w-full">Reabrir</button>
                        {:else if r.boleto?.status !== 'approved'}<button type="button" onclick={desfazer} disabled={desfazendo === 'indo'} class="{desfazendo ? `${botao} border border-crit text-crit hover:bg-crit-tint` : fino} max-sm:w-full">{desfazendo === 'indo' ? 'Desfazendo…' : desfazendo ? 'Confirmar' : 'Desfazer recebimento'}</button>{/if}
                    {/if}
                    {#if desfazendo}<p role="status" class="basis-full text-[12.5px] leading-[1.45] text-ink-dim">A entrada sai do Caixa, o saldo da conta é refeito, e a receita volta a ficar em aberto. <button type="button" onclick={() => (desfazendo = null)} class={link}>Deixar como está</button></p>{/if}
                </div>
                {#if r.status === 'pago' && edita}<p class="mt-2 text-[12.5px] leading-[1.45] text-ink-mute">{r.boleto?.status === 'approved' ? 'Paga pelo boleto do Mercado Pago. O valor e a conta não mudam mais.' : 'Para mudar o valor ou a conta, desfaça o recebimento antes.'}</p>{/if}
            </div>

            <Secao titulo="Dados">
                <Quadro>
                    <Campo rotulo="Valor" valor={(r.valor / 100).toFixed(2).replace('.', ',')} mostrar={(t) => { const n = emCentavos(t); return n ? reais(n) : t; }} salvar={mudarValor} edita={solto} exemplo="199,90" />
                    <Campo rotulo="Vencimento" valor={r.vencimento} mostrar={diaInteiro} tipo="date" salvar={mudarVencimento} {edita} />
                    <Campo rotulo="Conta em que entra" valor={r.conta ? String(r.conta) : null} opcoes={contas} salvar={numero('conta')} edita={solto} />
                    <Campo rotulo="Forma de pagamento" valor={r.forma} salvar={(v) => salvar({ forma: v })} {edita} exemplo="PIX, boleto…" mostrar={(t) => t.charAt(0).toUpperCase() + t.slice(1)} />
                    <Campo rotulo="Cliente" valor={r.cliente ? String(r.cliente.id) : null} falado={r.cliente?.nome} opcoes={opcoesDe(comEste(listas?.clientes ?? [], r.cliente), 'Nenhum')} salvar={numero('cliente')} edita={edita && !!listas} />
                    <Campo rotulo="Revenda" valor={r.revenda ? String(r.revenda.id) : null} falado={r.revenda?.nome} opcoes={opcoesDe(comEste(listas?.revendas ?? [], r.revenda), 'Nenhuma')} salvar={numero('revenda')} edita={edita && !!listas} />
                    <Campo rotulo="Tipo" valor={r.tipo} opcoes={Object.entries(TIPOS)} salvar={(v) => salvar({ tipo: v })} {edita} casas="col-span-6 sm:col-span-2" />
                    <Campo rotulo="Mês de referência" valor={r.competencia} mostrar={mesCurto} arrumar={comoMes} salvar={(v) => salvar({ competencia: v })} {edita} exemplo="12/2026" maximo={7} casas="col-span-3 sm:col-span-2" />
                    <Campo rotulo="Produto" valor={r.sistema ? String(r.sistema) : null} falado={r.sistema ? quadro.sistema(r.sistema)?.nome : undefined} opcoes={opcoesDe(comEste(sistemas, r.sistema ? quadro.sistema(r.sistema) : null), 'Nenhum')} salvar={numero('sistema')} edita={edita && !!listas} casas="col-span-3 sm:col-span-2" />
                </Quadro>
                {#if boletoVivo(r) && edita}<p class="mt-2 text-[12.5px] leading-[1.45] text-warn">O boleto já saiu com o valor e o vencimento de quando foi emitido. Mudar aqui não muda o boleto. Enquanto ele puder ser pago, a receita não pode ser cancelada nem removida: cancele antes o boleto no Mercado Pago.</p>{/if}
            </Secao>

            {#if b || f.boleto_erro || (f.boleto_automatico && r.status === 'pendente')}
                <Secao titulo="Boleto do Mercado Pago">
                    <div class="rounded-lg border border-line bg-panel px-3.5 py-3 text-[13px] leading-[1.45]">
                        {#if b}
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2"><Selo cor={b.cor}>{b.nome}</Selo>
                                <span class="min-w-0 text-[12.5px] text-ink-mute">{f.boleto_emitido_em ? `emitido em ${data(f.boleto_emitido_em)}` : ''}{f.boleto_conferido_em ? `, conferido em ${dataEHora(f.boleto_conferido_em)}` : ''}</span>
                                {#if r.boleto?.url}<a href={r.boleto.url} target="_blank" rel="noreferrer" class="ml-auto inline-flex items-center gap-1.5 text-[12.5px] max-md:min-h-11 {link}">Abrir o boleto<span class="h-3.5 w-3.5"><Icone nome="abrir-fora" /></span></a>{/if}</div>
                            {#if f.linha_digitavel && boletoVivo(r)}<div class="mt-2.5 flex flex-wrap items-center gap-2"><code class="min-w-0 flex-1 basis-[220px] rounded-control bg-chip px-2.5 py-1.5 tabular text-[12.5px] [overflow-wrap:anywhere]">{f.linha_digitavel}</code><button type="button" onclick={copiar} class={fino}>Copiar número</button></div>{/if}
                            {#if r.status === 'pendente' && r.boleto?.status === 'approved'}<p class="mt-2.5 text-ink-dim">O cliente já pagou. {r.conta ? 'A' : 'Escolha a conta em que entra: a'} baixa sai sozinha em até uma hora.</p>{/if}
                            {#if boletoPerdido(r)}<p class="mt-2.5 text-ink-dim">Este boleto não vale mais, e a mesma receita não emite outro. Para cobrar de novo com boleto, cancele esta e lance outra igual, com vencimento novo.</p>{/if}
                        {:else if !f.boleto_erro}<p class="text-ink-dim">{r.vencimento <= receitas.hoje ? 'O boleto não saiu, e o vencimento já passou. Mude o vencimento para ele sair.' : 'Ainda não saiu. O sistema emite sozinho, às 8h da manhã, quando faltam até 28 dias para o vencimento.'}</p>{/if}
                        {#if f.boleto_erro}<p class="text-crit [overflow-wrap:anywhere] {b ? 'mt-2.5' : ''}">O Mercado Pago recusou: {f.boleto_erro}</p>{/if}
                        {#if eu.boletos && r.status === 'pendente' && !b}<a href="{quadro.casa}/financeiro/cobranca-revendas" class="mt-2 inline-block text-[12.5px] max-md:min-h-11 {link}">Ver em Cobrança de revendas</a>{/if}
                    </div>
                </Secao>
            {/if}

            {#if f.linhas.length}
                <Secao titulo="De que é feito o valor">
                    <ul class="overflow-hidden rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)]">
                        {#each f.linhas as l (l.nome)}
                            <li class="flex items-center gap-3 px-3.5 py-2.5"><Marca sistema={l} /><div class="min-w-0 flex-1"><p class="text-[13.5px] font-medium [overflow-wrap:anywhere]">{l.nome}</p>
                                <p class="text-[12.5px] text-ink-mute">{[l.quantos && plural(l.quantos, 'cliente', 'clientes'), l.valor_modulos && `${reais(l.valor_modulos)} de módulos`].filter(Boolean).join(' · ')}</p></div><span class="shrink-0 tabular text-[13.5px] font-medium">{reais(l.valor)}</span></li>
                        {/each}
                    </ul>
                </Secao>
            {/if}

            <Anexos {id} anexos={f.anexos} />

            {#if f.historico}
                <Secao titulo="Quem mexeu">
                    {#if f.historico.length}
                        <ol class="ml-[5px] flex flex-col gap-4 border-l border-line">
                            {#each f.historico as e, i (i)}
                                <li class="relative pl-4"><span aria-hidden="true" class="absolute -left-[5px] top-[5px] h-[9px] w-[9px] rounded-full" style="background: rgb(var(--{e.acao === 'criou' ? 'good' : 'ink-mute'}))"></span>
                                    <p class="text-[13px] leading-[1.45] [overflow-wrap:anywhere]"><span class="font-medium">{e.por}</span> {feito(e)} <span class="whitespace-nowrap text-[12.5px] text-ink-mute tabular">{diaInteiro(e.em)} às {e.em.slice(11, 16)}</span></p>
                                    {#if e.acao === 'alterou' && e.mudou.length}
                                        <dl class="mt-1 grid gap-x-3 gap-y-0.5 text-[12.5px]" style="grid-template-columns: minmax(96px, auto) 1fr">
                                            {#each e.mudou as m, k (k)}<dt class="text-ink-mute">{m.campo}</dt><dd class="min-w-0 [overflow-wrap:anywhere]"><span class="text-ink-mute line-through">{m.de ?? 'vazio'}</span> <span aria-hidden="true" class="text-ink-faint">→</span> {m.para ?? 'vazio'}</dd>{/each}
                                        </dl>
                                    {/if}</li>
                            {/each}
                        </ol>
                        {#if f.mais_historico}<a href="{quadro.casa}/auditoria?busca={encodeURIComponent(r.descricao)}" class="mt-3 inline-block text-[13px] {link}">Ver tudo na Auditoria</a>{/if}
                    {:else}<p class="text-[13px] text-ink-mute">Nada registrado sobre esta receita ainda.</p>{/if}
                </Secao>
            {/if}
        {:else}<p role="status" class="text-[13.5px] text-ink-dim">{erro || 'Carregando…'}</p>{/if}
    </div>
</Modal>
