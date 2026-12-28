<script lang="ts">
    import Icone, { type Desenho } from './Icone.svelte';
    import Marca from './Marca.svelte';
    import MenuMover from './MenuMover.svelte';
    import { filtros } from './filtros.svelte';
    import { fazer } from './recados.svelte';
    import { arrasto } from './arrasto.svelte';
    import { movimento } from './movimento.svelte';
    import PainelDoMotivo from './PainelDoMotivo.svelte';
    import { quadro } from './quadro.svelte';
    import Realce from './Realce.svelte';
    import { conversas } from './salas.svelte';
    import { concluirCabe, destinos, motivoParaNaoMover, pedeVeredito, podeValidar } from './regras';
    import { data, dataEHora, diaEMes, diaIso, duracao, nomeCurto, primeiroNome, PRIORIDADES } from './texto';
    import { ui } from './ui.svelte';
    import type { EtapaNaTela, Tarefa } from './tipos';

    let { tarefa: t, etapa }: { tarefa: Tarefa; etapa: EtapaNaTela } = $props();

    let prioridade = $derived(PRIORIDADES[t.prioridade]);
    let grave = $derived(t.prioridade === 'alta' || t.prioridade === 'critica');
    let responsavel = $derived(quadro.nome(t.responsavel));
    let criador = $derived(quadro.nome(t.criada_por));
    let sistema = $derived(quadro.sistema(t.sistema));
    let examinador = $derived(quadro.nome(t.apontado));
    let noAr = $derived(t.etapa === 'em_producao');

    let naEtapa = $derived(quadro.agora - t.entrou_em);
    let tempo = $derived(duracao(naEtapa));
    let idade = $derived.by((): keyof typeof TEMPO => {
        const limite = etapa.horas_ate_envelhecer;
        if (limite === null) return 'normal';
        const horas = naEtapa / 3600;
        return horas >= limite * 2 ? 'critico' : horas >= limite ? 'atencao' : 'normal';
    });
    const TEMPO = {
        normal: 'background: var(--chip); color: rgb(var(--ink-mute))',
        atencao: 'background: rgb(var(--warn) / var(--tint-alpha)); color: rgb(var(--warn))',
        critico: 'background: rgb(var(--warn)); color: rgb(var(--on-brand))',
    };

    let borda = $derived(grave ? `rgb(var(--${prioridade.cor}))` : t.prioridade === 'nao_definida' ? 'var(--btn-line)' : t.prioridade === 'media' ? 'rgb(var(--brand) / 0.4)' : 'rgb(var(--good) / 0.45)');
    let hoje = $derived(diaIso(quadro.agora));
    const corDaData = (d: string) => (d < hoje && !noAr ? 'font-semibold text-crit' : 'text-ink-dim');
    let rotuloDoExame = $derived(noAr ? 'Validação com' : t.etapa === 'em_staging' ? 'Teste com' : 'Revisão com');

    let fechou = $derived(!!t.subtarefas && t.subtarefas.feitos === t.subtarefas.total);
    let empacada = $derived(!!t.pergunta && t.pergunta.rodada >= 3);
    let vaga = $derived(!examinador && !noAr);
    let ha = $derived(t.bloqueio ? duracao(quadro.agora - t.bloqueio.em) : '');
    let corDoVeredito = $derived(t.veredito?.aprovado ? 'good' : 'retorno');

    let mexe = $derived(quadro.eu.editar && !t.arquivada);
    let para = $derived(destinos(t));
    let menuAberto = $derived(ui.menu === t.id);
    let motivoAberto = $derived(movimento.pendente?.id === t.id && ui.tarefa !== t.id);
    let escrevendo = $state<'resposta' | 'reprovacao' | null>(null);
    let texto = $state('');
    let enviando = $state(false);
    let achado = $derived(filtros.achadoEm(t));
    let previa = $derived(conversas.previas[t.id]);
    let t3 = $derived(conversas.t3[t.id]);
    let novas = $derived(conversas.novas.get(t.id) ?? 0);

    function escrever(o: 'resposta' | 'reprovacao' | null) {
        escrevendo = o;
        texto = '';
    }
    async function enviar(caminho: string, corpo: object) {
        if (enviando) return;
        enviando = true;
        if (await fazer('POST', caminho, corpo)) escrever(null);
        enviando = false;
    }
    const focar = (el: HTMLElement) => el.focus();

    let inicio = { x: 0, y: 0 };
    function clicar(e: MouseEvent, parte: 'tarefa' | 'conversa' = 'tarefa') {
        // Selecionar texto e soltar um arrasto também acabam em clique.
        // Pelo teclado (`detail` zero) não há ponteiro para comparar.
        if (arrasto.acabouDeSoltar || (e.detail && Math.hypot(e.clientX - inicio.x, e.clientY - inicio.y) >= 4)) return;
        ui.abrir(t.id, parte);
    }
    const parar = (e: Event) => e.stopPropagation();
    const pequeno = 'h-[26px] max-md:h-11 rounded-tile border text-[11.5px] font-semibold transition disabled:opacity-50';
    const icone = 'h-5 w-5 max-md:h-9 max-md:w-9 rounded-badge border flex items-center justify-center transition';
</script>

{#snippet escrita(cor: string, exemplo: string, acao: string, mandar: () => void)}
    <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
    <form class="mt-[7px] cursor-default" onclick={parar} onsubmit={(e) => { e.preventDefault(); if (texto.trim()) mandar(); }}>
        <textarea bind:value={texto} {@attach focar} rows="2" required placeholder={exemplo} aria-label={exemplo}
                  onkeydown={(e) => { if (e.key === 'Escape') { e.stopPropagation(); escrever(null); } }}
                  class="block w-full px-[9px] py-[7px] rounded-tile bg-input border text-ink text-[12px] max-md:text-[16px] leading-[1.45] resize-y focus:ring-0"
                  style="border-color: rgb(var(--{cor}))"></textarea>
        <div class="mt-1.5 flex gap-1.5">
            <button type="button" onclick={() => escrever(null)} class="{pequeno} shrink-0 px-2.5 border-btn-line text-ink-dim hover:bg-chip">Cancelar</button>
            <button type="submit" disabled={enviando || !texto.trim()} class="{pequeno} flex-1 border-transparent text-on-brand hover:opacity-90"
                    style="background: rgb(var(--{cor}))">{enviando ? 'Enviando…' : acao}</button>
        </div>
    </form>
{/snippet}

{#snippet tarja(cor: string, icone: Desenho, rotulo: string, texto: string | null | undefined, destravar = false)}
    <div class="mt-2 px-[9px] py-[7px] rounded-tile border-l-2" style="background: var({cor === 'ink-mute' ? '--chip' : `--${cor}-tint`}); border-color: rgb(var(--{cor}))">
        <div class="flex items-center gap-1.5" style="color: rgb(var(--{cor}))">
            <span class="h-3 w-3 shrink-0"><Icone nome={icone} peso={1.9} /></span>
            <span class="flex-1 min-w-0 font-mono text-[10.5px] font-semibold caixa-frase tracking-caps truncate">{rotulo}</span>
            {#if destravar}
                <button type="button" onclick={(e) => { parar(e); movimento.destravar(t.id); }} title="Destravar tarefa" aria-label="Destravar tarefa"
                        class="shrink-0 h-5 w-5 max-md:h-9 max-md:w-9 rounded-badge border flex items-center justify-center transition hover:bg-chip"
                        style="border-color: var(--bloqueio-line)"><span class="h-[11px] w-[11px]"><Icone nome="destravar" peso={1.9} /></span></button>
            {/if}
        </div>
        {#if texto}
            <p class="mt-1 text-[11.5px] leading-[1.4] text-ink line-clamp-2 break-words" title={texto}>{texto}</p>
        {/if}
    </div>
{/snippet}

{#snippet contagem(icone: Desenho, texto: string | number, titulo: string, cor = 'ink-mute')}
    <span class="shrink-0 flex items-center gap-[3px] tabular text-[10px]" title={titulo} style="color: rgb(var(--{cor}))">
        <span class="h-[11px] w-[11px]"><Icone nome={icone} peso={1.9} /></span>{texto}
    </span>
{/snippet}

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
<article data-tarefa={t.id} onclick={(e) => clicar(e)} onpointerdown={(e) => (inicio = { x: e.clientX, y: e.clientY })} title={mexe ? motivoParaNaoMover(t) : null} data-acabou-de-mudar={quadro.mudaram.has(t.id) ? '' : null}
         class="rounded-[5px] p-[10px] cursor-pointer has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-brand bg-card-quadro shadow-card {grave ? 'border-2' : 'border'}
                {t.prioridade === 'nao_definida' ? 'border-dashed' : ''} {ui.selecionado === t.id ? 'ring-1 ring-brand' : ''}"
         data-prioridade={t.prioridade} style="border-color: {borda}">

    <div class="flex items-start gap-2">
        <p data-card-titulo title={t.titulo} class="min-w-0 flex-1 line-clamp-3 break-words text-[13.5px] font-medium leading-[1.35] text-ink">
            <span class="font-mono text-[11.5px] font-semibold text-ink-dim">#{t.id}</span>
            {#if t.subtarefas}
                <span class="inline-flex items-center gap-[3px] align-middle tabular text-[10px]"
                      style="color: rgb(var(--{fechou ? 'good' : 'warn'}))"
                      title="{t.subtarefas.feitos} de {t.subtarefas.total} subtarefas encerradas{fechou ? '' : ' · esta tarefa não encerra antes'}">
                    <span class="h-[11px] w-[11px]"><Icone nome="lista" /></span>{t.subtarefas.feitos}/{t.subtarefas.total}
                </span>
            {/if}
            <!-- Elemento corrido, e não <button>: botão vira bloco, empurra o título para baixo do número e escapa do corte em 3 linhas. -->
            <span role="button" tabindex="0" class="focus-visible:outline-none"
                  onkeydown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); ui.abrir(t.id); } }}><Realce texto={t.titulo} termo={filtros.termo} /></span>
        </p>
        {#if t.tipo !== 'desenvolvimento'}
            <span class="shrink-0 px-1.5 py-0.5 rounded-badge bg-chip text-ink-mute font-mono text-[10.5px] font-semibold caixa-frase tracking-caps">
                {t.tipo === 'bug' ? 'Bug' : 'Oper.'}</span>
        {/if}
        <span class="shrink-0 px-1.5 py-0.5 rounded-badge font-mono text-[10.5px] font-semibold caixa-frase tracking-caps"
              data-selo-prioridade={t.prioridade}>{prioridade.rotulo}</span>
    </div>

    {#if t.resumo}
        <p data-card-detalhe class="mt-[5px] text-[12px] leading-[1.4] text-ink-mute truncate" title={t.resumo}><Realce texto={t.resumo} termo={filtros.termo} /></p>
    {/if}

    {#if achado}
        <p data-achado class="mt-[5px] flex items-center gap-1.5 text-[11.5px] leading-[1.4] text-brand-text"><span class="h-3 w-3 shrink-0"><Icone nome="busca" peso={1.9} /></span>Achado {achado}</p>
    {/if}

    <p data-card-detalhe class="mt-[5px] flex items-baseline gap-2 text-[11.5px] leading-[1.4] text-ink-faint"
       title="Criada {criador ? `por ${criador} ` : ''}em {dataEHora(t.criada_em)}">
        <span class="min-w-0 flex-1 truncate">{criador ? `Criada por ${nomeCurto(criador)}` : `Criada em ${data(t.criada_em)}`}</span>
        {#if criador}<span class="shrink-0">{data(t.criada_em)}</span>{/if}
    </p>

    {#if t.prazo || t.combinado_para || t.tem_cliente}
        <p class="mt-[5px] flex flex-wrap gap-x-3 text-[11.5px] leading-[1.4]">
            {#if t.prazo}<span class="whitespace-nowrap {corDaData(t.prazo)}" title="Prazo do time">Prazo {diaEMes(t.prazo)}</span>{/if}
            {#if t.combinado_para}
                <span class="whitespace-nowrap {corDaData(t.combinado_para)}" title="Prazo combinado com o cliente">Cliente {diaEMes(t.combinado_para)}</span>
            {:else if t.tem_cliente}
                <span class="whitespace-nowrap text-ink-faint">Sem prazo combinado</span>
            {/if}
        </p>
    {/if}

    {#if t.pergunta}
        <div class="mt-2 px-[9px] py-[7px] rounded-tile border-l-2" style="background: var(--pergunta-tint); border-color: rgb(var(--pergunta))">
            <div class="flex items-center gap-1.5 text-pergunta">
                <span class="h-3 w-3 shrink-0"><Icone nome="duvida" peso={1.9} /></span>
                <span class="flex-1 min-w-0 font-mono text-[10.5px] font-semibold caixa-frase tracking-caps truncate">Aguardando resposta</span>
                <span class="shrink-0 tabular text-[9.5px] text-ink-mute">{duracao(quadro.agora - t.pergunta.em)}</span>
            </div>
            <div class="mt-1 flex items-center gap-1.5">
                <span class="flex-1 min-w-0 text-[12px] font-semibold text-ink truncate">{quadro.nome(t.pergunta.para) ?? 'alguém'}</span>
                <span class="shrink-0 px-[5px] py-px rounded-badge tabular text-[9px] font-semibold whitespace-nowrap"
                      style={empacada ? 'background: rgb(var(--pergunta)); color: rgb(var(--on-brand))' : 'background: var(--chip); color: rgb(var(--ink-mute))'}>
                    {t.pergunta.rodada}ª rodada</span>
            </div>
            {#if t.pergunta.texto}
                <p class="mt-1 text-[11.5px] leading-[1.4] text-ink line-clamp-2 break-words" title={t.pergunta.texto}>{t.pergunta.texto}</p>
            {/if}
            {#if empacada}
                <p class="mt-[5px] font-mono text-[10px] caixa-frase tracking-caps text-pergunta">considere devolver para correção</p>
            {/if}
            {#if mexe && t.pergunta.para === quadro.eu.id}
                {#if escrevendo === 'resposta'}
                    {@render escrita('pergunta', 'Sua resposta…', 'Enviar resposta', () => enviar(`api/conversas/${t.id}`, { texto: texto.trim() }))}
                {:else}
                    <button type="button" onclick={(e) => { parar(e); escrever('resposta'); }}
                            class="{pequeno} mt-[7px] w-full border-pergunta text-pergunta hover:bg-pergunta/10">Responder</button>
                {/if}
            {/if}
        </div>
    {/if}

    {#if t.mae}
        <div class="mt-2 flex items-center gap-1.5 px-[9px] py-[7px] rounded-tile border-l-2 border-line bg-chip">
            <span class="h-3 w-3 shrink-0 text-ink-faint"><Icone nome="subtarefa" peso={1.9} /></span>
            <p class="flex-1 min-w-0 text-[12px] leading-[1.4] truncate text-ink-mute" title="Subtarefa de #{t.mae.id} · {t.mae.titulo}">
                <span class="font-mono text-[11px] text-ink-faint">#{t.mae.id}</span> {t.mae.titulo}</p>
        </div>
    {/if}

    {#if etapa.e_portao}
        <div class="mt-2 px-[9px] py-[7px] rounded-tile border-l-2 text-[12px] leading-[1.4]"
             style={vaga ? 'background: var(--chip); border-color: rgb(var(--ink-faint))' : 'background: var(--exame-tint); border-color: rgb(var(--exame))'}>
            <div class="flex items-center gap-1.5">
                <span class="h-3 w-3 shrink-0 {vaga ? 'text-ink-faint' : 'text-exame'}"><Icone nome={vaga ? 'user-plus' : 'eye'} peso={1.9} /></span>
                <p class="flex-1 min-w-0 truncate {vaga ? 'text-ink-mute' : 'text-exame'}">
                    {#if examinador}
                        {rotuloDoExame} <span class="font-semibold text-ink">{examinador}</span>
                    {:else if noAr}
                        No ar, ninguém apontado para validar
                    {:else}
                        Ninguém apontado para {t.etapa === 'em_revisao' ? 'revisar' : 'validar'}
                    {/if}
                </p>
            </div>
            {#if noAr && t.versao}
                <p class="mt-1 font-mono text-[10.5px] text-ink-mute truncate" title="Versão que subiu para produção">{t.versao}</p>
            {/if}
        </div>
    {/if}

    {#if t.retorno}{@render tarja('retorno', 'voltou', t.retorno.rotulo, t.retorno.motivo)}{/if}
    {#if t.arquivada}{@render tarja('ink-mute', 'arquivo', `Arquivada · ${t.arquivada.rotulo}`, t.arquivada.nota)}{/if}
    {#if t.bloqueio}
        {@render tarja('bloqueio', 'cadeado', ha === 'agora' ? 'Bloqueada agora' : `Bloqueada há ${ha}`, t.bloqueio.motivo, mexe)}
    {/if}

    {#if t.veredito && !t.bloqueio}
        <div class="mt-2 flex items-center gap-1.5 px-[9px] py-[7px] rounded-tile border-l-2"
             style="background: var(--{corDoVeredito}-tint); border-color: rgb(var(--{corDoVeredito})); color: rgb(var(--{corDoVeredito}))">
            <span class="h-3 w-3 shrink-0"><Icone nome={t.veredito.aprovado ? 'certo' : 'alerta'} peso={1.9} /></span>
            <p class="flex-1 min-w-0 text-[12px] leading-[1.4] truncate">
                {noAr ? 'Produção' : 'Staging'} {t.veredito.aprovado ? 'aprovad' : 'reprovad'}{noAr ? 'a' : 'o'}
                <span class="text-ink-mute">por {quadro.nome(t.veredito.por) ?? 'alguém'}</span></p>
        </div>
    {:else if mexe && pedeVeredito(t) && podeValidar(t)}
        {#if escrevendo === 'reprovacao'}
            {@render escrita('retorno', `O que falhou ${noAr ? 'em produção' : 'no staging'}…`, `Reprovar ${noAr ? 'no ar' : 'staging'}`,
                () => enviar(`api/tarefas/${t.id}/veredito`, { aprovado: false, nota: texto.trim() }))}
        {:else}
            <div class="mt-2 flex gap-1.5">
                <button type="button" disabled={enviando} onclick={(e) => { parar(e); enviar(`api/tarefas/${t.id}/veredito`, { aprovado: true }); }}
                        class="{pequeno} flex-1 hover:bg-chip" style="border-color: var(--good-line); color: rgb(var(--good))">Aprovar {noAr ? 'no ar' : 'staging'}</button>
                <button type="button" onclick={(e) => { parar(e); escrever('reprovacao'); }}
                        class="{pequeno} shrink-0 px-2.5 hover:bg-chip" style="border-color: var(--retorno-line); color: rgb(var(--retorno))">Reprovar</button>
            </div>
        {/if}
    {/if}

    <!-- A pergunta em aberto já mostra o texto dela logo acima. -->
    {#if previa && !t.pergunta}
        <button type="button" data-card-detalhe data-card-previa onclick={(e) => { parar(e); clicar(e, 'conversa'); }} title="Abrir a conversa"
                class="block mt-[7px] w-full max-md:min-h-11 text-left text-[11.5px] leading-[1.4] hover:text-ink transition {novas ? 'text-ink' : 'text-ink-mute'}">
            <span class="line-clamp-2 break-words"><span class="font-semibold">{previa.autor === quadro.eu.id ? 'Você' : primeiroNome(quadro.nome(previa.autor) ?? 'Alguém')}:</span> {previa.texto}</span>
            {#if novas}<span class="tabular font-semibold text-brand-text">{novas} {novas === 1 ? 'nova' : 'novas'}</span>{/if}
        </button>
    {/if}

    {#if t3}
        <!-- Arrastar pelo botão levaria o link, e não o card. -->
        <a href={t3} target="_blank" rel="noopener noreferrer" draggable="false" data-conversa-t3 onclick={parar} title="Abrir a conversa desta tarefa no T3"
           class="{pequeno} mt-2 flex w-full items-center justify-center gap-1.5 border-btn-line text-ink-dim hover:bg-chip hover:text-ink">
            <span class="h-3 w-3 shrink-0"><Icone nome="abrir-fora" peso={1.9} /></span>Abrir conversa</a>
    {/if}

    <div data-card-rodape class="mt-[9px] pt-[9px] border-t border-rule flex items-center gap-[7px]">
        <Marca {sistema} />
        <span class="flex-1 min-w-[56px] text-[11.5px] truncate {responsavel ? 'text-ink-mute' : 'text-ink-faint'}"
              title={responsavel ?? 'Sem responsável'}>{responsavel ? nomeCurto(responsavel) : 'Sem responsável'}</span>
        <!-- Selo que não cabe quebra para uma linha que não aparece: some inteiro, nunca pela metade. -->
        <div class="min-w-0 shrink h-[19px] flex flex-wrap items-center justify-end gap-x-2 overflow-hidden">
            <span title="Na etapa desde {dataEHora(t.entrou_em)}" style={TEMPO[idade]}
                  class="shrink-0 px-1.5 py-0.5 rounded-badge tabular text-[10px] font-semibold">{tempo}</span>
            {#if t.itens}
                {@render contagem('certo', `${t.itens.feitos}/${t.itens.total}`, `${t.itens.feitos} de ${t.itens.total} itens concluídos`,
                    t.itens.feitos === t.itens.total ? 'good' : 'ink-mute')}
            {/if}
            {#if t.comentarios}{@render contagem('balao', t.comentarios, `${t.comentarios} comentário${t.comentarios === 1 ? '' : 's'}`)}{/if}
            {#if t.anexos}{@render contagem('clipe', t.anexos, `${t.anexos} anexo${t.anexos === 1 ? '' : 's'}`)}{/if}
        </div>
        {#if mexe}
            <div class="shrink-0 flex items-center gap-1">
                {#if !t.bloqueio}
                    <button type="button" onclick={(e) => { parar(e); ui.menu = null; movimento.pedir(t, 'bloqueio'); }} title="Bloquear tarefa" aria-label="Bloquear tarefa"
                            class="{icone} border-line text-ink-mute hover:text-bloqueio hover:border-bloqueio-line">
                        <span class="h-[11px] w-[11px]"><Icone nome="cadeado" peso={1.9} /></span></button>
                {/if}
                {#if concluirCabe(t)}
                    <button type="button" onclick={(e) => { parar(e); ui.menu = null; movimento.pedir(t, 'concluida'); }} title="Concluir tarefa" aria-label="Concluir tarefa"
                            class={icone} style="border-color: var(--good-line); background: var(--good-tint); color: rgb(var(--good))">
                        <span class="h-[11px] w-[11px]"><Icone nome="check" peso={2.2} /></span></button>
                {/if}
                {#if para.length}
                    <button type="button" onclick={(e) => { parar(e); ui.menu = menuAberto ? null : t.id; }} title="Mover de etapa · atalho M" aria-label="Mover de etapa" aria-expanded={menuAberto}
                            class="{icone} {menuAberto ? 'border-brand/50 text-brand-text' : 'border-btn-line text-ink-faint hover:text-brand'}">
                        <span class="h-[11px] w-[11px] transition-transform duration-150 {menuAberto ? 'rotate-180' : ''}"><Icone nome="seta" peso={2} /></span></button>
                {/if}
            </div>
        {/if}
    </div>
    {#if motivoAberto && movimento.pendente}
        <PainelDoMotivo p={movimento.pendente} />
    {:else if menuAberto}
        <MenuMover tarefa={t} fechar={() => (ui.menu = null)} />
    {/if}
</article>
