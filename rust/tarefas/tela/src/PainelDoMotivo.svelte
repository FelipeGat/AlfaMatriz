<script lang="ts">
    import { colados, IMAGENS, POR_VEZ, preparar } from './arquivos';
    import Icone from './Icone.svelte';
    import { movimento, type Pendente } from './movimento.svelte';
    import { quadro } from './quadro.svelte';
    import { ui } from './ui.svelte';

    let { p }: { p: Pendente } = $props();
    let r = $derived(p.receita);
    let lugar = $state<HTMLFormElement>();
    let recusas = $state<string[]>([]);
    const id = $props.id();

    let miniaturas = $derived(p.imagens.map((arquivo) => ({ arquivo, url: URL.createObjectURL(arquivo) })));
    $effect(() => {
        const antigas = miniaturas;
        return () => antigas.forEach((m) => URL.revokeObjectURL(m.url));
    });
    $effect(() => {
        lugar?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
        lugar?.querySelector<HTMLElement>('textarea, select, button[type=submit]')?.focus({ preventScroll: true });
    });

    async function acrescentar(arquivos: File[]) {
        const x = await preparar(arquivos, p.imagens, { aceite: IMAGENS, maximo: POR_VEZ });
        p.imagens = [...p.imagens, ...x.aceitos];
        recusas = x.recusas;
    }
    function colar(e: ClipboardEvent) {
        // Com outra janela por cima, o que se cola é de lá.
        if (lugar?.closest('dialog')?.id !== ui.janelas.at(-1)) return;
        const arquivos = r.imagens && !p.enviando ? colados(e) : [];
        if (!arquivos.length) return;
        e.preventDefault();
        acrescentar(arquivos);
    }
    const ENTREGA = [
        ['feito', 'O que foi feito', 'obrigatório', 'O que mudou, para quem vai testar…', 3],
        ['testar', 'Como testar', 'obrigatório', 'Os passos no staging…', 3],
        ['pr', 'PR e commits', 'opcional', 'Link do PR, hashes…', 2],
    ] as const;
    const rotulo = 'font-mono text-[9.5px] uppercase tracking-[0.08em] text-ink-faint';
    const caixa = 'block w-full rounded-[5px] bg-input text-ink text-[12px] max-md:text-[16px] focus:ring-0';
    let borda = $derived(`border: 1px solid rgb(var(--${r.cor}) / 0.4)`);
</script>

<svelte:window onpaste={colar} />

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
<form bind:this={lugar} data-motivo onclick={(e) => e.stopPropagation()}
      onsubmit={(e) => { e.preventDefault(); movimento.confirmar(); }}
      class="mt-[10px] p-[10px] rounded-[5px] border border-l-2 cursor-default text-left"
      style="background: rgb(var(--{r.cor}) / calc(var(--tint-alpha) / 2)); border-color: rgb(var(--{r.cor}) / 0.4); border-left-color: rgb(var(--{r.cor}))">
    <div class="flex items-center gap-2">
        <span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{r.cor}))"></span>
        <p class="flex-1 min-w-0 text-[12.5px] text-ink">{r.verbo}
            <strong class="font-semibold" style="color: rgb(var(--{r.cor}))">{r.rotulo}</strong></p>
        <button type="button" onclick={() => (movimento.pendente = null)} title="Cancelar" aria-label="Cancelar"
                class="shrink-0 h-5 w-5 max-md:h-11 max-md:w-11 max-md:-m-3 rounded-badge flex items-center justify-center text-ink-mute transition hover:text-ink">
            <span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>
    </div>
    <p class="mt-1.5 text-[11.5px] leading-[1.45] text-ink-dim">{r.porque}</p>

    {#if r.campo}
        <textarea bind:value={p.texto} rows="2" placeholder={r.exemplo} aria-label={r.campo === 'versao' ? 'Versão' : r.exemplo}
                  class="{caixa} mt-2 px-[9px] py-[7px] leading-[1.45] resize-y" style={borda}></textarea>
    {/if}
    {#if r.entrega}
        <div class="mt-2 flex flex-col gap-2">
            {#each ENTREGA as [chave, nome, exigencia, exemplo, linhas] (chave)}
                <div>
                    <label for="{id}-{chave}" class="flex items-baseline gap-2 mb-[5px] {rotulo}">
                        <span class="flex-1 min-w-0 truncate">{nome}</span><span class="shrink-0">{exigencia}</span></label>
                    <textarea id="{id}-{chave}" bind:value={p[chave]} rows={linhas} placeholder={exemplo}
                              class="{caixa} px-[9px] py-[7px] leading-[1.45] resize-y" style={borda}></textarea>
                </div>
            {/each}
        </div>
    {/if}
    {#if r.imagens}
        <div class="mt-2">
            {#if miniaturas.length}
                <div class="mb-1.5 grid grid-cols-4 gap-1.5">
                    {#each miniaturas as m (m.url)}
                        <div class="relative aspect-[4/3] rounded-[5px] border border-line bg-surface overflow-hidden">
                            <img src={m.url} alt={m.arquivo.name} class="h-full w-full object-cover">
                            <button type="button" onclick={() => (p.imagens = p.imagens.filter((a) => a !== m.arquivo))}
                                    title="Tirar da devolução" aria-label="Tirar {m.arquivo.name} da devolução"
                                    class="absolute top-1 right-1 h-5 w-5 rounded-badge flex items-center justify-center text-white transition hover:brightness-125"
                                    style="background: rgb(0 0 0 / 0.55)"><span class="h-[11px] w-[11px]"><Icone nome="fechar" peso={1.9} /></span></button>
                        </div>
                    {/each}
                </div>
            {/if}
            <label class="inline-flex h-[26px] max-md:h-11 px-2.5 rounded-control border border-btn-line items-center gap-1.5 text-[12px] font-medium
                          text-ink-dim cursor-pointer transition hover:text-ink focus-within:ring-2 focus-within:ring-brand">
                <span class="h-[13px] w-[13px]"><Icone nome="clipe" /></span>Anexar imagens
                <input type="file" multiple accept={IMAGENS} class="sr-only"
                       onchange={(e) => { acrescentar([...e.currentTarget.files ?? []]); e.currentTarget.value = ''; }}>
            </label>
            <p class="mt-1.5 text-[11.5px] leading-[1.45] text-ink-faint">Print cola com <strong class="font-semibold text-ink-mute">Ctrl+V</strong>, aqui mesmo.</p>
            {#each recusas as frase (frase)}<p role="alert" class="mt-1.5 text-[11.5px] leading-[1.45] text-crit break-words">{frase}</p>{/each}
        </div>
    {/if}
    {#if r.pessoa}
        <div class="mt-2">
            <label for="{id}-pessoa" class="block mb-[5px] {rotulo}">{r.pessoa}</label>
            <select id="{id}-pessoa" bind:value={p.pessoa} class="{caixa} h-[30px] max-md:h-11 py-0" style={borda}>
                <option value="">— sem apontar —</option>
                {#each quadro.time as u (u.id)}<option value={String(u.id)}>{u.nome}</option>{/each}
            </select>
        </div>
    {/if}
    {#if r.aprovacao}
        <label class="mt-2 flex items-center gap-[7px] min-h-[24px] text-[11.5px] text-ink-dim cursor-pointer">
            <input type="checkbox" bind:checked={p.aprovado} class="h-[14px] w-[14px] rounded-[3px] bg-input border-btn-line text-brand focus:ring-0">
            Validado no staging</label>
    {/if}
    <div class="mt-2 flex flex-col gap-[7px]">
        {#if !r.entrega && r.campo}
            <p class="font-mono text-[9.5px] uppercase tracking-[0.08em]" style="color: rgb(var(--{p.falta ? 'warn' : 'ink-faint'}))">{r.obrigatorio ? 'obrigatório' : 'opcional'}</p>
        {/if}
        <button type="submit" disabled={p.falta || p.enviando}
                class="w-full h-[30px] max-md:h-11 px-2.5 rounded-[5px] text-[12px] font-semibold whitespace-nowrap transition disabled:cursor-not-allowed"
                style={p.falta || p.enviando
                    ? 'background: var(--line); color: rgb(var(--ink-faint))'
                    : `background: rgb(var(--${r.cor})); color: rgb(var(--on-brand))`}>{p.enviando ? 'Enviando…' : r.acao}</button>
    </div>
</form>
