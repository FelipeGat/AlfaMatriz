<script lang="ts">
    import { slide } from 'svelte/transition';
    import { emCentavos, reais } from '../funil/formato';
    import Escolha from '../monitor/Escolha.svelte';
    import { contar, produtos } from './estado.svelte';
    import type { Produto } from './tipos';

    let { p, fechar }: { p: Produto; fechar: () => void } = $props();
    let jeito = $state<'fechado' | 'unidade' | 'misto'>('fechado');
    let d = $state({ nome: '', revenda: '', base: '', inclusas: '', excedente: '', limite: '', inicio: produtos.hoje, fim: '' });
    let indo = $state(false);
    let base = $derived(emCentavos(d.base));
    let excedente = $derived(emCentavos(d.excedente));
    const numero = (t: string) => (/^\d+$/.test(t.trim()) ? Number(t) : null);
    /** O que vai gravado, conforme o jeito de cobrar. */
    let preco = $derived({
        base: jeito === 'unidade' ? 0 : base ?? null,
        inclusas: jeito === 'fechado' ? numero(d.limite) : jeito === 'unidade' ? 0 : numero(d.inclusas) ?? 0,
        excedente: jeito === 'fechado' ? null : excedente ?? null,
        limite: numero(d.limite),
    });
    /** Um exemplo com números de verdade diz mais que a explicação da regra. */
    let exemplo = $derived.by(() => {
        if (preco.base === null || (jeito !== 'fechado' && preco.excedente === null)) return '';
        const n = Math.min(preco.limite ?? Infinity, jeito === 'misto' ? (preco.inclusas ?? 0) + 3 : 10);
        const valor = preco.base + Math.max(0, n - (preco.inclusas ?? 0)) * (preco.excedente ?? 0);
        return `Exemplo: com ${contar(n, p.unidade)}, a revenda paga ${reais(valor)} por mês.`;
    });
    async function salvar(e: SubmitEvent) {
        e.preventDefault();
        if (indo) return;
        indo = true;
        const deu = await produtos.mandar('POST', `${p.id}/precos`, { nome: d.nome, revenda: Number(d.revenda) || null, inicio: d.inicio, fim: d.fim || null, ...$state.snapshot(preco) });
        indo = false;
        if (deu) fechar();
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
    const nota = 'mt-1.5 text-[12.5px] leading-[1.45]';
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

{#snippet dinheiro(chave: 'base' | 'excedente', nome: string, valor: number | null | undefined)}
    <div><label for="{uid}-{chave}" class={rotulo}>{nome}</label><input id="{uid}-{chave}" type="text" inputmode="decimal" bind:value={d[chave]} required autocomplete="off" placeholder="99,90" aria-invalid={valor === undefined} class="{campo} tabular">
        {#if valor === undefined}<p role="alert" class="{nota} text-crit">Escreva assim: 99 ou 99,90.</p>{/if}</div>
{/snippet}

<form data-novo-preco onsubmit={salvar} transition:slide={{ duration: 140 }} class="rounded-lg border border-line bg-canvas p-3.5">
    <div class="flex"><Escolha nome="Como cobra" opcoes={[['fechado', 'Valor fechado'], ['unidade', 'Por unidade'], ['misto', 'Os dois']]} valor={jeito} escolher={(v) => (jeito = v)} /></div>
    <p class="{nota} text-ink-mute">{jeito === 'fechado' ? 'Um preço só, até o limite de unidades.' : jeito === 'unidade' ? 'Cada unidade ativa custa o mesmo.' : 'Um preço com algumas unidades incluídas, e um valor para cada uma a mais.'}</p>
    <div class="mt-4 grid sm:grid-cols-2 gap-x-3 gap-y-4">
        <div><label for="{uid}-nome" class={rotulo}>Nome deste preço</label><input id="{uid}-nome" type="text" bind:value={d.nome} required maxlength="255" autocomplete="off" placeholder="Start" {@attach (el) => el.focus()} class={campo}></div>
        <div><label for="{uid}-revenda" class={rotulo}>Vale para</label><select id="{uid}-revenda" bind:value={d.revenda} class={campo}><option value="">Todas as revendas</option>{#each produtos.dados!.revendas as r (r.id)}<option value={String(r.id)}>{r.nome}</option>{/each}</select></div>
        {#if jeito !== 'unidade'}{@render dinheiro('base', 'Preço por mês, em reais', base)}{/if}
        {#if jeito === 'misto'}<div><label for="{uid}-inclusas" class={rotulo}>Unidades incluídas</label><input id="{uid}-inclusas" type="number" min="0" bind:value={() => d.inclusas, (v) => (d.inclusas = String(v ?? ''))} required class="{campo} tabular"></div>{/if}
        {#if jeito !== 'fechado'}{@render dinheiro('excedente', jeito === 'misto' ? 'Por unidade a mais, em reais' : 'Preço por unidade, em reais', excedente)}{/if}
        <div><label for="{uid}-limite" class={rotulo}>Vai até quantas unidades</label><input id="{uid}-limite" type="number" min="1" bind:value={() => d.limite, (v) => (d.limite = String(v ?? ''))} placeholder="Sem limite" class="{campo} tabular"></div>
        <div class="grid grid-cols-2 gap-3 {jeito === 'misto' ? '' : 'sm:col-span-2'}">
            <div><label for="{uid}-inicio" class={rotulo}>Vale desde</label><input id="{uid}-inicio" type="date" bind:value={d.inicio} required class={campo}></div>
            <div><label for="{uid}-fim" class={rotulo}>Vale até</label><input id="{uid}-fim" type="date" bind:value={d.fim} min={d.inicio} class={campo}></div>
        </div>
    </div>
    <div class="mt-4 flex flex-wrap items-center justify-end gap-2">
        <p role="status" class="min-w-0 flex-1 basis-[220px] max-sm:basis-full text-[12.5px] leading-[1.45] text-ink-dim">{exemplo}</p>
        <button type="button" onclick={fechar} disabled={indo} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Cancelar</button>
        <button type="submit" disabled={indo} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{indo ? 'Gravando…' : 'Cadastrar preço'}</button>
    </div>
</form>
