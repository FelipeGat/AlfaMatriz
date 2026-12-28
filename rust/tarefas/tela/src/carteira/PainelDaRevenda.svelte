<script lang="ts">
    import { slide } from 'svelte/transition';
    import { comoDocumento, comoTelefone, reais, whatsapp } from '../funil/formato';
    import Texto from '../funil/Texto.svelte';
    import Icone from '../Icone.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { diaInteiro, plural } from '../texto';
    import Administrador, { semAdmin } from './Administrador.svelte';
    import Cabeca from './Cabeca.svelte';
    import Campo from './Campo.svelte';
    import { carteira } from './estado.svelte';
    import Quadro from './Quadro.svelte';
    import Secao from './Secao.svelte';
    import Variacao from './Variacao.svelte';

    let { id }: { id: number } = $props();
    let r = $derived(carteira.revenda);
    let edita = $derived(quadro.eu.revendas.editar);
    let dela = $derived(carteira.dados!.clientes.filter((c) => c.revenda === id));
    let provisionador = $derived(carteira.dados!.provisionador);
    let zap = $derived(r?.telefone && whatsapp(r.telefone));
    const CABEM = 8;

    const fechar = () => carteira.abrirRevenda(null);
    const salvar = (dados: object) => carteira.mandar('PUT', `revendas/${id}`, dados);
    const um = (campo: string) => (v: string | null) => salvar({ [campo]: v });
    async function remover() { if (await carteira.mandar('DELETE', `revendas/${id}`)) fechar(); }

    let dando = $state(false);
    let indo = $state(false);
    let admin = $state(semAdmin());
    async function provisionar(e: SubmitEvent) {
        e.preventDefault();
        if (indo) return;
        indo = true;
        if (await carteira.mandar('POST', `revendas/${id}/provisionar`, admin)) { dando = false; admin = semAdmin(); }
        indo = false;
    }
    const item = 'flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink';
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

{#snippet itens()}<button type="button" onclick={() => salvar({ ativo: !r!.ativo })} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome={r!.ativo ? 'arquivo' : 'voltou'} peso={1.7} /></span>{r!.ativo ? 'Marcar como inativa' : 'Marcar como ativa'}</button>{/snippet}

<Modal {fechar} rotulo={r ? `Revenda ${r.nome}` : 'Revenda'} lado largura={600} fechaFora={!dando}>
    <Cabeca titulo={r?.desde ? `Revenda desde ${diaInteiro(r.desde)}` : 'Revenda'} {fechar} remover={r && quadro.eu.revendas.excluir ? remover : undefined} oQue="revenda"
            avisoDeRemover="A revenda sai da lista e deixa de aparecer no faturamento. Os clientes dela continuam cadastrados." itens={r && edita ? itens : undefined} />
    <div data-corpo-da-revenda class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6">
        {#if !r}<p role="status" class="text-[13.5px] text-ink-dim">Esta revenda não existe mais.</p>
        {:else}
            <div>
                <Texto valor={r.nome} salvar={um('nome')} rotulo="Nome" maximo={255} linha {edita} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                <p class="mt-2 flex flex-wrap gap-1.5"><Selo cor={r.ativo ? 'good' : null}>{r.ativo ? 'Ativa' : 'Inativa'}</Selo>{#if r.em_atraso}<Selo cor="crit">{plural(r.em_atraso, 'cobrança atrasada', 'cobranças atrasadas')}</Selo>{/if}</p>
            </div>
            <dl class="grid grid-cols-2 rounded-lg border border-line bg-panel divide-x divide-[color:var(--rule)] [&_dt]:text-[12px] [&_dt]:text-ink-mute">
                <div class="px-3.5 py-3"><dt>Clientes ativos</dt><dd class="mt-1 font-display tabular text-[20px] font-semibold leading-none">{r.clientes}</dd>{#if r.inativos}<dd class="mt-1.5 text-[12px] text-ink-mute">{plural(r.inativos, 'inativo', 'inativos')}</dd>{/if}</div>
                <div class="min-w-0 px-3.5 py-3"><dt>Receita do mês</dt><dd class="mt-1 font-display tabular text-[20px] font-semibold leading-none truncate">{r.mensal ? reais(r.mensal) : '—'}</dd><dd class="mt-1.5 text-[12px] text-ink-mute empty:hidden"><Variacao agora={r.mensal} antes={r.mensal_antes} /></dd></div>
            </dl>
            <Secao titulo="Contato">
                <Quadro>
                    <Campo rotulo="Quem atende" valor={r.contato} salvar={um('contato')} {edita} exemplo="Nome da pessoa" />
                    <Campo rotulo="Telefone" valor={r.telefone} mostrar={comoTelefone} arrumar={comoTelefone} tipo="tel" salvar={um('telefone')} {edita} maximo={30} exemplo="Com DDD">
                        {#if r.telefone}<a href={zap || `tel:${r.telefone.replace(/[^\d+]/g, '')}`} target={zap ? '_blank' : undefined} rel="noopener noreferrer" class="relative z-10 shrink-0 text-[12.5px] font-medium text-brand-text hover:underline max-md:p-3 max-md:-my-3 max-md:-mr-3">{zap ? 'WhatsApp' : 'Ligar'}</a>{/if}</Campo>
                    <Campo casas="col-span-6" rotulo="E-mail" valor={r.email} tipo="email" salvar={um('email')} {edita} exemplo="nome@empresa.com">
                        {#if r.email}<a href="mailto:{r.email}" class="relative z-10 shrink-0 text-[12.5px] font-medium text-brand-text hover:underline max-md:p-3 max-md:-my-3 max-md:-mr-3">Escrever</a>{/if}</Campo>
                    <Campo rotulo="CNPJ" valor={r.cnpj} mostrar={comoDocumento} arrumar={comoDocumento} salvar={um('cnpj')} {edita} maximo={18} exemplo="Só os números" />
                    <Campo rotulo="Desde" valor={r.desde} mostrar={diaInteiro} tipo="date" salvar={um('desde')} {edita} />
                </Quadro>
            </Secao>
            {#if provisionador}
                <Secao titulo="Acesso da revenda">
                    <div class="rounded-lg border border-line bg-panel px-3.5 py-3">
                        {#if r.provisionada}<p class="flex items-center gap-2 text-[13px]"><span class="h-4 w-4 shrink-0 text-good"><Icone nome="certo" /></span>Já tem conta no {provisionador.nome} e entra neste painel.</p>
                        {:else}
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2"><p class="min-w-0 flex-1 basis-[240px] text-[13px] leading-[1.45] text-ink-dim">Ainda não tem acesso. Sem ele, os clientes dela não podem ser criados no {provisionador.nome}.</p>
                                {#if quadro.eu.revendas.incluir && !dando}<button type="button" onclick={() => (dando = true)} class="{botao} bg-brand text-on-brand hover:bg-brand-bright">Dar acesso</button>{/if}</div>
                            {#if dando}
                                <form onsubmit={provisionar} transition:slide={{ duration: 140 }} class="mt-3 border-t border-rule pt-3">
                                    <p class="mb-3 text-[12.5px] leading-[1.45] text-ink-mute">Cria a revenda no {provisionador.nome} e uma conta para esta pessoa entrar nos dois lugares, com o mesmo e-mail e senha.</p>
                                    <Administrador bind:admin />
                                    <div class="mt-3 flex justify-end gap-2">
                                        <button type="button" onclick={() => (dando = false)} disabled={indo} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Cancelar</button>
                                        <button type="submit" disabled={indo} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{indo ? 'Criando…' : 'Criar o acesso'}</button></div>
                                </form>
                            {/if}
                        {/if}
                    </div>
                </Secao>
            {/if}
            {#if quadro.eu.clientes.ler}
                <Secao titulo="Clientes desta revenda">
                    {#if dela.length}
                        <ul class="overflow-hidden rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)]">
                            {#each dela.slice(0, CABEM) as c (c.id)}
                                <li><button type="button" onclick={() => carteira.trocarAba('clientes', { revenda: String(id), cliente: String(c.id) })} class="flex w-full items-center gap-2 px-3.5 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium transition hover:bg-chip hover:text-brand-text"><span class="min-w-0 truncate">{c.nome}</span>{#if !c.ativo}<Selo>Inativo</Selo>{/if}<span class="ml-auto h-3 w-3 shrink-0 text-ink-faint"><Icone nome="proxima" /></span></button></li>
                            {/each}
                        </ul>
                        {#if dela.length > CABEM}<button type="button" onclick={() => carteira.trocarAba('clientes', { revenda: String(id) })} class="mt-1.5 text-[13px] font-medium text-brand-text hover:underline max-md:min-h-11">Ver os {dela.length} clientes</button>{/if}
                    {:else}<p class="text-[13px] text-ink-mute">Nenhum cliente por enquanto.</p>{/if}
                </Secao>
            {/if}
        {/if}
    </div>
</Modal>
