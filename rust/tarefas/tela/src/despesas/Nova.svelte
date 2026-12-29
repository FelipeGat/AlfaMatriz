<script lang="ts">
    import Janela from '../carteira/Janela.svelte';
    import { fimDoMes, mesFalado, outroMes } from '../faturamento/estado.svelte';
    import { emReais, mesCurto, nomeDoMes } from '../financeiro/lancamentos.svelte';
    import type { Nome } from '../financeiro/tipos';
    import { emCentavos } from '../funil/formato';
    import { frase, limparRecados } from '../recados.svelte';
    import { diaInteiro } from '../texto';
    import { despesas, venceEm } from './estado.svelte';
    import type { Rascunho } from './tipos';

    let { rascunho }: { rascunho: Rascunho } = $props();
    limparRecados();
    // svelte-ignore state_referenced_locally
    const r = rascunho;
    const id = (n?: number | null) => String(n ?? '');
    const unico = (l: { id: number }[]) => (l.length === 1 ? l[0]!.id : null);
    const centros = despesas.dados!.centros.filter((c) => c.ativa);
    let todoMes = $state(!!r.todoMes);
    let d = $state({
        descricao: r.descricao ?? '', valor: r.valor ? emReais(r.valor) : '', vencimento: '', dia: '', inicio: despesas.atual, vezes: '',
        fornecedor: id(r.fornecedor), categoria: id(r.categoria), conta: id(r.conta ?? unico(despesas.ativas)), forma: r.forma ?? '', centro: id(r.centro ?? unico(centros)),
    });
    const antes = JSON.stringify($state.snapshot(d));
    let fornecedores = $state.raw<Nome[]>([]);
    let indo = $state(false);
    let erro = $state('');
    despesas.listas().then((l) => (fornecedores = l), (e) => (erro = `Não consegui trazer os fornecedores: ${frase(e)}`));
    let valor = $derived(emCentavos(d.valor));
    let dia = $derived(Math.trunc(Number(d.dia)));
    let vezes = $derived(Math.trunc(Number(d.vezes)) || 0);
    let ultimo = $derived(vezes > 0 ? outroMes(d.inicio, vezes - 1) : null);
    /** Do ano passado, para o que já vinha se repetindo, até um ano à frente. */
    const meses = Array.from({ length: 25 }, (_, i) => outroMes(despesas.atual, i - 12));
    /** O que acontece ao salvar, dito antes. */
    let aviso = $derived.by(() => {
        if (dia < 1 || dia > 31) return '';
        if (d.inicio > despesas.atual) return `A primeira conta vence em ${diaInteiro(venceEm(d.inicio, dia))}. Ela entra sozinha no dia 1º de ${mesFalado(d.inicio).split(' ')[0]}.`;
        if (ultimo && ultimo < despesas.atual) return `Terminou em ${mesCurto(ultimo)}: nenhuma conta entra na lista. Para uma conta antiga, use Uma vez só.`;
        const vence = venceEm(despesas.atual, dia);
        return `A conta deste mês já entra na lista, com vencimento em ${diaInteiro(vence)}${vence < despesas.hoje ? ': já nasce em atraso. Se este mês já foi pago, comece pelo mês que vem' : ''}.${ultimo === despesas.atual ? ' É a única.' : ' As próximas entram sozinhas, todo dia 1º.'}`;
    });
    const fechar = () => (despesas.criando = null);
    async function salvar() {
        if (!valor) return void (erro = 'Diga o valor.');
        indo = true;
        const n = (t: string) => Number(t) || null;
        const comum = { descricao: d.descricao, valor, fornecedor: n(d.fornecedor), categoria: n(d.categoria), conta: n(d.conta), centro: n(d.centro), forma: d.forma || null };
        const x = todoMes
            ? await despesas.gravar('/recorrentes', { ...comum, dia, inicio: `${d.inicio}-01`, fim: ultimo ? fimDoMes(ultimo) : null })
            : await despesas.gravar('', { ...comum, vencimento: d.vencimento });
        indo = false;
        erro = x.erro;
        if (erro) return;
        fechar();
        if (todoMes) despesas.abrirFixa(x.id!);
        else despesas.abrir(x.id!);
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint text-ellipsis';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

{#snippet escolha(chave: 'fornecedor' | 'conta' | 'centro', nome: string, vazio: string, l: Nome[])}
    <div class="min-w-0"><label for="{uid}-{chave}" class={rotulo}>{nome}</label><select id="{uid}-{chave}" bind:value={d[chave]} class={campo}><option value="">{vazio}</option>{#each l as x (x.id)}<option value={String(x.id)}>{x.nome}</option>{/each}</select></div>
{/snippet}

<Janela titulo="Nova despesa" mexido={JSON.stringify(d) !== antes} {indo} {erro} largura={600} verbo={[todoMes ? 'Cadastrar recorrente' : 'Lançar despesa', 'Gravando…']} {fechar} {salvar}>
    <div role="group" aria-label="Quantas vezes" class="mb-4 grid grid-cols-2 gap-1 rounded-control border border-line bg-input p-1">
        {#each [[false, 'Uma vez só'], [true, 'Todo mês']] as const as [v, nome] (nome)}
            <button type="button" onclick={() => (todoMes = v)} aria-pressed={todoMes === v} class="h-8 max-md:h-11 rounded-badge text-[13px] font-medium transition {todoMes === v ? 'bg-nav-active text-ink' : 'text-ink-mute hover:text-ink'}">{nome}</button>
        {/each}
    </div>
    <div class="grid sm:grid-cols-2 gap-x-3 gap-y-4">
        <div class="sm:col-span-2"><label for="{uid}-descricao" class={rotulo}>Do que é</label><input id="{uid}-descricao" type="text" bind:value={d.descricao} required maxlength="255" autocomplete="off" placeholder={todoMes ? 'Internet do escritório' : 'Conserto do ar-condicionado'} {@attach (el) => el.focus()} class={campo}></div>
        <div><label for="{uid}-valor" class={rotulo}>{todoMes ? 'Valor por mês, em reais' : 'Valor, em reais'}</label><input id="{uid}-valor" type="text" inputmode="decimal" bind:value={d.valor} required autocomplete="off" placeholder="199,90" aria-invalid={valor === undefined} class="{campo} tabular">
            {#if valor === undefined}<p role="alert" class="mt-1.5 text-[12.5px] text-crit">Escreva assim: 99 ou 99,90.</p>{/if}</div>
        {#if todoMes}
            <div><label for="{uid}-dia" class={rotulo}>Vence todo dia</label><input id="{uid}-dia" type="number" inputmode="numeric" bind:value={d.dia} required min="1" max="31" placeholder="10" class="{campo} tabular"></div>
            <div><label for="{uid}-inicio" class={rotulo}>Começa em</label><select id="{uid}-inicio" bind:value={d.inicio} class={campo}>{#each meses as m (m)}<option value={m}>{nomeDoMes(m)}</option>{/each}</select></div>
            <div><label for="{uid}-vezes" class={rotulo}>Quantas vezes</label><input id="{uid}-vezes" type="number" inputmode="numeric" bind:value={d.vezes} min="1" max="600" placeholder="Sem fim" class="{campo} tabular">{#if ultimo}<p class="mt-1.5 text-[12.5px] text-ink-mute">A última é a de {mesCurto(ultimo)}.</p>{/if}</div>
        {:else}<div><label for="{uid}-vencimento" class={rotulo}>Vence em</label><input id="{uid}-vencimento" type="date" bind:value={d.vencimento} required min="2000-01-01" max="2099-12-31" class={campo}></div>{/if}
        {@render escolha('fornecedor', 'Fornecedor', 'Nenhum', fornecedores)}
        <div class="min-w-0"><label for="{uid}-categoria" class={rotulo}>Categoria</label><select id="{uid}-categoria" bind:value={d.categoria} class={campo}><option value="">Nenhuma</option>{#each despesas.categorias(r.categoria ?? null) as [grupo, l] (grupo)}<optgroup label={grupo}>{#each l as x (x.id)}<option value={String(x.id)}>{x.nome}</option>{/each}</optgroup>{/each}</select></div>
        {@render escolha('conta', 'Conta de onde sai', 'Escolher na baixa', despesas.ativas)}
        <div><label for="{uid}-forma" class={rotulo}>Forma de pagamento</label><input id="{uid}-forma" type="text" bind:value={d.forma} maxlength="255" autocomplete="off" placeholder="PIX, boleto, cartão" class={campo}></div>
        {#if centros.length > 1}{@render escolha('centro', 'Centro de custo', 'Nenhum', centros)}{/if}
    </div>
    {#if todoMes && aviso}<p role="status" class="mt-4 text-[12.5px] leading-[1.45] text-ink-dim">{aviso}</p>{/if}
</Janela>
