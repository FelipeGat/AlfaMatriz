<script lang="ts">
    import { onMount, tick, untrack } from 'svelte';
    import { agenda } from './compromissos.svelte';
    import Agenda from './Agenda.svelte';
    import Ajuda from './Ajuda.svelte';
    import { pedir } from './api';
    import { arrasto } from './arrasto.svelte';
    import { atalho } from './atalhos';
    import Avisos from './Avisos.svelte';
    import BarraDeFiltros from './BarraDeFiltros.svelte';
    import Carteira from './carteira/Carteira.svelte';
    import { carteira } from './carteira/estado.svelte';
    import Chips from './Chips.svelte';
    import Coluna from './Coluna.svelte';
    import Conversas from './Conversas.svelte';
    import Caixa from './caixa/Caixa.svelte';
    import { cobrancas } from './cobranca/estado.svelte';
    import CobrancaDeRevendas from './cobranca/Tela.svelte';
    import { caixa } from './caixa/estado.svelte';
    import { despesas } from './despesas/estado.svelte';
    import Despesas from './despesas/Despesas.svelte';
    import Detalhe from './Detalhe.svelte';
    import { pendencias } from './espera';
    import { faturamento } from './faturamento/estado.svelte';
    import Faturamento from './faturamento/Faturamento.svelte';
    import { filtros } from './filtros.svelte';
    import Formulario from './Formulario.svelte';
    import { funil } from './funil/estado.svelte';
    import Funil from './funil/Funil.svelte';
    import Historico from './Historico.svelte';
    import Icone, { type Desenho } from './Icone.svelte';
    import IconeDoSistema from './IconeDoSistema.svelte';
    import JanelaDoCompromisso from './JanelaDoCompromisso.svelte';
    import { manutencao } from './manutencao/estado.svelte';
    import Manutencao from './manutencao/Manutencao.svelte';
    import Menu from './Menu.svelte';
    import { moldura } from './moldura.svelte';
    import { monitor } from './monitor/estado.svelte';
    import Ir from './monitor/Ir.svelte';
    import Monitor from './monitor/Monitor.svelte';
    import { movimento } from './movimento.svelte';
    import OQueEspera from './OQueEspera.svelte';
    import PainelDoSino from './PainelDoSino.svelte';
    import { procura } from './procura.svelte';
    import { produtos } from './produtos/estado.svelte';
    import Produtos from './produtos/Produtos.svelte';
    import { projetos } from './projetos/estado.svelte';
    import Projetos from './projetos/Projetos.svelte';
    import { receitas } from './receitas/estado.svelte';
    import Receitas from './receitas/Receitas.svelte';
    import { quadro } from './quadro.svelte';
    import Sessao from './Sessao.svelte';
    import SinoBotao from './SinoBotao.svelte';
    import TabelaDeRaias from './TabelaDeRaias.svelte';
    import { plural } from './texto';
    import TituloDaFaixa from './TituloDaFaixa.svelte';
    import type { PaginaDoHistorico } from './tipos';
    import { ui, type Aba } from './ui.svelte';

    // O que o endereço pede para abrir vale uma vez: o F5 seguinte não abre de novo.
    const pedido = new URLSearchParams(location.search);
    // Quem não vê uma das outras telas e abre o endereço dela cai no quadro.
    let naAgenda = $derived(ui.tela === 'agenda' && quadro.eu.agenda.ler);
    let noMonitor = $derived(ui.tela === 'monitor' && quadro.eu.monitor.ler);
    let naManutencao = $derived(ui.tela === 'manutencao' && quadro.eu.manutencao.ler);
    let noFunil = $derived(ui.tela === 'funil' && quadro.eu.funil.ler);
    let naCarteira = $derived(ui.tela === 'revendas' && (quadro.eu.revendas.ler || quadro.eu.clientes.ler));
    let nosProdutos = $derived(ui.tela === 'produtos' && quadro.eu.produtos.ler);
    let noFaturamento = $derived(ui.tela === 'faturamento' && quadro.eu.faturamento.ler);
    let nasReceitas = $derived(ui.tela === 'receitas' && quadro.eu.receitas.ler);
    let noCaixa = $derived(ui.tela === 'caixa' && quadro.eu.caixa.ler);
    let naCobranca = $derived(ui.tela === 'cobranca-revendas' && quadro.eu.boletos.ler);
    let nasDespesas = $derived(ui.tela === 'despesas' && quadro.eu.despesas.ler);
    let nosProjetos = $derived(ui.tela === 'projetos' && quadro.eu.ler);
    let noQuadro = $derived(!naAgenda && !noMonitor && !naManutencao && !noFunil && !naCarteira && !nosProdutos && !noFaturamento && !nasReceitas && !nasDespesas && !noCaixa && !naCobranca && !nosProjetos);
    /** As que buscam os próprios dados: têm hora e botão de atualizar. */
    let retrato = $derived(noMonitor ? monitor : naManutencao ? manutencao : null);
    let cheia = $derived(noFunil ? funil.telaCheia : ui.telaCheia && ui.aba !== 'historico' && noQuadro);
    /** Quem não vê as tarefas tem só as outras telas: nada aqui fala delas. */
    let veTarefas = $derived(quadro.estado === 'pronto' && quadro.eu.ler);
    let campoDeBusca = $state<HTMLInputElement>();
    let simulado = $state('');
    let simulando = $state(false);
    let historico = $state.raw<PaginaDoHistorico>();
    let espera = $derived(veTarefas && !quadro.eu.exibicao ? pendencias().length : 0);

    onMount(() => {
        quadro.aoTocarOSino = (sino) => moldura.receber(sino);
        quadro.aoMudarAAgenda = (marca) => { agenda.receber(marca); manutencao.mudouAAgenda(); };
        quadro.aoAlertar = () => monitor.receber();
        quadro.aoMexerNaManutencao = () => { manutencao.receber(); projetos.receber(); };
        quadro.aoMexerNoFunil = (marca) => funil.receber(marca);
        quadro.aoMexerNaCarteira = (marca) => carteira.receber(marca);
        quadro.aoMexerNosProdutos = (marca) => produtos.receber(marca);
        quadro.aoMexerNoFaturamento = (marca) => faturamento.receber(marca);
        quadro.aoMexerNasReceitas = (marca) => receitas.receber(marca);
        quadro.aoMexerNasDespesas = (marca) => despesas.receber(marca);
        quadro.aoMexerNoCaixa = (marca) => caixa.receber(marca);
        quadro.aoMexerNosBoletos = (marca) => cobrancas.receber(marca);
        quadro.abrir().then(chegar);
        const relogio = setInterval(() => quadro.tique(), 20_000);
        return () => clearInterval(relogio);
    });

    async function chegar() {
        if (quadro.estado !== 'pronto') return;
        const tarefa = Number(pedido.get('tarefa'));
        const compromisso = Number(pedido.get('de_compromisso'));
        // O Monitor já foi uma aba da Manutenção: o link guardado leva aos alertas recebidos.
        if (ui.tela === 'manutencao' && pedido.get('aba') === 'monitor' && quadro.eu.monitor.ler) {
            history.replaceState(null, '', 'monitor?ver=incidentes&origem=alertas');
            ui.voltar();
            monitor.lerEndereco();
        }
        const { eu } = quadro;
        if (!eu.ler && noQuadro) {
            // Entrou pelo quadro sem poder vê-lo: vai para a primeira tela que é dela.
            const tela = (['funil', 'revendas', 'produtos', 'faturamento', 'receitas', 'despesas', 'caixa', 'monitor', 'manutencao'] as const).find((t) => eu[t].ler || (t === 'revendas' && eu.clientes.ler)) ?? (eu.boletos.ler ? 'cobranca-revendas' : undefined);
            if (tela) {
                ui.tela = tela;
                history.replaceState(null, '', tela);
            }
            return;
        }
        if (ui.tela !== 'tarefas' && noQuadro) ui.irPara('tarefas');
        if (!eu.ler) return;
        if (tarefa) ui.abrir(tarefa);
        if (compromisso && quadro.eu.incluir) {
            await agenda.virarTarefa(compromisso);
        } else if (pedido.get('esperando') === '1') ui.espera = 'lista';
        else if (!tarefa && !quadro.demo && quadro.eu.editar && !quadro.eu.exibicao && pendencias().length) {
            const { mostrar } = await pedir<{ mostrar: boolean }>('POST', 'api/espera/aviso').catch(() => ({ mostrar: false }));
            if (mostrar && !ui.janelas.length) ui.espera = 'aviso';
        }
    }

    $effect(() => { if (ui.tela === 'tarefas') filtros.guardarNoEndereco(); });
    $effect(() => { document.title = naAgenda ? 'Agenda' : noFunil ? 'Funil de Vendas' : naCarteira ? 'Revendas e clientes' : nosProdutos ? 'Produtos' : noFaturamento ? 'Faturamento' : nasReceitas ? 'Receitas' : nasDespesas ? 'Despesas' : noCaixa ? 'Caixa' : naCobranca ? 'Cobrança de revendas' : nosProjetos ? 'Projetos' : naManutencao ? 'Manutenção e atualizações' : noMonitor ? (monitor.titulo === 'Monitor' ? 'Monitor' : `${monitor.titulo} · Monitor`) : 'Tarefas'; });
    $effect(() => {
        void filtros.busca;
        void filtros.paraOHistorico;
        void ui.aba;
        void quadro.noticias;
        return untrack(() => filtros.procurarNoServidor());
    });
    /** De novo com as letras carregadas: elas alargam as abas, e a última ficava cortada. */
    function mostrarAba(el: HTMLElement) {
        const mostrar = () => el.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        mostrar();
        document.fonts.ready.then(mostrar);
    }
    // Em produção é a última coluna: sem ir até ela, o filtro parece não ter achado nada.
    $effect(() => {
        if (!filtros.situacao || ui.aba !== 'quadro' || quadro.estado !== 'pronto') return;
        untrack(() => {
            const etapa = quadro.etapas.find((e) => filtros.colunas[e.chave].length)?.chave;
            if (!etapa) return;
            ui.etapaNoCelular = etapa;
            tick().then(() => rolagem?.querySelector(`section[data-status=${etapa}]`)?.scrollIntoView({
                block: 'nearest', inline: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
            }));
        });
    });
    $effect(() => {
        void procura.termo;
        return untrack(() => procura.perguntar());
    });
    $effect(() => {
        if (ui.aba !== 'arquivadas' || quadro.estado !== 'pronto') return;
        void quadro.noticias;
        untrack(() => quadro.lerArquivadas());
    });
    $effect(() => {
        document.documentElement.toggleAttribute('data-cards-compactos', ui.compacto);
        document.documentElement.toggleAttribute('data-tela-cheia', cheia);
    });

    function aoTeclar(e: KeyboardEvent) {
        if (e.defaultPrevented || ui.janelas.length || quadro.estado !== 'pronto') return;
        if (e.key === 'Escape') {
            if (moldura.conta) moldura.conta = false;
            else if (moldura.painel) moldura.painel = false;
            else if (moldura.gaveta) moldura.gaveta = false;
            else if (movimento.pendente) movimento.pendente = null;
            else if (ui.menu !== null) ui.menu = null;
            else if (ui.conversas) return;
            else if (noFunil && funil.menu !== null) funil.menu = null;
            else if (noFunil && funil.telaCheia) funil.trocarTelaCheia();
            else if (noQuadro && ui.telaCheia) ui.trocarTelaCheia();
            return;
        }
        const alvo = e.target as HTMLElement;
        if (alvo.closest('input, select, textarea') || e.ctrlKey || e.metaKey || e.altKey) return;
        // Enter num botão é o clique dele.
        if (e.key === 'Enter' && alvo.closest('button, a, [role=button]')) return;
        if (!noQuadro) return;
        if (e.key === '/') {
            e.preventDefault();
            tick().then(() => campoDeBusca?.select());
        } else if (ui.aba !== 'historico' && atalho(e)) e.preventDefault();
    }

    async function simular() {
        simulando = true;
        simulado = await pedir<{ frase: string }>('POST', 'demo/simular').then((r) => r.frase, () => 'O servidor não respondeu.');
        simulando = false;
    }
    function trocarAba(aba: Aba) {
        ui.aba = aba;
        ui.menu = null;
        procura.limpar();
        movimento.pendente = null;
        filtros.pagina = 1;
    }
    const total = $derived(ui.aba === 'arquivadas' ? quadro.arquivadas?.length ?? 0 : quadro.tarefas.size);
    let contexto = $derived.by(() => {
        if (ui.aba === 'historico') return historico ? `${historico.total < historico.geral ? `${historico.total} de ` : ''}${historico.geral} no histórico` : '';
        return `${filtros.quantos ? `${filtros.visiveis} de ` : ''}${total} ${ui.aba === 'arquivadas' ? 'arquivadas' : 'em curso'}`;
    });

    // Sombra na borda diz que há coluna para o lado.
    let rolagem = $state<HTMLElement>();
    let bordas = $state({ esquerda: false, direita: false });
    function medir() {
        if (rolagem) bordas = { esquerda: rolagem.scrollLeft > 1, direita: rolagem.scrollLeft + rolagem.clientWidth < rolagem.scrollWidth - 1 };
    }
    $effect(() => {
        if (!rolagem) return;
        const olho = new ResizeObserver(medir);
        olho.observe(rolagem);
        return () => olho.disconnect();
    });

    const ABAS: [Aba, string, Desenho][] = [['quadro', 'Quadro', 'grade'], ['historico', 'Histórico', 'relogio'], ['arquivadas', 'Arquivadas', 'arquivo']];
    const botao = 'shrink-0 h-[34px] max-md:h-11 rounded-control border flex items-center justify-center transition hover:text-brand hover:border-brand';
    const pequeno = 'shrink-0 h-[28px] max-md:h-11 rounded-badge border flex items-center justify-center gap-1.5 text-[12px] transition hover:text-brand hover:border-brand';
    const primario = 'shrink-0 px-3 rounded-control bg-brand text-on-brand font-semibold text-[12.5px] whitespace-nowrap hover:bg-brand-bright transition';
</script>

{#snippet noHistorico()}
    <button type="button" onclick={() => trocarAba('historico')} class="{pequeno} px-2.5 border-brand text-brand-text whitespace-nowrap"><span class="h-3 w-3"><Icone nome="relogio" /></span>{plural(filtros.encerradas, 'encerrada', 'encerradas')} no Histórico</button>
{/snippet}

<!-- O ponteiro só volta a se mexer depois que o arrasto acaba: é a rede para quando o card some no meio. -->
<svelte:window onkeydown={aoTeclar} onpopstate={() => { ui.voltar(); if (ui.tela === 'agenda') agenda.lerEndereco(); else if (ui.tela === 'monitor') monitor.lerEndereco(); else if (ui.tela === 'manutencao') manutencao.lerEndereco(); else if (ui.tela === 'funil') funil.lerEndereco(); else if (ui.tela === 'revendas') carteira.lerEndereco(); else if (ui.tela === 'produtos') produtos.lerEndereco(); else if (ui.tela === 'faturamento') faturamento.lerEndereco(); else if (ui.tela === 'receitas') receitas.lerEndereco(); else if (ui.tela === 'despesas') despesas.lerEndereco(); else if (ui.tela === 'caixa') caixa.lerEndereco(); else if (ui.tela === 'cobranca-revendas') cobrancas.lerEndereco(); else if (ui.tela === 'projetos') projetos.lerEndereco(); }} onpointermove={() => { if (arrasto.tarefa) arrasto.largar(); }}
    onbeforeprint={() => document.documentElement.classList.add('theme-light')} onafterprint={() => document.documentElement.classList.toggle('theme-light', ui.claro)} />

<div class="flex">
{#if !quadro.demo}<Menu />{/if}
<main data-altura-da-janela class="flex-1 min-w-0 h-dvh flex flex-col gap-3 p-4 max-md:p-3 max-md:pt-[calc(12px+env(safe-area-inset-top))] max-md:pb-[calc(96px+env(safe-area-inset-bottom))]">
    <header class="shrink-0 flex items-center gap-2">
        {#if quadro.menu}
            <button type="button" onclick={() => moldura.trocarMenu()} aria-controls="menu-principal" aria-label="Recolher ou expandir o menu" title={moldura.aberto ? 'Recolher o menu' : 'Expandir o menu'}
                    class="{botao} max-md:hidden w-[34px] border-btn-line text-ink-mute"><span class="h-4 w-4"><IconeDoSistema nome="panel-left" peso={1.5} /></span></button>
        {/if}
        {#if noMonitor && monitor.migalhas.length}
            <nav aria-label="Caminho" class="shrink-0 flex items-center gap-1.5 text-[13px] text-ink-mute max-sm:hidden">
                {#each monitor.migalhas as [nome, para] (nome)}<Ir {para} classe="hover:text-brand-text">{nome}</Ir><span aria-hidden="true" class="h-3 w-3"><Icone nome="proxima" /></span>{/each}
            </nav>
        {/if}
        <h1 class="font-display text-[20px] font-semibold {retrato ? 'min-w-0 truncate' : ''} {naManutencao || naCarteira || naCobranca ? 'max-md:text-[17px]' : ''}" title={retrato?.titulo}>{#if naManutencao}Manutenção<span class="max-md:hidden">&nbsp;e atualizações</span>{:else if naCarteira}Revendas e clientes{:else if nosProdutos}Produtos{:else if noFaturamento}Faturamento{:else if nasReceitas}Receitas{:else if nasDespesas}Despesas{:else if noCaixa}Caixa{:else if naCobranca}Cobrança de revendas{:else if nosProjetos}Projetos{:else if noFunil}Funil<span class="max-md:hidden">&nbsp;de Vendas</span>{:else}{naAgenda ? 'Agenda' : retrato?.titulo ?? 'Tarefas'}{/if}</h1>
        {#if quadro.estado === 'pronto' && !naAgenda}<p class="min-w-0 truncate tabular text-[12.5px] text-ink-mute max-sm:hidden">{noFunil ? funil.contexto : naCarteira ? carteira.contexto : nosProdutos ? produtos.contexto : noFaturamento ? faturamento.contexto : nasReceitas ? receitas.contexto : nasDespesas ? despesas.contexto : noCaixa ? caixa.contexto : naCobranca ? cobrancas.contexto : nosProjetos ? projetos.contexto : retrato?.contexto ?? contexto}</p>{/if}
        <div class="ml-auto flex items-center gap-2">
            {#if veTarefas && !quadro.eu.exibicao}
                <button type="button" onclick={() => (ui.espera = 'lista')} data-espera-botao aria-label="O que espera você: {espera}" class="{botao} px-3 gap-1.5 text-[12.5px] whitespace-nowrap {espera ? 'font-semibold !text-warn' : 'text-ink-mute'}"
                        style={espera ? 'border-color: var(--warn-line); background: var(--warn-tint)' : 'border-color: var(--btn-line)'}>
                    <span class="h-4 w-4"><Icone nome="alerta" /></span><span class="max-lg:hidden">O que espera você ·</span><span class="tabular">{espera}</span></button>
            {/if}
            {#if quadro.menu?.sino}<SinoBotao classe="md:hidden h-11 w-11 shrink-0 rounded-full text-ink-dim flex items-center justify-center" />{/if}
            {#if quadro.demo}<button type="button" onclick={() => ui.trocarTema()} aria-label={ui.claro ? 'Usar tema escuro' : 'Usar tema claro'} title={ui.claro ? 'Tema escuro' : 'Tema claro'}
                    class="{botao} w-[34px] max-md:w-11 border-btn-line text-ink-mute"><span class="h-4 w-4"><Icone nome={ui.claro ? 'lua' : 'sol'} /></span></button>{/if}
            {#if naAgenda}
                {#if quadro.eu.agenda.incluir}<button type="button" onclick={() => agenda.novo()} class="{primario} h-[34px] max-md:h-11">+ Novo compromisso</button>{/if}
            {:else if retrato}
                <span class="tabular text-[12px] text-ink-mute whitespace-nowrap max-lg:hidden">{retrato.hora}</span>
                <button type="button" onclick={() => retrato?.carregar()} disabled={retrato.carregando} aria-label="Atualizar" title={retrato.hora}
                        class="{botao} px-3 gap-1.5 border-btn-line text-[12.5px] font-semibold text-ink-dim disabled:opacity-60"><span class="h-3.5 w-3.5 {retrato.carregando ? 'animate-spin motion-reduce:animate-none' : ''}"><IconeDoSistema nome="repeat" /></span><span class="max-md:hidden">Atualizar</span></button>
                {#if naManutencao && manutencao.aba === 'programadas' && quadro.eu.agenda.incluir}<button type="button" onclick={() => agenda.novo({ categoria: 'deploy' })} class="{primario} h-[34px] max-md:h-11" aria-label="Marcar janela">+ Marcar<span class="max-md:hidden">&nbsp;janela</span></button>{/if}
            {:else if noFunil}
                {#if quadro.eu.funil.incluir && funil.dados}<button type="button" onclick={() => (funil.criando = true)} class="{primario} h-[34px] max-md:h-11">+ Novo lead</button>{/if}
            {:else if naCarteira}
                {#if carteira.dados && carteira.aba === 'clientes' && quadro.eu.clientes.incluir}<button type="button" onclick={() => (carteira.criando = 'cliente')} class="{primario} h-[34px] max-md:h-11" aria-label="Novo cliente">+ Novo<span class="max-sm:hidden">&nbsp;cliente</span></button>
                {:else if carteira.dados && carteira.aba === 'revendas' && quadro.eu.revendas.incluir}<button type="button" onclick={() => (carteira.criando = 'revenda')} class="{primario} h-[34px] max-md:h-11" aria-label="Nova revenda">+ Nova<span class="max-sm:hidden">&nbsp;revenda</span></button>{/if}
            {:else if nosProdutos}
                {#if produtos.dados && quadro.eu.produtos.incluir}{const interno = $derived(produtos.aba === 'internos')}<button type="button" onclick={() => (produtos.criando = interno ? 'interno' : 'produto')} class="{primario} h-[34px] max-md:h-11" aria-label={interno ? 'Novo sistema interno' : 'Novo produto'}>+ Novo<span class="max-sm:hidden">&nbsp;{interno ? 'sistema interno' : 'produto'}</span></button>{/if}
            {:else if nasReceitas}
                {#if receitas.dados && quadro.eu.receitas.incluir}<button type="button" onclick={() => (receitas.criando = {})} class="{primario} h-[34px] max-md:h-11" aria-label="Nova receita">+ Nova<span class="max-sm:hidden">&nbsp;receita</span></button>{/if}
            {:else if nasDespesas}
                {#if despesas.dados && quadro.eu.despesas.incluir}<button type="button" onclick={() => (despesas.criando = { todoMes: despesas.nasRecorrentes })} class="{primario} h-[34px] max-md:h-11" aria-label="Nova despesa">+ Nova<span class="max-sm:hidden">&nbsp;despesa</span></button>{/if}
            {:else if noCaixa}
                {#if caixa.dados && quadro.eu.caixa.editar && caixa.ativas.length}<button type="button" onclick={() => caixa.acertar()} class="{botao} px-3 border-btn-line text-[12.5px] font-semibold whitespace-nowrap text-ink-dim" aria-label="Acertar saldo">Acertar<span class="max-sm:hidden">&nbsp;saldo</span></button>{/if}
                {#if caixa.dados && quadro.eu.caixa.incluir}<button type="button" onclick={() => (caixa.criando = true)} class="{primario} h-[34px] max-md:h-11" aria-label="Nova conta">+ Nova<span class="max-sm:hidden">&nbsp;conta</span></button>{/if}
            {:else if noFaturamento || naCobranca || nosProjetos}<!-- No Faturamento, as ações ficam junto do mês escolhido. -->
            {:else if quadro.eu.incluir}<button type="button" onclick={() => (ui.nova = {})} class="{primario} h-[34px] max-md:h-11">+ Nova tarefa</button>{/if}
        </div>
    </header>

    {#if quadro.demo}
        <div class="shrink-0 flex flex-wrap items-center gap-x-3 gap-y-2 text-[12.5px] text-ink-dim">
            <span>Demonstração com dados fictícios.</span>
            <button type="button" onclick={simular} disabled={simulando} class="{botao} px-3 font-semibold border-btn-line text-ink-dim">Simular alguém mexendo</button>
            <span role="status" class="min-w-0">{simulado}</span>
        </div>
    {/if}

    {#if quadro.estado === 'erro'}
        <div role="alert" class="flex-1 flex flex-col items-center justify-center gap-3 text-center">
            <p class="text-[14px] text-ink-dim">Não consegui carregar o quadro. {quadro.erro}</p>
            <button type="button" onclick={() => quadro.abrir().then(chegar)} class="{botao} px-4 text-[13px] font-semibold border-btn-line">Tentar de novo</button>
        </div>
    {:else if quadro.estado === 'carregando'}
        <p role="status" class="flex-1 flex items-center justify-center text-[13px] text-ink-mute">Carregando o quadro…</p>
    {:else if naAgenda}
        <Agenda />
    {:else if noMonitor}
        <Monitor />
    {:else if naManutencao}
        <Manutencao />
    {:else if noFunil}
        <Funil />
    {:else if naCarteira}
        <Carteira />
    {:else if nosProdutos}
        <Produtos />
    {:else if noFaturamento}
        <Faturamento />
    {:else if nasReceitas}
        <Receitas />
    {:else if nasDespesas}
        <Despesas />
    {:else if noCaixa}
        <Caixa />
    {:else if naCobranca}
        <CobrancaDeRevendas />
    {:else if nosProjetos}
        <Projetos />
    {:else}
        <nav aria-label="Tarefas" class="shrink-0 flex gap-1 border-b border-line">
            {#each ABAS as [aba, nome, icone] (aba)}
                <button type="button" onclick={() => trocarAba(aba)} aria-current={ui.aba === aba ? 'page' : undefined}
                        class="-mb-px h-9 max-md:h-11 px-3 max-md:flex-1 inline-flex items-center justify-center gap-1.5 border-b-2 text-[13px] transition {ui.aba === aba ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-mute hover:text-ink'}">
                    <span class="h-[15px] w-[15px]"><Icone nome={icone} peso={1.7} /></span>{nome}</button>
            {/each}
        </nav>
        {#if !cheia}<BarraDeFiltros bind:campoDeBusca />{/if}

        {#if ui.aba === 'historico'}
            <Historico bind:pagina={historico} />
        {:else}
            <div data-corpo-do-quadro class="relative flex-1 min-h-0 flex flex-col rounded-panel border border-line bg-board overflow-hidden">
                {#if bordas.esquerda && !filtros.comoTabela}<div aria-hidden="true" class="max-lg:hidden pointer-events-none absolute left-0 inset-y-0 w-10 z-10" style="background: linear-gradient(90deg, rgb(var(--canvas) / 0.55), transparent)"></div>{/if}
                {#if bordas.direita && !filtros.comoTabela}<div aria-hidden="true" class="max-lg:hidden pointer-events-none absolute right-0 inset-y-0 w-10 z-10" style="background: linear-gradient(270deg, rgb(var(--canvas) / 0.55), transparent)"></div>{/if}
                <!-- Na tela cheia a busca vem junto, no lugar dela: flutuando, tapava o nome das colunas. -->
                {#if cheia}<div class="shrink-0 px-3.5 pt-3 pb-1"><BarraDeFiltros bind:campoDeBusca /></div>{/if}
                <div data-cabeca-do-quadro class="shrink-0 h-[44px] flex items-center gap-2 px-3.5 border-b border-line">
                    <button type="button" onclick={() => (ui.ajuda = 'fluxo')} title="Como a esteira funciona" aria-label="Como a esteira funciona" class="shrink-0 h-[28px] w-[28px] max-md:h-11 max-md:w-11 rounded-badge flex items-center justify-center text-ink-mute hover:text-brand transition"><span class="h-[18px] w-[18px]"><Icone nome="duvida" peso={1.7} /></span></button>
                    <div data-so-na-tela-cheia class="shrink-0 items-center gap-2">
                        {#if quadro.eu.incluir}<button type="button" onclick={() => (ui.nova = {})} class="{primario} h-[28px]">+ Nova tarefa</button>{/if}
                    </div>
                    <div data-chips-do-quadro class="min-w-0 flex-1 flex items-center gap-2 overflow-x-auto">
                        {#if filtros.termo}
                            <p role="status" class="shrink-0 max-w-[320px] truncate text-[12.5px] text-ink-dim"><span class="tabular font-semibold text-ink">{filtros.visiveis}</span> com “{filtros.termo}”</p>
                            {#if filtros.encerradas && filtros.visiveis}{@render noHistorico()}{/if}
                        {/if}
                        {#if filtros.agrupado && filtros.quantos}
                            <button type="button" onclick={() => (filtros.comoQuadro = !filtros.comoQuadro)} class="{pequeno} px-2.5 border-line text-ink-dim whitespace-nowrap"><span class="h-3 w-3"><Icone nome={filtros.comoQuadro ? 'lista' : 'grade'} /></span>{filtros.comoQuadro ? 'ver como lista' : 'ver como quadro'}</button>
                        {/if}
                        {#if ui.aba === 'quadro'}<Chips />{/if}
                    </div>
                    {#if !quadro.ligado}<span role="status" class="shrink-0 text-[12px] text-warn">Sem conexão. Religando…</span>{/if}
                    <button type="button" onclick={() => ui.trocarCompacto()} aria-pressed={ui.compacto} aria-label="Cards compactos" title={ui.compacto ? 'Mostrar os cards completos' : 'Cards compactos: ver mais tarefas de uma vez'}
                            class="{pequeno} w-[28px] max-md:w-11 {ui.compacto ? 'border-brand text-brand' : 'border-btn-line text-ink-mute'}"><span class="h-[14px] w-[14px]"><Icone nome="lista" /></span></button>
                    <button type="button" onclick={() => ui.trocarTelaCheia()} aria-pressed={ui.telaCheia} aria-label="Tela cheia" title={ui.telaCheia ? 'Sair da tela cheia · Esc' : 'Expandir o quadro para a tela inteira'}
                            class="{pequeno} max-md:hidden w-[28px] border-btn-line text-ink-mute"><span class="h-[14px] w-[14px]"><Icone nome={ui.telaCheia ? 'encolher' : 'expandir'} /></span></button>
                </div>

                {#if ui.aba === 'arquivadas' && !quadro.arquivadas}
                    <p role="status" class="py-10 text-center text-[13px] text-ink-mute">Carregando as arquivadas…</p>
                {:else if filtros.quantos && !filtros.visiveis}
                    <div data-nada-achado class="flex-1 flex flex-col items-center justify-center gap-3 p-6 text-center">
                        <p class="text-[14px] text-ink-dim break-words max-w-[420px]">Nenhuma tarefa {ui.aba === 'arquivadas' ? 'arquivada' : 'em curso'} {filtros.termo ? `com “${filtros.termo}”` : 'com estes filtros'}{filtros.termo && filtros.quantos > 1 ? ' e estes filtros' : ''}.</p>
                        <div class="flex flex-wrap justify-center gap-2">
                            {#if filtros.encerradas}{@render noHistorico()}{/if}
                            <button type="button" onclick={() => filtros.limpar()} class="{pequeno} px-3 border-btn-line text-ink-dim">Ver todas</button>
                        </div>
                    </div>
                {:else if filtros.comoTabela}
                    <TabelaDeRaias />
                {:else}
                    <div class="lg:hidden shrink-0 flex gap-1.5 overflow-x-auto px-3 pt-3">
                        {#each quadro.etapas as e (e.chave)}
                            <button type="button" onclick={() => (ui.etapaNoCelular = e.chave)} aria-pressed={ui.etapaNoCelular === e.chave}
                                    {@attach (el) => { if (ui.etapaNoCelular === e.chave) mostrarAba(el); }}
                                    class="shrink-0 h-11 px-3 rounded-control border text-[12.5px] whitespace-nowrap {ui.etapaNoCelular === e.chave ? 'border-brand text-ink font-semibold bg-chip' : 'border-line text-ink-mute'}">
                                {e.rotulo} <span class="ml-1 tabular text-[11px]">{filtros.colunas[e.chave].length}</span></button>
                        {/each}
                    </div>

                    <!-- O respiro de cima vai dentro da barra fixa quando há raias: fora dela, o card reaparece na fresta. -->
                    <div data-quadro bind:this={rolagem} onscroll={medir} class="etapa-{ui.etapaNoCelular} flex-1 min-h-0 flex flex-col gap-3 overflow-auto px-3.5 pb-3.5 {filtros.agrupado ? '' : 'pt-3.5'}">
                        {#if filtros.agrupado}
                            <div class="sticky top-0 z-10 shrink-0 flex gap-[10px] pt-3.5 pb-1 border-b border-line" style="background: linear-gradient(var(--board), var(--board)), rgb(var(--canvas))">
                                {#each quadro.etapas as etapa (etapa.chave)}<Coluna {etapa} parte="cabeca" cards={[]} total={filtros.colunas[etapa.chave]} />{/each}
                            </div>
                        {/if}
                        {#each filtros.faixas as faixa (faixa.chave)}
                            {#if faixa.titulo}<TituloDaFaixa {faixa} quantas={quadro.etapas.reduce((n, e) => n + faixa.colunas[e.chave].length, 0)} />{/if}
                            <div class="flex gap-[10px] items-stretch {filtros.agrupado ? 'shrink-0 min-h-[180px] max-md:min-h-0' : 'flex-1 min-h-0'}">
                                {#each quadro.etapas as etapa (etapa.chave)}
                                    <Coluna {etapa} parte={filtros.agrupado ? 'corpo' : 'tudo'} faixa={faixa.chave} cards={faixa.colunas[etapa.chave]} total={filtros.colunas[etapa.chave]} />
                                {/each}
                            </div>
                        {:else}<p class="py-10 text-center text-[13px] text-ink-mute">Nenhuma tarefa no recorte.</p>{/each}
                    </div>
                {/if}
            </div>
        {/if}
    {/if}
</main>
</div>

{#if quadro.estado === 'pronto'}
    {#if veTarefas && !quadro.eu.exibicao && !quadro.demo}<Conversas />{/if}
    {#if moldura.painel}<PainelDoSino />{/if}
    {#if ui.tarefa !== null}{#key ui.tarefa}<Detalhe id={ui.tarefa} />{/key}{/if}
    {#if ui.espera}<OQueEspera />{/if}
    {#if ui.ajuda}<Ajuda />{/if}
    {#if ui.compromisso}{#key ui.compromisso}<JanelaDoCompromisso dados={ui.compromisso} />{/key}{/if}
    {#if ui.nova}<Formulario rascunho={ui.nova} />{/if}
    {#if quadro.minutos}<Sessao minutos={quadro.minutos} olhando={cheia && noQuadro} />{/if}
{/if}
{#if !ui.janelas.length}<Avisos />{/if}
