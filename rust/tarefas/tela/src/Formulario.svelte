<script lang="ts">
    import { untrack } from 'svelte';
    import { comArquivos, pedir } from './api';
    import { avisar, frase } from './recados.svelte';
    import { colados, POR_VEZ, preparar, TUDO } from './arquivos';
    import Icone from './Icone.svelte';
    import Modal from './Modal.svelte';
    import { mostrarCard } from './movimento.svelte';
    import OpcoesDeSistema from './OpcoesDeSistema.svelte';
    import { quadro } from './quadro.svelte';
    import { PRIORIDADES, tamanho, TIPOS } from './texto';
    import type { Parecida, Tipo } from './tipos';
    import { ui, type Rascunho } from './ui.svelte';

    let { rascunho }: { rascunho: Rascunho } = $props();
    // O rascunho só dá o ponto de partida: o que a pessoa digita é dela.
    const inicial = untrack(() => rascunho);
    const { mae } = inicial;
    let c = $state({
        titulo: inicial.titulo ?? '', resumo: inicial.resumo ?? '', tipo: (mae?.tipo ?? '') as Tipo | '', prioridade: 'media',
        sistema: String(mae?.sistema ?? ''), responsavel: '', prazo: inicial.prazo ?? '', defeito_quem: '', defeito_quando: '',
        pedido_por: '', combinado: '' as '' | 'sim' | 'nao', combinado_para: '',
    });
    let itens = $state<string[]>([]);
    let novoItem = $state('');
    let comItens = $state(false);
    let anexos = $state.raw<File[]>([]);
    let recusas = $state<string[]>([]);
    let enviando = $state(false);
    let erro = $state('');
    let descartar = $state(false);
    let parecidas = $state.raw<Parecida[]>([]);

    const antes = untrack(() => JSON.stringify(c));
    let mexido = $derived(JSON.stringify(c) !== antes || itens.length > 0 || !!novoItem.trim() || anexos.length > 0);
    let bug = $derived(c.tipo === 'bug');
    let tria = $derived(quadro.eu.triar);
    let miniaturas = $derived(anexos.map((a) => ({ a, url: a.type.startsWith('image/') ? URL.createObjectURL(a) : null })));
    $effect(() => {
        const antigas = miniaturas;
        return () => antigas.forEach((m) => m.url && URL.revokeObjectURL(m.url));
    });
    $effect(() => {
        const q = new URLSearchParams({ titulo: c.titulo.trim(), resumo: c.resumo, ...(c.sistema && { sistema: c.sistema }) });
        if (c.titulo.trim().length < 4) {
            parecidas = [];
            return;
        }
        const desistir = new AbortController();
        const espera = setTimeout(() => {
            pedir<Parecida[]>('GET', `api/parecidas?${q}`, undefined, desistir.signal).then((p) => (parecidas = p)).catch(() => { /* É só um alerta. */ });
        }, 400);
        return () => {
            clearTimeout(espera);
            desistir.abort();
        };
    });

    function fechar() {
        if (enviando) return;
        if (mexido && !descartar) descartar = true;
        else ui.nova = null;
    }
    async function acrescentar(arquivos: File[]) {
        const x = await preparar(arquivos, anexos, { maximo: POR_VEZ });
        anexos = [...anexos, ...x.aceitos];
        recusas = x.recusas;
    }
    function colar(e: ClipboardEvent) {
        const arquivos = enviando ? [] : colados(e);
        if (!arquivos.length) return;
        e.preventDefault();
        acrescentar(arquivos);
    }
    function guardarItem() {
        if (novoItem.trim()) itens.push(novoItem.trim());
        novoItem = '';
    }
    async function salvar(e: SubmitEvent) {
        e.preventDefault();
        if (enviando) return;
        guardarItem();
        enviando = true;
        erro = '';
        const texto = (v: string) => v.trim() || undefined;
        const numero = (v: string) => (v ? Number(v) : undefined);
        const dados = {
            titulo: c.titulo.trim(), resumo: texto(c.resumo), tipo: c.tipo, sistema: numero(c.sistema),
            ...(tria && inicial.etapa ? { etapa: inicial.etapa } : {}),
            ...(tria ? { prioridade: c.prioridade, responsavel: numero(c.responsavel), prazo: texto(c.prazo) } : {}),
            ...(bug ? { defeito_quem: texto(c.defeito_quem), defeito_quando: texto(c.defeito_quando) } : {}),
            ...(mae ? { mae: mae.id } : {
                pedido_por: bug ? undefined : texto(c.pedido_por), combinado: c.combinado,
                combinado_para: c.combinado === 'sim' ? texto(c.combinado_para) : undefined, compromisso: inicial.compromisso,
            }),
            itens: itens.map((i) => i.trim()).filter(Boolean),
        };
        try {
            const r = await pedir<{ id: number; aviso?: string }>('POST', 'api/tarefas', comArquivos(dados, anexos));
            if (r.aviso) avisar(r.aviso);
            ui.nova = null;
            mostrarCard(r.id);
        } catch (x) {
            erro = frase(x);
        }
        enviando = false;
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-ink text-[13.5px] max-md:text-[16px]';
    const rotulo = 'block mb-[5px] text-[12px] font-medium text-ink-dim';
    const secao = 'pt-4 border-t border-rule-strong flex flex-col gap-3';
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
    const EXEMPLO_DO_BUG = 'Descreva o que aconteceu, o que deveria ter acontecido e a mensagem de erro, se houve…';
</script>

<svelte:window onpaste={colar} />

<Modal {fechar} fechaFora={!mexido} rotulo={mae ? 'Nova subtarefa' : 'Nova tarefa'} largura={620}>
    <form onsubmit={salvar} oninput={() => (descartar = false)} class="flex flex-col min-h-0">
        <header class="shrink-0 flex items-center gap-2.5 px-4 py-3 border-b border-line">
            <div class="min-w-0 flex-1"><h2 class="font-display text-[15px] font-semibold">{mae ? 'Nova subtarefa' : 'Nova tarefa'}</h2>
                {#if mae}<p class="mt-0.5 text-[12px] text-ink-mute truncate" title={mae.titulo}>de #{mae.id} · {mae.titulo}</p>{/if}</div>
            <button type="button" onclick={fechar} aria-label="Fechar" class="shrink-0 h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink"><span class="h-4 w-4"><Icone nome="fechar" /></span></button>
        </header>
        <div class="min-h-0 overflow-y-auto overscroll-contain px-4 py-4 flex flex-col gap-3.5">
            <div><label for="{uid}-titulo" class={rotulo}>Título</label>
                <input id="{uid}-titulo" type="text" bind:value={c.titulo} required maxlength="255" {@attach (el) => { if (!inicial.titulo) el.focus(); }} class={campo}></div>
            <div><label for="{uid}-resumo" class={rotulo}>{bug ? 'O que aconteceu' : 'Resumo'}</label>
                <textarea id="{uid}-resumo" bind:value={c.resumo} rows="2" maxlength="500" required={!mae} placeholder={bug ? EXEMPLO_DO_BUG : 'Uma linha do que precisa acontecer…'}
                          class="block w-full min-h-[62px] px-2.5 py-2 rounded-control bg-input border-line text-[13px] max-md:text-[16px] leading-[1.45] resize-y [field-sizing:content]"></textarea></div>
            {#if parecidas.length}
                <div data-parecidas class="px-[11px] py-[9px] rounded-[5px] border border-warn-line bg-warn-tint text-[12px] leading-[1.5] text-ink-dim">
                    <p class="font-medium text-ink">Já existem tarefas parecidas em curso:</p>
                    <ul class="mt-1 space-y-0.5">{#each parecidas as p (p.id)}<li class="break-words"><span class="font-mono text-ink">#{p.id}</span> · {p.titulo} <span class="text-ink-mute">({p.etapa}{p.arquivada ? ', arquivada' : ''} · {quadro.sistema(p.sistema)?.nome ?? 'sem sistema'} · {p.prioridade})</span></li>{/each}</ul>
                    <p class="mt-1 text-ink-mute">Se for o mesmo pedido, comente na tarefa que já existe. Se for outro, é só salvar.</p>
                </div>
            {/if}
            <div class="grid grid-cols-2 gap-3">
                <div><label for="{uid}-tipo" class={rotulo}>Tipo</label>
                    <select id="{uid}-tipo" bind:value={c.tipo} required {@attach (el) => { if (inicial.titulo) el.focus(); }} class={campo}><option value="">— escolha o tipo —</option>{#each Object.entries(TIPOS) as [chave, nome] (chave)}<option value={chave}>{nome}</option>{/each}</select>
                    <p class="mt-1 text-[11.5px] leading-[1.4] text-ink-mute">Operacional fecha direto, sem passar pelos portões.</p></div>
                {#if tria}
                    <div><label for="{uid}-prioridade" class={rotulo}>Prioridade</label>
                        <select id="{uid}-prioridade" bind:value={c.prioridade} class={campo}>{#each Object.entries(PRIORIDADES) as [chave, p] (chave)}<option value={chave}>{p.rotulo}</option>{/each}</select></div>
                {/if}
                <div><label for="{uid}-sistema" class={rotulo}>Sistema</label>
                    <select id="{uid}-sistema" bind:value={c.sistema} required={!mae && (bug || c.tipo === 'desenvolvimento')} class={campo}><option value="">—</option><OpcoesDeSistema sistemas={[...quadro.sistemas.values()].filter((s) => s.ativo)} /></select></div>
                {#if tria}
                    <div><label for="{uid}-responsavel" class={rotulo}>Responsável</label>
                        <select id="{uid}-responsavel" bind:value={c.responsavel} class={campo}><option value="">—</option>{#each quadro.time as p (p.id)}<option value={String(p.id)}>{p.nome}</option>{/each}</select></div>
                    <div><label for="{uid}-prazo" class={rotulo}>Prazo do time</label><input id="{uid}-prazo" type="date" bind:value={c.prazo} class={campo}></div>
                {/if}
            </div>
            {#if bug}
                <fieldset class={secao}>
                    <div><h3 class="text-[13px] font-semibold">Relato do bug</h3><p class="mt-0.5 text-[11.5px] leading-[1.4] text-ink-mute">Sem o caso concreto não dá para investigar. Quem e quando são obrigatórios. O print da tela vai em Anexos, mais abaixo.</p></div>
                    <div class="grid grid-cols-2 gap-3">
                        <div><label for="{uid}-quem" class={rotulo}>Quem</label><input id="{uid}-quem" type="text" bind:value={c.defeito_quem} required maxlength="255" placeholder="Cliente, aluno ou academia" class={campo}></div>
                        <div><label for="{uid}-quando" class={rotulo}>Quando</label><input id="{uid}-quando" type="datetime-local" bind:value={c.defeito_quando} required class={campo}></div>
                    </div>
                </fieldset>
            {/if}
            {#if !mae}
                <div class={secao}>
                    {#if !bug}<div><label for="{uid}-pediu" class={rotulo}>Quem pediu</label><input id="{uid}-pediu" type="text" bind:value={c.pedido_por} required maxlength="255" placeholder="Cliente e pessoa, ou “ideia nossa”" class={campo}></div>{/if}
                    <fieldset><legend class={rotulo}>Prazo combinado com o cliente</legend>
                        <div class="flex flex-wrap items-center gap-x-5 gap-y-1 text-[13px]">
                            <label class="flex h-9 max-md:h-11 items-center gap-2"><input type="radio" value="nao" bind:group={c.combinado} name="{uid}-combinado" required class="text-brand focus:ring-brand bg-input border-btn-line">Sem prazo combinado</label>
                            <label class="flex h-9 max-md:h-11 items-center gap-2"><input type="radio" value="sim" bind:group={c.combinado} name="{uid}-combinado" required class="text-brand focus:ring-brand bg-input border-btn-line">Combinado para</label>
                            {#if c.combinado === 'sim'}<input type="date" bind:value={c.combinado_para} required aria-label="Data combinada com o cliente" class="{campo} !w-auto">{/if}
                        </div></fieldset>
                </div>
            {/if}
            {#if !tria}<p class="px-[11px] py-[9px] rounded-[5px] border border-warn-line bg-warn-tint text-[12px] leading-[1.5] text-ink-dim">Prioridade, responsável e prazo do time são definidos na triagem.</p>{/if}
            <div class={secao}>
                <h3 class="text-[13px] font-semibold">Anexos {#if anexos.length}<span class="tabular font-normal text-[11px] text-ink-mute">{anexos.length}</span>{/if}</h3>
                {#if miniaturas.length}
                    <ul class="flex flex-col gap-1.5">
                        {#each miniaturas as m (m.a)}
                            <li class="flex items-center gap-2.5 p-1 pr-1.5 rounded-[5px] border border-line bg-surface">
                                <span class="shrink-0 h-9 w-12 rounded-badge overflow-hidden bg-chip flex items-center justify-center text-ink-mute">{#if m.url}<img src={m.url} alt="" class="h-full w-full object-cover">{:else}<span class="h-4 w-4"><Icone nome="documento" /></span>{/if}</span>
                                <span class="min-w-0 flex-1 truncate text-[12.5px]" title={m.a.name}>{m.a.name}</span><span class="shrink-0 tabular text-[11px] text-ink-mute">{tamanho(m.a.size)}</span>
                                <button type="button" onclick={() => (anexos = anexos.filter((x) => x !== m.a))} aria-label="Remover {m.a.name}" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:text-crit"><span class="h-3.5 w-3.5"><Icone nome="lixo" /></span></button></li>
                        {/each}
                    </ul>
                {/if}
                <div class="flex flex-wrap items-center gap-2.5">
                    <label class="shrink-0 h-[30px] max-md:h-11 px-2.5 rounded-control border border-btn-line inline-flex items-center gap-1.5 text-[12.5px] font-medium text-ink-dim cursor-pointer hover:text-ink focus-within:ring-2 focus-within:ring-brand"><span class="h-[13px] w-[13px]"><Icone nome="clipe" /></span>Anexar arquivo
                        <input type="file" multiple accept={TUDO} class="sr-only" onchange={(e) => { acrescentar([...e.currentTarget.files ?? []]); e.currentTarget.value = ''; }}></label>
                    <p class="min-w-0 flex-1 text-[11.5px] text-ink-mute">Imagem, PDF, log ou planilha, até 3. Print cola com <strong class="font-semibold">Ctrl+V</strong>, aqui mesmo.</p>
                </div>
                {#each recusas as r (r)}<p role="alert" class="text-[12px] text-crit break-words">{r}</p>{/each}
            </div>
            <div class={secao}>
                {#if !comItens}
                    <button type="button" onclick={() => (comItens = true)} class="self-start inline-flex h-[30px] max-md:h-11 items-center gap-1.5 rounded-control bg-chip px-2.5 text-[12.5px] font-medium text-ink-dim hover:text-ink transition"><span class="h-[14px] w-[14px]"><Icone nome="certo" peso={1.7} /></span>Checklist</button>
                {:else}
                    <h3 class="text-[13px] font-semibold">Checklist</h3>
                    {#if itens.length}<ul class="space-y-1">
                        {#each itens as _, i (i)}
                            <li class="flex items-center gap-2 rounded-control px-1 py-0.5 hover:bg-chip"><input type="text" bind:value={itens[i]} maxlength="255" aria-label="Item {i + 1}" onkeydown={(e) => { if (e.key === 'Enter') e.preventDefault(); }}
                                   class="flex-1 min-w-0 px-0 py-0.5 text-[13px] max-md:text-[16px] !bg-transparent !rounded-none !border-x-0 !border-t-0 !border-b !border-transparent focus:!border-brand">
                                <button type="button" onclick={() => itens.splice(i, 1)} aria-label="Remover item {i + 1}" class="shrink-0 h-7 w-7 max-md:h-11 max-md:w-11 flex items-center justify-center text-ink-mute hover:text-crit"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button></li>
                        {/each}</ul>{/if}
                    <input type="text" bind:value={novoItem} maxlength="255" aria-label="Novo item" placeholder="+ item · Enter para adicionar" {@attach (el) => el.focus()}
                           onkeydown={(e) => { if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); guardarItem(); } }}
                           class="block w-full h-9 max-md:h-11 px-2.5 text-[13px] max-md:text-[16px] placeholder-ink-faint bg-input border border-dashed !border-btn-line !rounded-ctl focus:!border-brand">
                {/if}
            </div>
        </div>
        <footer class="shrink-0 flex flex-wrap items-center justify-end gap-2.5 px-4 py-3 border-t border-line bg-head">
            {#if erro}<p role="alert" class="basis-full text-[12.5px] leading-[1.45] text-crit break-words">{erro}</p>{/if}
            {#if descartar}
                <p role="alert" class="flex-1 text-[12.5px] text-ink-dim">Fechar perde o que você escreveu.</p>
                <button type="button" onclick={() => (ui.nova = null)} class="{botao} border border-crit text-crit hover:bg-crit-tint">Descartar</button>
            {:else}
                <button type="button" onclick={() => (ui.nova = null)} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Cancelar</button>
            {/if}
            <button type="submit" disabled={enviando} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{enviando ? 'Salvando…' : 'Salvar'}</button>
        </footer>
    </form>
</Modal>
