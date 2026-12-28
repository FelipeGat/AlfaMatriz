<script lang="ts">
    import { slide } from 'svelte/transition';
    import Cabeca from '../carteira/Cabeca.svelte';
    import Campo from '../carteira/Campo.svelte';
    import Dado from '../carteira/Dado.svelte';
    import Quadro from '../carteira/Quadro.svelte';
    import Secao from '../carteira/Secao.svelte';
    import { reais } from '../funil/formato';
    import Texto from '../funil/Texto.svelte';
    import Icone from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { diaInteiro, plural } from '../texto';
    import Chave from './Chave.svelte';
    import EscolherIcone from './EscolherIcone.svelte';
    import { cancelou, CATEGORIAS, contar, inteiro, PERDE_MUITO, porcento, produtos } from './estado.svelte';
    import Historico from './Historico.svelte';
    import Precos from './Precos.svelte';
    import Situacao from './Situacao.svelte';

    let { id }: { id: number } = $props();
    let p = $derived(produtos.atual);
    let { editar } = $derived(quadro.eu.produtos);
    let produto = $derived(p?.natureza === 'produto');
    let criando = $state(0);
    let indo = $state(false);

    const fechar = () => produtos.abrir(null);
    const salvar = (dados: object) => produtos.mandar('PUT', String(id), dados);
    const um = (campo: string) => (v: string | null) => salvar({ [campo]: v });
    async function icone(f: File | null) {
        indo = true;
        await produtos.mandar(f ? 'PUT' : 'DELETE', `${id}/icone`, f ?? undefined);
        indo = false;
    }

    /** Passar para produto pede o que só o produto tem. */
    let virando = $state(false);
    let novo = $state({ categoria: 'saas', unidade: '' });
    async function virar(e?: SubmitEvent) {
        e?.preventDefault();
        if (indo) return;
        indo = true;
        const para = produto ? 'interno' : 'produto';
        if (await salvar(para === 'produto' ? { natureza: para, ...$state.snapshot(novo) } : { natureza: para })) {
            virando = false;
            produtos.mostrar(para === 'produto' ? 'produtos' : 'internos', id);
        }
        indo = false;
    }
    const SABE: Record<string, string> = {
        gerencia_licenca: 'Libera e suspende licenças', provisiona_cliente: 'Cria clientes', provisiona_revenda: 'Cria revendas',
        exige_admin_no_cliente: 'Pede quem administra cada cliente', sincroniza: 'Manda revendas e clientes', sincroniza_licencas: 'Manda as licenças', sincroniza_modulos: 'Manda os módulos', sincroniza_uso: 'Mede o uso',
    };
    const item = 'flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-left text-[13px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink';
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
    const numero = 'mt-1 block font-display tabular text-[20px] font-semibold leading-none truncate';
    const casa = 'min-w-0 bg-panel px-3.5 py-3 text-[12px] text-ink-mute';
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint';
    const uid = $props.id();
</script>

{#snippet itens()}
    <button type="button" onclick={() => salvar({ ativo: !p!.ativo })} class={item}><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome={p!.ativo ? 'arquivo' : 'voltou'} peso={1.7} /></span>{p!.ativo ? 'Marcar como inativo' : 'Marcar como ativo'}</button>
    {#if p!.natureza !== 'vixcard'}
        <button type="button" onclick={() => (produto ? virar() : (virando = true))} disabled={!p!.muda_de_lado} class="{item} disabled:opacity-60"><span class="h-4 w-4 shrink-0 text-ink-mute"><Icone nome={produto ? 'ajustes' : 'cubo'} peso={1.7} /></span>{produto ? 'Passar para sistemas internos' : 'Passar para produtos'}</button>
        {#if !p!.muda_de_lado}<p class="px-3 pb-2.5 text-[12px] leading-[1.4] text-ink-mute">Já tem cliente ou preço: sairia do faturamento sem aviso.</p>{/if}
    {/if}
{/snippet}

<Modal {fechar} rotulo={p ? p.nome : 'Produto'} lado largura={680} fechaFora={!criando && !virando}>
    <Cabeca titulo={p ? [produto ? 'Produto' : p.natureza === 'interno' ? 'Sistema interno' : 'Produto VixCard', p.desde && `no catálogo desde ${diaInteiro(p.desde)}`].filter(Boolean).join(' ') : 'Produto'} {fechar} oQue="produto" itens={p && editar ? itens : undefined} />
    <div data-corpo-do-produto class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-4 pb-10 pt-4 sm:px-5 flex flex-col gap-6 [&>*]:shrink-0">
        {#if !p}<p role="status" class="text-[13.5px] text-ink-dim">Este sistema não existe mais.</p>
        {:else}
            <div class="flex items-start gap-3.5">
                <Marca sistema={p} tamanho="h-12 w-12" />
                <div class="min-w-0 flex-1">
                    <Texto valor={p.nome} salvar={um('nome')} rotulo="Nome" maximo={255} linha edita={editar} classe="font-display text-[20px] font-semibold leading-[1.28] tracking-[-0.01em]" />
                    <div class="mt-1.5"><Situacao {p} lado /></div>
                </div>
            </div>

            {#if virando}
                <form onsubmit={virar} transition:slide={{ duration: 140 }} class="rounded-lg border border-line bg-canvas p-3.5">
                    <p class="text-[13px] leading-[1.45] text-ink-dim">Como produto ele entra no catálogo e no faturamento. Falta dizer como se cobra.</p>
                    <div class="mt-3 grid sm:grid-cols-2 gap-3">
                        <div><label for="{uid}-cat" class="mb-[5px] block text-[12px] font-medium text-ink-dim">Categoria</label><select id="{uid}-cat" bind:value={novo.categoria} class={campo}>{#each Object.entries(CATEGORIAS) as [v, r] (v)}<option value={v}>{r}</option>{/each}</select></div>
                        <div><label for="{uid}-uni" class="mb-[5px] block text-[12px] font-medium text-ink-dim">O que se conta para cobrar</label><input id="{uid}-uni" type="text" bind:value={novo.unidade} required maxlength="255" placeholder="academia ativa, funcionário" autocomplete="off" {@attach (el) => el.focus()} class={campo}></div>
                    </div>
                    <div class="mt-3 flex justify-end gap-2"><button type="button" onclick={() => (virando = false)} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Cancelar</button><button type="submit" disabled={indo} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">Passar para produtos</button></div>
                </form>
            {/if}

            {#if produto}
                <div data-numeros-do-produto class="grid grid-cols-2 sm:grid-cols-4 gap-px overflow-hidden rounded-lg border border-line bg-[color:var(--rule)] bg-clip-padding">
                    <p class={casa}>Receita por mês<strong class="{numero} text-ink" title={reais(p.mensal)}>{reais(p.mensal)}</strong><span class="mt-1.5 block">{porcento(p.mensal, produtos.mensal)} do total</span></p>
                    <p class={casa}>Clientes ativos<strong class="{numero} text-ink">{inteiro(p.clientes)}</strong>{#if p.clientes && quadro.eu.clientes.ler}<button type="button" onclick={() => produtos.verClientes(p!.id)} class="mt-1.5 block font-medium text-brand-text hover:underline max-md:min-h-9">Ver quem são</button>{/if}</p>
                    <p class={casa}>Média por cliente<strong class="{numero} text-ink">{p.clientes && p.mensal ? reais(Math.round(p.mensal / p.clientes)) : '—'}</strong><span class="mt-1.5 block">por mês</span></p>
                    <p class={casa}>Cancelaram<strong class="{numero} {cancelou(p) > PERDE_MUITO ? 'text-crit' : 'text-ink'}">{porcento(p.cancelados, p.clientes + p.cancelados)}</strong><span class="mt-1.5 block">{plural(p.cancelados, 'cliente', 'clientes')}</span></p>
                </div>

                {#if p.partes.length || p.mensal_modulos}
                    <Secao titulo="De onde vem a receita">
                        <ul class="overflow-hidden rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)] text-[13px]">
                            {#each p.partes as x (x.revenda)}
                                <li class="flex items-start gap-3 px-3.5 py-2.5"><div class="min-w-0 flex-1"><p class="font-medium [overflow-wrap:anywhere]">{x.revenda ? x.nome ?? 'Revenda removida' : 'Venda direta'}</p><p class="mt-0.5 text-[12.5px] text-ink-mute [overflow-wrap:anywhere]">{contar(x.clientes, null)}{x.preco ? ` · preço ${x.preco}` : ''}</p></div>
                                    {#if x.preco}<span class="tabular font-medium">{reais(x.valor)}</span>{:else}<Selo cor="warn" dica="Nenhum preço cadastrado atende esta quantidade">Sem cobrança</Selo>{/if}</li>
                            {/each}
                            {#if p.mensal_modulos}<li class="flex items-start gap-3 px-3.5 py-2.5"><div class="min-w-0 flex-1"><p class="font-medium">Módulos</p><p class="mt-0.5 text-[12.5px] text-ink-mute">{plural(p.modulos, 'módulo vendido', 'módulos vendidos')}, cobrados à parte</p></div><span class="tabular font-medium">{reais(p.mensal_modulos)}</span></li>{/if}
                        </ul>
                    </Secao>
                {/if}
                <Precos {p} bind:criando />
            {/if}

            <Secao titulo="Cadastro">
                <Quadro>
                    {#if produto}
                        <Campo rotulo="Categoria" valor={p.categoria} opcoes={Object.entries(CATEGORIAS)} salvar={um('categoria')} edita={editar} />
                        <Campo rotulo="O que se conta para cobrar" valor={p.unidade} salvar={um('unidade')} edita={editar} exemplo="academia ativa" />
                    {/if}
                    <Campo rotulo="Responsável" valor={p.responsavel} salvar={um('responsavel')} edita={editar} exemplo="Nome da pessoa" />
                    <Campo rotulo="Versão" valor={p.versao} salvar={um('versao')} edita={editar} exemplo="v3.4.1" />
                    <Campo rotulo="No catálogo desde" valor={p.desde} mostrar={diaInteiro} tipo="date" salvar={um('desde')} edita={editar} />
                    <Dado rotulo="Tarefas em aberto"><span class="flex-1 tabular">{inteiro(p.tarefas)}</span>{#if p.tarefas && quadro.eu.ler}<button type="button" onclick={() => produtos.verTarefas(p!.id)} class="shrink-0 text-[12.5px] font-medium text-brand-text hover:underline max-md:p-3 max-md:-m-3">Ver no quadro</button>{/if}</Dado>
                </Quadro>
            </Secao>

            <Secao titulo="Ligação com o sistema">
                <Quadro>
                    <Campo casas="col-span-6" rotulo="Endereço da API" valor={p.base_url} salvar={um('base_url')} edita={editar} exemplo="https://api.produto.com.br" />
                    <Campo casas="col-span-6" rotulo="Link de acesso" valor={p.url_acesso} salvar={um('url_acesso')} edita={editar} exemplo="https://produto.com.br">
                        {#if p.url_acesso && /^https?:\/\//i.test(p.url_acesso)}<a href={p.url_acesso} target="_blank" rel="noopener noreferrer" class="relative z-10 shrink-0 text-[12.5px] font-medium text-brand-text hover:underline max-md:p-3 max-md:-my-3 max-md:-mr-3">Abrir</a>{/if}</Campo>
                    <Chave {p} edita={editar} />
                    <Dado casas="col-span-6" rotulo="O que ele faz a pedido daqui" vazio={!p.capacidades.length}><span class="min-w-0 [overflow-wrap:anywhere]">{p.capacidades.map((c) => SABE[c] ?? c.replaceAll('_', ' ')).join(', ') || 'Nada ainda'}</span></Dado>
                    <Dado casas="col-span-6" rotulo="Identificador, que não muda"><span class="min-w-0 [overflow-wrap:anywhere]">{p.slug}</span></Dado>
                </Quadro>
            </Secao>

            {#if editar}
                <Secao titulo="Ícone" nota="Aparece nas listas e nos cards de tarefa. PNG, WebP ou JPG, até 512 KB.">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <EscolherIcone escolher={icone} desligado={indo}>{p.marca ? 'Trocar ícone' : 'Enviar ícone'}</EscolherIcone>
                        {#if p.marca}<button type="button" onclick={() => icone(null)} disabled={indo} class="h-[34px] max-md:h-11 px-2 text-[12.5px] font-medium text-ink-mute hover:text-crit">Remover o enviado</button>{/if}
                    </div>
                </Secao>
            {/if}
            {#if quadro.eu.produtos.historico}<Historico {p} />{/if}
        {/if}
    </div>
</Modal>
