<script lang="ts">
    import { tick, untrack } from 'svelte';
    import { puxao } from './puxao.svelte';
    import { agenda, corDe, nomes, pedacos, quando, ultimoDia, viraANoite } from './compromissos.svelte';
    import { comoHora, dias, minutos, porExtenso, semanaCurta } from './dias';
    import PrazoNoDia from './PrazoNoDia.svelte';
    import { quadro } from './quadro.svelte';
    import { hora } from './texto';
    import { ui } from './ui.svelte';

    // O expediente cabe inteiro na janela, como no Outlook; madrugada e noite ficam a uma rolagem.
    const [ABRE, FECHA] = [7, 19];
    const HORAS = Array.from({ length: 23 }, (_, i) => i + 1);

    let rolagem: HTMLDivElement;
    let cabeca: HTMLDivElement;
    let altura = $state(48);
    let colunas = $derived(dias(agenda.faixa.de, agenda.faixa.ate).map((dia) => ({ dia, hoje: dia === agenda.hoje, prazos: agenda.prazos.get(dia) ?? [], ...agenda.blocos(dia) })));
    let previa = $derived(puxao.previa && pedacos(puxao.previa));
    let agora = $derived(minutos(hora(quadro.agora)));
    let solta = $state('');

    const medir = () => (altura = Math.max(28, Math.floor((rolagem.clientHeight - cabeca.offsetHeight - 14) / (FECHA - ABRE))));
    $effect(() => {
        untrack(medir);
        // A folga é do rótulo das 7h, que fica meio texto acima da linha.
        tick().then(() => {
            rolagem.scrollTop = ABRE * altura - 12;
            // Sem espaço para os sete dias, abre no dia que se procura.
            const coluna = rolagem.querySelector<HTMLElement>(`[data-dia="${untrack(() => agenda.em)}"]`);
            if (coluna && rolagem.scrollWidth > rolagem.clientWidth) rolagem.scrollLeft = coluna.offsetLeft - 56;
        });
        const olho = new ResizeObserver(medir);
        olho.observe(rolagem);
        return () => olho.disconnect();
    });

    function marcarAqui(e: MouseEvent & { currentTarget: HTMLElement }, dia: string) {
        if (!quadro.eu.agenda.incluir) return;
        const y = e.clientY - e.currentTarget.getBoundingClientRect().top;
        // Meia hora mais perto de onde se clicou, sem passar da última do dia.
        const min = Math.min(1410, Math.max(0, Math.round((y / altura) * 2) * 30));
        agenda.novo({ data: dia, hora: comoHora(min) });
    }
    const fundo = 'background: linear-gradient(var(--board), var(--board)), rgb(var(--canvas))';
    const coluna = 'flex-1 basis-0 min-w-[104px] border-l border-line';
</script>

<div bind:this={rolagem} data-semana class="min-h-0 flex-1 max-md:flex-none max-md:h-[calc(100dvh-230px)] max-md:min-h-[420px] overflow-auto rounded-panel border border-line bg-board" style="--hora: {altura}px">
    <div class="min-w-[860px]">
        <div bind:this={cabeca} class="sticky top-0 z-20" style={fundo}>
            <div class="flex border-b border-line">
                <div class="sticky left-0 z-10 w-14 shrink-0" style={fundo}></div>
                {#each colunas as c (c.dia)}
                    <button type="button" data-dia={c.dia} onclick={() => (agenda.dia = c.dia)} aria-label={porExtenso(c.dia)} aria-current={c.hoje ? 'date' : undefined}
                            class="{coluna} max-md:min-h-11 flex items-center justify-center gap-1.5 px-2 py-1.5 transition hover:bg-chip">
                        <span class="text-[12px] {c.hoje ? 'font-semibold text-brand-text' : 'text-ink-mute'}">{semanaCurta(c.dia)}</span>
                        <span class="flex h-6 min-w-6 items-center justify-center rounded-full px-1 tabular text-[13px] font-semibold {c.hoje ? 'bg-brand text-on-brand' : 'text-ink'}">{Number(c.dia.slice(8))}</span></button>
                {/each}
            </div>
            <div class="flex border-b border-line">
                <div class="sticky left-0 z-10 flex w-14 shrink-0 items-center justify-end pr-1.5 text-[11px] text-ink-mute" style={fundo}>Prazos</div>
                {#each colunas as c (c.dia)}
                    <div role="list" aria-label="Prazos de {porExtenso(c.dia)}" class="{coluna} flex max-h-[112px] min-h-[30px] flex-col gap-0.5 overflow-y-auto p-1 transition-colors {solta === c.dia ? 'bg-brand/20' : c.hoje ? 'bg-brand/[0.04]' : ''}"
                         ondragover={(e) => { e.preventDefault(); solta = c.dia; }} ondragleave={() => (solta = '')}
                         ondrop={(e) => { e.preventDefault(); solta = ''; agenda.levarPrazo(Number(e.dataTransfer?.getData('text/plain')), c.dia); }}>
                        {#each c.prazos as i (i.chave)}<PrazoNoDia item={i} />{/each}
                    </div>
                {/each}
            </div>
        </div>
        <div class="flex">
            <div class="sticky left-0 z-10 w-14 shrink-0" style={fundo} aria-hidden="true">
                <div class="relative" style="height: calc(var(--hora) * 24)">
                    {#each HORAS as h (h)}<span class="absolute right-1.5 -translate-y-1/2 font-mono text-[10px] {h >= ABRE && h <= FECHA ? 'text-ink-mute' : 'text-ink-faint'}" style="top: calc(var(--hora) * {h})">{comoHora(h * 60)}</span>{/each}
                </div>
            </div>
            {#each colunas as c (c.dia)}
                <!-- Pelo teclado, marca-se pelo botão de cima ou abrindo o dia. -->
                <!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_static_element_interactions -->
                <div data-horas={c.dia} class="relative {coluna} {c.hoje ? 'bg-brand/[0.04]' : ''} {quadro.eu.agenda.incluir ? 'cursor-cell' : ''}" style="height: calc(var(--hora) * 24)" onclick={(e) => marcarAqui(e, c.dia)}>
                    <div class="pointer-events-none absolute inset-x-0 top-0 bg-ink/[0.035]" style="height: calc(var(--hora) * {ABRE})"></div>
                    <div class="pointer-events-none absolute inset-x-0 bottom-0 bg-ink/[0.035]" style="height: calc(var(--hora) * {24 - FECHA})"></div>
                    {#each HORAS as h (h)}
                        <div class="pointer-events-none absolute inset-x-0 border-t border-rule" style="top: calc(var(--hora) * {h})"></div>
                        <div class="pointer-events-none absolute inset-x-0 border-t border-dashed border-rule opacity-60" style="top: calc(var(--hora) * {h - 0.5})"></div>
                    {/each}
                    {#each c.blocos as b (b.c.id)}
                        {const cor = $derived(corDe(b.c))}
                        {const alto = $derived(((b.fim - b.inicio) / 60) * altura)}
                        {const mexe = $derived(agenda.mexe(b.c))}
                        <button type="button" data-compromisso={b.c.id} onclick={(e) => { e.stopPropagation(); ui.compromisso = b.c; }} title="{b.c.titulo} · {quando(b.c, c.dia)}{b.c.pessoas.length ? ` · ${nomes(b.c.pessoas)}` : ''}"
                                onpointerdown={(e) => puxao.pegar(e, b.c, c.dia, rolagem, '[data-horas]', { horas: true, topo: () => cabeca.offsetHeight })}
                                class="group absolute {mexe ? 'cursor-grab' : 'cursor-pointer'} {puxao.c?.id === b.c.id && !puxao.copia ? 'opacity-40' : ''} flex min-h-[16px] flex-col items-stretch justify-start overflow-hidden rounded-ctl px-1.5 py-0.5 text-left transition hover:z-[5] hover:brightness-110 focus-visible:z-[5]"
                                style="top: {(b.inicio / 1440) * 100}%; height: calc({((b.fim - b.inicio) / 1440) * 100}% - 1px);
                                       left: calc({b.coluna} * (100% - 4px) / {b.colunas} + 2px); width: calc((100% - 4px) / {b.colunas} - 2px);
                                       background: linear-gradient(rgb(var(--{cor}) / var(--agenda-bloco-alpha)), rgb(var(--{cor}) / var(--agenda-bloco-alpha))), rgb(var(--panel));
                                       border: 1px solid rgb(var(--{cor}) / 0.5); border-left: 3px solid rgb(var(--{cor}))">
                            <!-- O título ganha a segunda linha, e as pessoas a delas, quando a altura deixa. -->
                            <span class="shrink-0 text-[11.5px] font-semibold text-ink {alto < 34 ? 'truncate leading-[13px]' : alto < 60 ? 'truncate leading-tight' : 'line-clamp-2 break-words leading-tight'}">{b.c.titulo}{#if alto < 34}<span class="font-normal text-ink-dim">{` · ${b.c.hora}`}</span>{/if}</span>
                            {#if alto >= 34}<span class="shrink-0 truncate tabular text-[11px] leading-tight text-ink-dim">{quando(b.c, c.dia)}</span>{/if}
                            {#if alto >= 48 && b.c.pessoas.length}<span class="min-h-0 truncate text-[11px] leading-tight text-ink-dim">{nomes(b.c.pessoas)}</span>{/if}
                            {#if mexe}
                                {#if !viraANoite(b.c) || c.dia === b.c.data_fim}<span data-puxa="horas" class="absolute inset-x-0 bottom-0 flex h-[7px] cursor-ns-resize items-center justify-center"><span class="h-[3px] w-5 max-w-[40%] rounded-full opacity-0 transition-opacity group-hover:opacity-100" style="background: rgb(var(--{cor}))"></span></span>{/if}
                                {#if !viraANoite(b.c) && c.dia === ultimoDia(b.c)}<span data-puxa="dias" class="absolute inset-y-0 right-0 flex w-[8px] cursor-ew-resize items-center justify-center"><span class="h-5 max-h-[60%] w-[3px] rounded-full opacity-0 transition-opacity group-hover:opacity-100" style="background: rgb(var(--{cor}))"></span></span>{/if}
                            {/if}
                        </button>
                    {/each}
                    {#each c.restos as r (r.inicio)}
                        <button type="button" data-resto onclick={(e) => { e.stopPropagation(); agenda.dia = c.dia; }} title="Mais {r.quantos} neste horário. Abre o dia"
                                class="absolute min-h-[16px] flex items-start justify-center overflow-hidden rounded-ctl border border-btn-line bg-panel pt-0.5 tabular text-[11.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand"
                                style="top: {(r.inicio / 1440) * 100}%; height: calc({((r.fim - r.inicio) / 1440) * 100}% - 1px); left: calc({r.colunas - 1} * (100% - 4px) / {r.colunas} + 2px); width: calc((100% - 4px) / {r.colunas} - 2px)">+{r.quantos}</button>
                    {/each}
                    {#each previa?.filter((p) => p.dia === c.dia) ?? [] as p (p.dia)}
                        {const cor = $derived(corDe(puxao.previa!))}
                        <div data-previa class="pointer-events-none absolute inset-x-[2px] z-[7] min-h-[16px] overflow-hidden rounded-ctl px-1.5 py-0.5 shadow-lg"
                             style="top: {(p.inicio / 1440) * 100}%; height: calc({((p.fim - p.inicio) / 1440) * 100}% - 1px); border: 1.5px dashed rgb(var(--{cor}));
                                    background: linear-gradient(rgb(var(--{cor}) / var(--agenda-bloco-alpha)), rgb(var(--{cor}) / var(--agenda-bloco-alpha))), rgb(var(--panel) / 0.85)">
                            <span class="block truncate tabular text-[11.5px] font-semibold leading-[13px] text-ink">{quando(puxao.previa!, c.dia)}</span>
                            <span class="block truncate text-[11px] leading-tight text-ink-dim">{puxao.previa!.titulo}</span>
                        </div>
                    {/each}
                    {#if c.hoje}
                        <div data-agora class="pointer-events-none absolute inset-x-0 z-[6] border-t-2 border-crit" style="top: {(agora / 1440) * 100}%"><span class="absolute -left-1 -top-1 h-1.5 w-1.5 rounded-full bg-crit"></span></div>
                    {/if}
                </div>
            {/each}
        </div>
    </div>
</div>
