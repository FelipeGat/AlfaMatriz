<script lang="ts">
    import { untrack } from 'svelte';
    import { comoDocumento, comoTelefone, emCentavos, reais } from '../funil/formato';
    import Texto from '../funil/Texto.svelte';
    import Icone from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import { receitas } from '../receitas/estado.svelte';
    import { avisar, frase } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { diaInteiro, plural } from '../texto';
    import { ui } from '../ui.svelte';
    import Cabeca from './Cabeca.svelte';
    import Campo from './Campo.svelte';
    import { comoCep, peloCep } from './consultas';
    import Contatos from './Contatos.svelte';
    import Dado from './Dado.svelte';
    import { carteira, emUso, pagamentoDe } from './estado.svelte';
    import Licenca from './Licenca.svelte';
    import Quadro from './Quadro.svelte';
    import Secao from './Secao.svelte';
    import type { Ficha } from './tipos';

    let { id }: { id: number } = $props();
    let c = $derived(carteira.cliente);
    let edita = $derived(quadro.eu.clientes.editar);
    let ficha = $state.raw<Ficha | null>(null);
    let erro = $state('');
    let tentativa = $state(0);
    // Lê de novo quando a carteira muda: com o painel aberto, o que o outro escreveu também chega.
    $effect(() => {
        void tentativa;
        if (!carteira.dados?.marca || !c) return;
        const desistir = new AbortController();
        carteira.ficha(untrack(() => id), desistir.signal).then((f) => { ficha = f; erro = ''; }).catch((e) => { if (!desistir.signal.aborted) erro = frase(e); });
        return () => desistir.abort();
    });

    const fechar = () => carteira.abrirCliente(null);
    const salvar = (dados: object) => carteira.mandar('PUT', `clientes/${id}`, dados);
    const um = (campo: string) => (v: string | null) => salvar({ [campo]: v });
    async function remover() { if (await carteira.mandar('DELETE', `clientes/${id}`)) fechar(); }

    let usa = $derived(c ? emUso(c) : []);
    let deixou = $derived(c ? c.sistemas.filter((u) => !usa.includes(u)) : []);
    let faltam = $derived([...quadro.sistemas.values()].filter((s) => carteira.produto(s.id) && !usa.some((u) => u.sistema === s.id)));
    // A revenda desativada ou removida continua na lista deste cliente, senão o campo mostraria outra.
    let revendas = $derived.by(() => {
        const l = carteira.dados!.escolhiveis.map((r) => [String(r.id), r.nome] as const);
        return c?.revenda && c.revenda_nome && !l.some((r) => r[0] === String(c.revenda)) ? [...l, [String(c.revenda), c.revenda_nome] as const] : l;
    });
    let cobrancas = $derived(quadro.eu.receitas.ler);
    function verCobrancas() {
        receitas.ir({ cliente: String(id) });
        ui.tela = 'receitas';
    }

    // Contrato pede valor e dia juntos: enquanto faltam, a escolha fica só na tela.
    let virando = $state<{ valor: string; dia: string } | null>(null);
    let valorNovo = $derived(emCentavos(virando?.valor ?? ''));
    let diaNovo = $derived(Number(virando?.dia));
    let podeVirar = $derived(!!valorNovo && diaNovo >= 1 && diaNovo <= 28);
    async function virarContrato(e: SubmitEvent) {
        e.preventDefault();
        if (podeVirar && await salvar({ contrato: true, valor: valorNovo, vence_dia: diaNovo })) virando = null;
    }
    async function mudarCobranca(v: string | null) {
        if (v === 'contrato') { virando = { valor: '', dia: '' }; return false; }
        virando = null;
        return salvar({ contrato: false });
    }
    async function mudarValor(v: string | null) {
        const n = emCentavos(v ?? '');
        if (n) return salvar({ valor: n });
        avisar(n === undefined ? 'Escreva o valor assim: 199 ou 199,90.' : 'Contrato precisa de valor. Sem valor fixo, escolha Avulso.', true);
        return false;
    }
    /** O CEP novo traz a rua junto; o que não vier de lá fica como está. */
    async function mudarCep(v: string | null) {
        const achou = v ? await peloCep(v) : null;
        return salvar({ cep: v, ...achou });
    }
    let nomeDoTopo = $derived(c?.pessoa_fisica ? 'nome' : c?.fantasia ? 'fantasia' : 'razao_social');
    const DIAS = Array.from({ length: 28 }, (_, i) => [String(i + 1), `Todo dia ${i + 1}`] as const);
    const item = 'flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink';
    const mini = 'block h-9 max-md:h-11 w-full px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px]';
</script>

{#snippet itens()}
    {#if cobrancas}<button type="button" onclick={verCobrancas} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome="documento" peso={1.7} /></span>Ver as cobranças</button>{/if}
    {#if edita}<button type="button" onclick={() => salvar({ ativo: !c!.ativo })} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome={c!.ativo ? 'arquivo' : 'voltou'} peso={1.7} /></span>{c!.ativo ? 'Marcar como inativo' : 'Marcar como ativo'}</button>{/if}
{/snippet}

<Modal {fechar} rotulo={c ? `Cliente ${c.nome}` : 'Cliente'} lado largura={680}>
    <Cabeca titulo={c && ficha?.desde ? `Cliente desde ${diaInteiro(ficha.desde)}` : 'Cliente'} {fechar} remover={c && quadro.eu.clientes.excluir ? remover : undefined} oQue="cliente"
            avisoDeRemover="O cliente sai da lista. As cobranças já emitidas para ele continuam no financeiro." itens={c && (cobrancas || edita) ? itens : undefined} />
    <div data-corpo-do-cliente class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6">
        {#if !c}<p role="status" class="text-[13.5px] text-ink-dim">Este cliente não existe mais.</p>
        {:else}
            {const pagamento = $derived(pagamentoDe(c))}
            <div>
                <Texto valor={c.nome} salvar={um(nomeDoTopo)} rotulo="Nome" maximo={255} linha {edita} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                <p class="mt-1 text-[13px] text-ink-mute [overflow-wrap:anywhere]">{c.documento ? comoDocumento(c.documento) : 'Sem documento'}{#if c.cidade}&nbsp;· {c.cidade}{c.uf ? `/${c.uf}` : ''}{/if}</p>
                <p class="mt-2 flex flex-wrap gap-1.5"><Selo cor={c.ativo ? 'good' : null}>{c.ativo ? 'Ativo' : 'Inativo'}</Selo>{#if c.pagamento !== 'sem_cobranca'}<Selo cor={pagamento.cor}>{c.pagamento === 'atrasado' ? pagamento.rotulo : 'Pagamento em dia'}</Selo>{/if}{#if !c.revenda_nome}<Selo cor="warn">Sem revenda</Selo>{/if}</p>
            </div>

            <Secao titulo="Sistemas e licenças">
                {#snippet ao_lado()}
                    {#if edita && faltam.length}
                        <span class="relative inline-flex h-[28px] max-md:h-11 items-center gap-1.5 rounded-control px-2 text-[12.5px] font-medium text-brand-text transition hover:bg-chip focus-within:ring-1 focus-within:ring-brand"><span class="h-3 w-3"><Icone nome="mais" peso={2.2} /></span>Registrar sistema
                            <select value="" aria-label="Registrar sistema" onchange={(e) => { const s = Number(e.currentTarget.value); e.currentTarget.value = ''; if (s) carteira.mandar('PUT', `clientes/${id}/sistemas/${s}`, { usa: true }); }} class="absolute inset-0 h-full w-full cursor-pointer opacity-0">
                                <option value="">Escolher</option>{#each faltam as s (s.id)}<option value={String(s.id)}>{s.nome}</option>{/each}</select></span>
                    {/if}
                {/snippet}
                {#if usa.length}<ul class="rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)]">{#each usa as uso (uso.sistema)}<Licenca cliente={c} {uso} />{/each}</ul>
                {:else}<p class="rounded-lg border border-dashed border-line px-3.5 py-4 text-[13px] text-ink-mute">Nenhum sistema registrado para este cliente.</p>{/if}
                {#if deixou.length}<ul class="mt-2.5 flex flex-col gap-1.5 text-[12.5px] text-ink-mute">{#each deixou as u (u.sistema)}<li class="flex items-center gap-2"><Marca sistema={quadro.sistema(u.sistema)} />{quadro.sistema(u.sistema)?.nome}: {u.saiu ? `deixou de usar em ${diaInteiro(u.saiu)}` : 'não usa mais'}</li>{/each}</ul>{/if}
            </Secao>

            <Secao titulo="Cobrança">
                <Quadro>
                    <Campo rotulo="Como paga" valor={c.contrato ? 'contrato' : 'avulso'} opcoes={[['avulso', 'Avulso'], ['contrato', 'Contrato mensal']]} salvar={mudarCobranca} {edita} casas={ficha ? undefined : 'col-span-6'} />
                    {#if ficha}<Campo rotulo="Recebe por" valor={ficha.boleto ? 'boleto' : 'faturado'} opcoes={[['faturado', 'Faturado'], ['boleto', 'Boleto']]} salvar={(v) => salvar({ boleto: v === 'boleto' })} {edita} />{/if}
                    {#if c.contrato}
                        <Campo rotulo="Valor mensal" valor={c.valor === null ? null : reais(c.valor)} salvar={mudarValor} {edita} maximo={20} />
                        <Campo rotulo="Vencimento" valor={c.vence_dia === null ? null : String(c.vence_dia)} opcoes={DIAS} salvar={(v) => salvar({ vence_dia: Number(v) })} {edita} />
                    {/if}
                    {#if ficha}<Campo rotulo="Nota fiscal" valor={ficha.nota_fiscal ? 'sim' : 'nao'} opcoes={[['sim', 'Emite'], ['nao', 'Não emite']]} salvar={(v) => salvar({ nota_fiscal: v === 'sim' })} {edita} />
                    <Dado rotulo="Em aberto" vazio={!ficha.em_aberto}>
                        {#if ficha.em_aberto}<span class="min-w-0 truncate">{reais(ficha.valor_em_aberto)} em {plural(ficha.em_aberto, 'cobrança', 'cobranças')}</span>{:else}{ficha.cobrancas ? 'Nada' : 'Nenhuma cobrança'}{/if}
                        {#if cobrancas && ficha.cobrancas}<button type="button" onclick={verCobrancas} class="shrink-0 text-[12.5px] font-medium text-brand-text hover:underline max-md:py-3">Ver</button>{/if}
                    </Dado>{/if}
                </Quadro>
                {#if virando}
                    <form onsubmit={virarContrato} class="mt-2 rounded-lg border border-line bg-canvas p-3 grid grid-cols-2 gap-3">
                        <label class="text-[12px] font-medium text-ink-dim">Valor mensal, em reais<input type="text" inputmode="decimal" bind:value={virando.valor} autocomplete="off" {@attach (el) => el.focus()} class="mt-[5px] {mini} tabular"></label>
                        <label class="text-[12px] font-medium text-ink-dim">Dia do vencimento, de 1 a 28<input type="number" min="1" max="28" bind:value={virando.dia} class="mt-[5px] {mini} tabular"></label>
                        <div class="col-span-2 flex justify-end gap-2">
                            <button type="button" onclick={() => (virando = null)} class="h-[34px] max-md:h-11 px-3.5 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim hover:text-ink">Cancelar</button>
                            <button type="submit" disabled={!podeVirar} class="h-[34px] max-md:h-11 px-3.5 rounded-control bg-brand text-on-brand text-[12.5px] font-semibold hover:bg-brand-bright disabled:opacity-45">Passar para contrato</button></div>
                    </form>
                {/if}
            </Secao>

            {#if erro}<p role="alert" class="text-[13px] text-ink-dim">{erro} <button type="button" onclick={() => tentativa++} class="ml-1 font-semibold text-brand-text hover:underline">Tentar de novo</button></p>
            {:else if !ficha}<p role="status" class="text-[13px] text-ink-mute">Carregando o cadastro…</p>{/if}
            {#if ficha}
                <Contatos titulo="E-mails" lista={ficha.emails} campo="email" nome="E-mail" exemplo="nome@empresa.com" arrumar={(t) => t.trim()} tipo="email" maximo={255} {edita} salvar={(emails) => salvar({ emails })} />
                <Contatos titulo="Telefones" lista={ficha.telefones} campo="telefone" nome="Telefone" exemplo="Com DDD" arrumar={comoTelefone} tipo="tel" maximo={30} {edita} salvar={(telefones) => salvar({ telefones })} />
                <Secao titulo="Cadastro">
                    <Quadro>
                        {#if !c.pessoa_fisica}
                            <Campo rotulo="Razão social" valor={c.razao_social} salvar={um('razao_social')} {edita} />
                            <Campo rotulo="Nome fantasia" valor={c.fantasia} salvar={um('fantasia')} {edita} exemplo="Como é conhecida" />
                        {/if}
                        <Campo rotulo={c.pessoa_fisica ? 'CPF' : 'CNPJ'} valor={c.documento} mostrar={comoDocumento} salvar={um('documento')} {edita} exemplo="Só os números" maximo={20} />
                        <Campo rotulo="Pessoa" valor={c.pessoa_fisica ? 'pf' : 'pj'} opcoes={[['pj', 'Jurídica'], ['pf', 'Física']]} salvar={(v) => salvar({ pessoa_fisica: v === 'pf' })} {edita} />
                        <Campo rotulo="Inscrição estadual" valor={ficha.inscricao_estadual} salvar={um('inscricao_estadual')} {edita} maximo={30} exemplo="Se tiver" />
                        <Campo rotulo="Inscrição municipal" valor={ficha.inscricao_municipal} salvar={um('inscricao_municipal')} {edita} maximo={30} exemplo="Se tiver" />
                        <Campo rotulo="Revenda" valor={c.revenda_nome ? String(c.revenda) : ''} falado="Sem revenda" opcoes={c.revenda_nome ? revendas : [['', 'Escolher'], ...revendas]} salvar={async (v) => !!v && salvar({ revenda: Number(v) })} {edita} />
                        <Campo rotulo="Cliente desde" valor={ficha.desde} mostrar={diaInteiro} tipo="date" salvar={um('desde')} {edita} />
                    </Quadro>
                </Secao>
                <Secao titulo="Endereço">
                    <Quadro>
                        <Campo rotulo="CEP" valor={ficha.cep} arrumar={comoCep} salvar={mudarCep} {edita} maximo={10} exemplo="Preenche o resto" casas="col-span-6 sm:col-span-2" />
                        <Campo rotulo="Logradouro" valor={ficha.logradouro} salvar={um('logradouro')} {edita} exemplo="Rua, avenida" casas="col-span-6 sm:col-span-4" />
                        <Campo rotulo="Número" valor={ficha.numero} salvar={um('numero')} {edita} maximo={20} exemplo="Nº" casas="col-span-3 sm:col-span-2" />
                        <Campo rotulo="Complemento" valor={ficha.complemento} salvar={um('complemento')} {edita} maximo={100} exemplo="Sala, bloco" casas="col-span-3 sm:col-span-2" />
                        <Campo rotulo="Bairro" valor={ficha.bairro} salvar={um('bairro')} {edita} maximo={100} exemplo="Bairro" casas="col-span-6 sm:col-span-2" />
                        <Campo rotulo="Cidade" valor={c.cidade} salvar={um('cidade')} {edita} maximo={100} exemplo="Cidade" casas="col-span-4" />
                        <Campo rotulo="UF" valor={c.uf} arrumar={(t) => t.trim().toUpperCase()} salvar={um('uf')} {edita} maximo={2} exemplo="UF" casas="col-span-2" />
                    </Quadro>
                </Secao>
                {#if ficha.modulos.length}
                    <Secao titulo="Módulos contratados" nota="Quem contrata e cancela é o painel de cada sistema. Aqui é só para conferir.">
                        <ul class="rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)] text-[13px]">
                            {#each ficha.modulos as m, i (i)}
                                <li class="flex items-center gap-2.5 px-3.5 py-2.5"><Marca sistema={quadro.sistema(m.sistema)} /><span class="min-w-0 font-medium [overflow-wrap:anywhere]">{m.nome}</span><Selo cor={m.estado === 'ativo' ? 'good' : null}>{m.estado === 'ativo' ? 'Ativo' : m.estado === 'cancelado' ? 'Cancelado' : m.estado}</Selo>
                                    <span class="ml-auto shrink-0 text-right tabular text-ink-mute">{m.valor === null ? '' : reais(m.valor)}{m.fim ? ` até ${diaInteiro(m.fim)}` : ''}</span></li>
                            {/each}
                        </ul>
                    </Secao>
                {/if}
                <Secao titulo="Observações">
                    <div class="rounded-lg border border-line bg-panel px-3.5 py-2"><Texto valor={ficha.observacoes} salvar={um('observacoes')} rotulo="Observações" convite="Escreva o que ajuda a atender este cliente…" maximo={10000} {edita} classe="text-[13.5px] max-md:text-[16px] leading-[1.6] text-ink-dim" /></div>
                </Secao>
            {/if}
        {/if}
    </div>
</Modal>
