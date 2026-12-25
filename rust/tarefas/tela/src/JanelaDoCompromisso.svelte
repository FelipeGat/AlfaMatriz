<script lang="ts">
    import { untrack } from 'svelte';
    import { agenda, CATEGORIAS, corpoDe, quando, terminaEm } from './compromissos.svelte';
    import { diasEntre, ehDia, minutos } from './dias';
    import CampoDeDuracao from './CampoDeDuracao.svelte';
    import EscolherTarefa from './EscolherTarefa.svelte';
    import Icone from './Icone.svelte';
    import Modal from './Modal.svelte';
    import OpcoesDeSistema from './OpcoesDeSistema.svelte';
    import { quadro } from './quadro.svelte';
    import { fazer, limparRecados } from './recados.svelte';
    import Sinal from './Sinal.svelte';
    import { comLinks, diaEMes, nomeCurto } from './texto';
    import type { Categoria, Compromisso } from './tipos';
    import { ui } from './ui.svelte';

    let { dados }: { dados: Partial<Compromisso> } = $props();
    // Como estava ao abrir: o que a pessoa digita é dela, e não muda porque outro mexeu.
    const inicial = untrack(() => dados);
    const { id } = inicial;
    limparRecados();
    const comeco = inicial.data ?? agenda.hoje;
    const fimInicial = inicial.data_fim && inicial.hora_fim ? { data_fim: inicial.data_fim, hora_fim: inicial.hora_fim } : terminaEm(comeco, inicial.hora ?? '09:00', inicial.duracao_horas ?? 1);
    let c = $state({
        titulo: inicial.titulo ?? '', descricao: inicial.descricao ?? '', categoria: (inicial.categoria ?? 'interna') as Categoria,
        data: comeco, hora: inicial.hora ?? '09:00', ...fimInicial,
        tarefa: inicial.tarefa ?? null, sistema: String(inicial.sistema ?? ''), pessoas: [...(inicial.pessoas ?? [quadro.eu.id])],
    });
    const antes = untrack(() => JSON.stringify(c));
    let mexido = $derived(JSON.stringify(c) !== antes);
    const mexe = id ? agenda.mexe(inicial as Compromisso) : quadro.eu.agenda.incluir;

    // Digitando, a data e a hora passam por valores pela metade: aí não há conta a fazer.
    let valido = $derived(ehDia(c.data) && c.data >= '2000' && c.data < '2101' && !!c.hora);
    let fim = $derived.by(() => {
        if (!valido) return null;
        if (!ehDia(c.data_fim) || c.data_fim < c.data || diasEntre(c.data, c.data_fim) > 366 || !c.hora_fim) return null;
        return c.data_fim > c.data || minutos(c.hora_fim) > minutos(c.hora) ? { data_fim: c.data_fim, hora_fim: c.hora_fim } : null;
    });
    let invertido = $derived(valido && !fim && ehDia(c.data_fim) && !!c.hora_fim && `${c.data_fim}${c.hora_fim}` <= `${c.data}${c.hora}`);
    /** Do começo ao fim, em minutos. */
    let total = $derived(fim ? diasEntre(c.data, fim.data_fim) * 1440 + minutos(fim.hora_fim) - minutos(c.hora) : 0);
    // A última duração que valeu: digitar a data passa por valores sem conta, e ela não pode se perder.
    let dura = $state(untrack(() => total) || 60);
    let porDuracao = $state((inicial.duracao_modo ?? true) && untrack(() => dura) <= 1440);
    let duracaoGravada = $derived({ duracao_modo: porDuracao, duracao_horas: porDuracao ? Math.round((dura / 60) * 100) / 100 : null });
    $effect(() => {
        if (!fim) return;
        const [de, ate] = [c.data, fim.data_fim];
        untrack(() => agenda.cobrir(de, ate));
    });
    let conflitos = $derived(fim ? agenda.conflitos({ data: c.data, hora: c.hora, ...fim }, id) : new Map<number, Compromisso>());
    let carga = $derived(valido ? agenda.carga(c.data, id) : new Map<number, number>());
    let equipe = $derived([...new Set([...agenda.equipe, ...(inicial.pessoas ?? [])])].flatMap((p) => quadro.pessoas.get(p) ?? []));
    let ocupados = $derived(c.pessoas.flatMap((p) => { const outro = conflitos.get(p); return outro ? [{ p, outro }] : []; }));

    let indo = $state(false);
    /** O mesmo compromisso, como está agora no servidor. */
    let atual = $derived(id ? agenda.compromissos.find((x) => x.id === id) : undefined);
    const comparavel = (x: Partial<Compromisso>) => JSON.stringify([x.titulo, x.descricao, x.categoria, x.data, x.hora, x.data_fim, x.hora_fim, x.tarefa, x.sistema, x.pessoas]);
    let mudou = $derived(!indo && !!atual && comparavel(atual) !== comparavel(inicial));

    let desmarcando = $state(false);
    let descartar = $state(false);
    function fechar() {
        if (indo) return;
        if (desmarcando) desmarcando = false;
        else if (mexido && mexe && !descartar) descartar = true;
        else ui.compromisso = null;
    }
    async function mandar(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object) {
        if (indo) return;
        indo = true;
        const deu = await fazer(metodo, caminho, corpo);
        // Sem esperar a notícia ao vivo: se a conexão caiu, a tela ficaria com o que era antes.
        if (deu) await agenda.reler();
        indo = false;
        if (deu) ui.compromisso = null;
    }
    function salvar(e: SubmitEvent) {
        e.preventDefault();
        mandar(id ? 'PUT' : 'POST', `api/agenda/compromissos${id ? `/${id}` : ''}`, corpoDe({ ...c, sistema: Number(c.sistema) || null, ...duracaoGravada }));
    }
    /** Mudou o começo: o término vai junto, com a mesma duração. */
    function comecar(novo: { data?: string; hora?: string }) {
        Object.assign(c, novo);
        if (valido) Object.assign(c, terminaEm(c.data, c.hora, dura / 60));
    }
    function terminar(novo: { data_fim?: string; hora_fim?: string }) {
        Object.assign(c, novo);
        if (total) dura = total;
    }
    function durar(min: number) {
        dura = min;
        if (valido) Object.assign(c, terminaEm(c.data, c.hora, min / 60));
    }
    function trocarModo(modo: boolean) {
        porDuracao = modo;
        // Vários dias não cabem numa duração: volta a uma hora.
        if (modo) durar(dura >= 15 && dura <= 1440 ? dura : 60);
    }
    const alternar = (p: number) => (c.pessoas = c.pessoas.includes(p) ? c.pessoas.filter((x) => x !== p) : [...c.pessoas, p]);
    function duplicar() {
        ui.compromisso = { ...(inicial as Compromisso), ...c, sistema: Number(c.sistema) || null, ...duracaoGravada, id: undefined };
    }
    async function virarTarefa() {
        if (await agenda.virarTarefa(id!)) ui.compromisso = null;
    }
    function abrirTarefa() {
        const tarefa = c.tarefa!;
        ui.compromisso = null;
        ui.abrir(tarefa);
    }

    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-ink text-[13.5px] max-md:text-[16px] disabled:opacity-70';
    const rotulo = 'block mb-[5px] text-[12px] font-medium text-ink-dim';
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
    const leve = 'shrink-0 h-[28px] max-md:h-11 px-2.5 rounded-control bg-chip text-[12.5px] font-medium text-ink-dim transition hover:text-ink';
</script>

<Modal {fechar} fechaFora={!mexido || !mexe} rotulo={id ? 'Compromisso' : 'Novo compromisso'} largura={520}>
    <form onsubmit={salvar} oninput={() => (descartar = false)} class="flex min-h-0 flex-col">
        <header class="shrink-0 flex items-center gap-2 px-4 py-3 border-b border-line">
            <h2 class="min-w-0 flex-1 truncate font-display text-[15px] font-semibold">{!id ? 'Novo compromisso' : mexe ? 'Editar compromisso' : 'Compromisso'}</h2>
            {#if id && quadro.eu.agenda.incluir}<button type="button" onclick={duplicar} title="Abre uma cópia para você trocar o dia" class={leve}>Duplicar</button>{/if}
            <button type="button" onclick={fechar} aria-label="Fechar" class="shrink-0 h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink"><span class="h-4 w-4"><Icone nome="fechar" /></span></button>
        </header>
        <div class="min-h-0 overflow-y-auto overscroll-contain px-4 py-4 flex flex-col gap-4">
            {#if mudou}
                <p role="status" class="flex flex-wrap items-center gap-x-2 rounded-control border border-warn-line bg-warn-tint px-3 py-2 text-[12.5px] text-ink-dim">Alguém mudou este compromisso agora.
                    <button type="button" onclick={() => (ui.compromisso = atual!)} class="font-semibold text-brand-text hover:underline max-md:min-h-11">Ver como ficou</button></p>
            {/if}
            <div><label for="{uid}-titulo" class={rotulo}>Título</label>
                <input id="{uid}-titulo" type="text" bind:value={c.titulo} required maxlength="255" disabled={!mexe} {@attach (el) => { if (!id && !inicial.titulo) el.focus(); }} class={campo}></div>
            <fieldset disabled={!mexe}><legend class={rotulo}>Categoria</legend>
                <div class="flex flex-wrap gap-1.5">
                    {#each Object.entries(CATEGORIAS) as [chave, k] (chave)}
                        {const ligada = $derived(c.categoria === chave)}
                        <button type="button" aria-pressed={ligada} onclick={() => (c.categoria = chave as Categoria)} class="h-[30px] max-md:h-11 flex items-center gap-1.5 rounded-control border px-2.5 text-[12.5px] font-medium transition {ligada ? 'text-ink' : 'border-line text-ink-dim enabled:hover:text-ink'} {!mexe && !ligada ? 'opacity-45' : ''}"
                                style={ligada ? `border-color: rgb(var(--${k.cor})); background: rgb(var(--${k.cor}) / var(--tint-alpha))` : undefined}><span class="h-2 w-2 shrink-0 rounded-full" style="background: rgb(var(--{k.cor}))"></span>{k.rotulo}</button>
                    {/each}
                </div></fieldset>
            {#if c.categoria === 'deploy'}
                <div><label for="{uid}-sistema" class={rotulo}>Sistema</label>
                    <select id="{uid}-sistema" bind:value={c.sistema} disabled={!mexe} class={campo}><option value="">Nenhum sistema</option><OpcoesDeSistema sistemas={[...quadro.sistemas.values()].filter((s) => s.ativo || String(s.id) === c.sistema)} /></select></div>
            {/if}
            <div class="grid grid-cols-[minmax(0,1fr)_116px] gap-x-2 gap-y-4">
                <div><label for="{uid}-data" class={rotulo}>Início</label><input id="{uid}-data" type="date" value={c.data} oninput={(e) => comecar({ data: e.currentTarget.value })} required min="2000-01-01" max="2100-12-31" disabled={!mexe} class={campo}></div>
                <div><label for="{uid}-hora" class="{rotulo} sr-only">Hora de início</label><input id="{uid}-hora" type="time" value={c.hora} oninput={(e) => comecar({ hora: e.currentTarget.value })} required disabled={!mexe} class="{campo} mt-[23px]"></div>
                <div class="col-span-2">
                    <div class="mb-[5px] flex items-center justify-between gap-2">
                        <span class="text-[12px] font-medium text-ink-dim">Término</span>
                        {#if mexe}
                            <div role="group" aria-label="Como dizer o término" class="flex rounded-control border border-line bg-input p-[2px]">
                                {#each [[true, 'Duração'], [false, 'Dia e hora']] as const as [modo, nome] (nome)}
                                    <button type="button" aria-pressed={porDuracao === modo} onclick={() => trocarModo(modo)} class="h-[24px] max-md:h-10 px-2.5 rounded-[5px] text-[12px] font-medium transition {porDuracao === modo ? 'bg-nav-active text-brand-text' : 'text-ink-dim hover:text-ink'}">{nome}</button>
                                {/each}
                            </div>
                        {/if}
                    </div>
                    {#if porDuracao}
                        <div class="flex items-center gap-2.5 text-[13px] text-ink-dim">
                            <CampoDeDuracao min={dura} mudar={durar} parado={!mexe} classe={campo} />
                            {#if fim}<span>termina às <strong class="tabular font-semibold text-ink">{fim.hora_fim}</strong>{fim.data_fim === c.data ? '' : ' do dia seguinte'}</span>{/if}
                        </div>
                    {:else}
                        <div class="grid grid-cols-[minmax(0,1fr)_116px] gap-2">
                            <input type="date" value={c.data_fim} oninput={(e) => terminar({ data_fim: e.currentTarget.value })} required min={c.data} max="2100-12-31" disabled={!mexe} aria-label="Dia do término" class={campo}>
                            <input type="time" value={c.hora_fim} oninput={(e) => terminar({ hora_fim: e.currentTarget.value })} required disabled={!mexe} aria-label="Hora do término" class={campo}>
                        </div>
                        {#if invertido}<p role="alert" class="mt-1.5 text-[12px] text-crit">O término precisa ser depois do início.</p>
                        {:else if fim && fim.data_fim > c.data && fim.hora_fim > c.hora}<p class="mt-1.5 text-[12.5px] text-ink-dim">Todo dia das <strong class="tabular font-semibold text-ink">{c.hora}</strong> às <strong class="tabular font-semibold text-ink">{fim.hora_fim}</strong>, por {diasEntre(c.data, fim.data_fim) + 1} dias.</p>{/if}
                    {/if}
                </div>
            </div>
            <fieldset disabled={!mexe}><legend class={rotulo}>Participantes</legend>
                <div class="flex flex-wrap gap-1.5">
                    {#each equipe as p (p.id)}
                        {const vai = $derived(c.pessoas.includes(p.id))}
                        {const n = $derived(carga.get(p.id) ?? 0)}
                        {const choca = $derived(conflitos.has(p.id))}
                        <button type="button" aria-pressed={vai} onclick={() => alternar(p.id)} title={p.nome} class="h-[32px] max-md:h-11 max-w-full flex items-center gap-1.5 rounded-full border pl-1 pr-3 text-[12.5px] font-medium transition {vai ? (choca ? 'border-warn text-ink' : 'border-brand bg-nav-active text-ink') : `border-line text-ink-dim enabled:hover:text-ink ${mexe ? '' : 'opacity-45'}`}"
                                style={vai && choca ? 'background: var(--warn-tint)' : undefined}>
                            <Sinal v={{ valor: '', rotulo: p.nome, pessoa: p, n: null }} /><span class="min-w-0 truncate">{nomeCurto(p.nome)}</span>
                            {#if choca}<span class="shrink-0 font-semibold text-warn">conflito</span>{:else if n}<span class="shrink-0 font-normal text-ink-mute">{n} no dia</span>{/if}</button>
                    {/each}
                </div>
                {#if ocupados.length}
                    <ul role="status" class="mt-2 flex flex-col gap-0.5 text-[12.5px] text-warn">
                        {#each ocupados.slice(0, 3) as o (o.p)}<li class="break-words">{nomeCurto(quadro.nome(o.p) ?? '')} já tem “{o.outro.titulo}”, {o.outro.data === o.outro.data_fim ? quando(o.outro) : `${diaEMes(o.outro.data)} a ${diaEMes(o.outro.data_fim)}`}.</li>{/each}
                        {#if ocupados.length > 3}<li>E mais {ocupados.length - 3}.</li>{/if}
                    </ul>
                {/if}</fieldset>
            <div><label for="{uid}-detalhes" class={rotulo}>Detalhes</label>
                {#if mexe}<textarea id="{uid}-detalhes" bind:value={c.descricao} rows="2" maxlength="2000" placeholder="Pauta, link da chamada, contexto…"
                          class="block w-full min-h-[62px] max-h-[220px] px-2.5 py-2 rounded-control bg-input border-line text-[13px] max-md:text-[16px] leading-[1.45] resize-y [field-sizing:content]"></textarea>{/if}
                {#if c.descricao && (!mexe || /https?:\/\//i.test(c.descricao))}
                    {const partes = $derived(comLinks(c.descricao))}
                    {#if mexe}<p class="mt-1.5 flex flex-col text-[12.5px]">{#each partes.filter((x) => x.url) as x, i (i)}<a href={x.url} target="_blank" rel="noopener noreferrer" class="truncate max-md:py-2.5 text-brand-text underline underline-offset-2">{x.texto}</a>{/each}</p>
                    {:else}<p class="whitespace-pre-wrap break-words text-[13px] leading-[1.5]">{#each partes as x, i (i)}{#if x.url}<a href={x.url} target="_blank" rel="noopener noreferrer" class="text-brand-text underline underline-offset-2">{x.texto}</a>{:else}{x.texto}{/if}{/each}</p>{/if}
                {:else if !mexe}<p class="text-[13px] text-ink-mute">Sem detalhes.</p>{/if}</div>
            <div>
                <div class="mb-[5px] flex items-center justify-between gap-2"><label for="{uid}-tarefa" class="text-[12px] font-medium text-ink-dim">Tarefa ligada</label>
                    {#if c.tarefa && !quadro.eu.exibicao}<button type="button" onclick={abrirTarefa} disabled={mexido} title={mexido ? 'Salve antes: abrir a tarefa fecha esta janela' : undefined} class="{leve} disabled:opacity-45">Abrir tarefa</button>
                    {:else if id && !inicial.tarefa && mexe && quadro.eu.incluir}<button type="button" onclick={virarTarefa} disabled={mexido} title={mexido ? 'Salve antes de transformar em tarefa' : 'Cria uma tarefa com este título e estes detalhes'} class="{leve} disabled:opacity-45">Virar tarefa</button>{/if}</div>
                <EscolherTarefa id="{uid}-tarefa" bind:escolhida={c.tarefa} titulo={quadro.tarefas.get(c.tarefa ?? 0)?.titulo} parado={!mexe} />
            </div>
            {#if !mexe}<p class="text-[12.5px] text-ink-mute">Só quem marcou este compromisso, ou quem faz triagem, pode alterá-lo.</p>{/if}
        </div>
        <footer class="shrink-0 flex flex-wrap items-center justify-end gap-2.5 px-4 py-3 border-t border-line bg-head max-md:pb-[calc(12px+env(safe-area-inset-bottom))]">
            {#if desmarcando}
                <p role="alert" class="min-w-0 flex-1 text-[12.5px] text-ink">Desmarcar este compromisso?{inicial.pessoas?.some((p) => p !== quadro.eu.id) ? ' Quem participa recebe um aviso.' : ''}</p>
                <button type="button" onclick={() => (desmarcando = false)} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Voltar</button>
                <button type="button" onclick={() => mandar('DELETE', `api/agenda/compromissos/${id}`)} disabled={indo} class="{botao} border border-crit text-crit hover:bg-crit-tint disabled:opacity-60">{indo ? 'Desmarcando…' : 'Desmarcar'}</button>
            {:else}
                {#if descartar}<p role="alert" class="min-w-0 flex-1 text-[12.5px] text-ink-dim">Fechar perde o que você mudou.</p>
                {:else if id && mexe}<button type="button" onclick={() => (desmarcando = true)} class="{botao} mr-auto text-crit hover:bg-crit-tint">Desmarcar</button>{/if}
                <button type="button" onclick={() => (ui.compromisso = null)} class="{botao} border {descartar ? 'border-crit text-crit hover:bg-crit-tint' : 'border-btn-line text-ink-dim hover:text-ink'}">{descartar ? 'Descartar' : mexe ? 'Cancelar' : 'Fechar'}</button>
                {#if mexe}<button type="submit" disabled={indo || invertido} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{indo ? 'Salvando…' : id ? 'Salvar' : 'Marcar'}</button>{/if}
            {/if}
        </footer>
    </form>
</Modal>
