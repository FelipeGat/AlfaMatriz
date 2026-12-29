<script lang="ts">
    import Janela from '../carteira/Janela.svelte';
    import { emReais } from '../financeiro/lancamentos.svelte';
    import { emCentavos } from '../funil/formato';
    import { frase, limparRecados } from '../recados.svelte';
    import { receitas, TIPOS } from './estado.svelte';
    import type { Listas, Rascunho, Tipo } from './tipos';

    let { rascunho }: { rascunho: Rascunho } = $props();
    limparRecados();
    // svelte-ignore state_referenced_locally
    const r = rascunho;
    const id = (n?: number | null) => String(n ?? '');
    let d = $state({
        tipo: (r.tipo ?? 'avulsa') as Tipo, revenda: id(r.revenda), cliente: id(r.cliente), descricao: r.descricao ?? '', valor: r.valor ? emReais(r.valor) : '',
        vencimento: '', competencia: r.competencia ?? '', conta: id(r.conta ?? (receitas.ativas.length === 1 ? receitas.ativas[0]!.id : null)), forma: r.forma ?? '', sistema: id(r.sistema),
    });
    const antes = JSON.stringify($state.snapshot(d));
    let listas = $state.raw<Listas | null>(null);
    let indo = $state(false);
    let erro = $state('');
    receitas.listas().then((l) => (listas = l), (e) => (erro = `Não consegui trazer os clientes e as revendas: ${frase(e)}`));
    let valor = $derived(emCentavos(d.valor));
    let mensal = $derived(d.tipo.startsWith('locacao'));
    // Com cliente escolhido, a revenda é a dele; a pessoa ainda pode mudar.
    function escolherCliente() {
        const c = listas?.clientes.find((x) => id(x.id) === d.cliente);
        if (c?.revenda) d.revenda = id(c.revenda);
    }
    function escolherRevenda() {
        const x = listas?.revendas.find((y) => id(y.id) === d.revenda);
        if (x?.conta && receitas.ativas.some((c) => c.id === x.conta)) d.conta = id(x.conta);
    }
    const fechar = () => (receitas.criando = null);
    async function salvar() {
        if (!valor) return void (erro = 'Diga o valor.');
        indo = true;
        const n = (t: string) => Number(t) || null;
        const x = await receitas.gravar('', { ...$state.snapshot(d), valor, revenda: n(d.revenda), cliente: n(d.cliente), conta: n(d.conta), sistema: n(d.sistema), competencia: d.competencia || null, forma: d.forma || null });
        indo = false;
        erro = x.erro;
        if (erro) return;
        fechar();
        receitas.abrir(x.id!);
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint text-ellipsis';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

{#snippet escolha(chave: 'revenda' | 'cliente' | 'sistema' | 'conta', nome: string, vazio: string, l: { id: number; nome: string }[], mudou?: () => void)}
    <div class="min-w-0"><label for="{uid}-{chave}" class={rotulo}>{nome}</label><select id="{uid}-{chave}" bind:value={d[chave]} onchange={mudou} class={campo}><option value="">{vazio}</option>{#each l as x (x.id)}<option value={String(x.id)}>{x.nome}</option>{/each}</select></div>
{/snippet}

<Janela titulo="Nova receita" mexido={JSON.stringify(d) !== antes} {indo} {erro} largura={600} verbo={['Lançar receita', 'Gravando…']} {fechar} {salvar}>
    <div class="grid sm:grid-cols-2 gap-x-3 gap-y-4">
        <div class="sm:col-span-2"><label for="{uid}-descricao" class={rotulo}>Do que é</label><input id="{uid}-descricao" type="text" bind:value={d.descricao} required maxlength="255" autocomplete="off" placeholder="Implantação e treinamento" {@attach (el) => el.focus()} class={campo}></div>
        <div><label for="{uid}-valor" class={rotulo}>Valor, em reais</label><input id="{uid}-valor" type="text" inputmode="decimal" bind:value={d.valor} required autocomplete="off" placeholder="199,90" aria-invalid={valor === undefined} class="{campo} tabular">
            {#if valor === undefined}<p role="alert" class="mt-1.5 text-[12.5px] text-crit">Escreva assim: 99 ou 99,90.</p>{/if}</div>
        <div><label for="{uid}-vencimento" class={rotulo}>Vence em</label><input id="{uid}-vencimento" type="date" bind:value={d.vencimento} required min="2000-01-01" max="2099-12-31" class={campo}></div>
        {@render escolha('cliente', 'Cliente', 'Nenhum', listas?.clientes ?? [], escolherCliente)}
        {@render escolha('revenda', 'Revenda', 'Nenhuma', listas?.revendas ?? [], escolherRevenda)}
        <div><label for="{uid}-tipo" class={rotulo}>Tipo</label><select id="{uid}-tipo" bind:value={d.tipo} class={campo}>{#each Object.entries(TIPOS) as [v, nome] (v)}<option value={v}>{nome}</option>{/each}</select></div>
        {@render escolha('conta', 'Conta em que vai entrar', 'Escolher na baixa', receitas.ativas)}
        {#if mensal}<div><label for="{uid}-competencia" class={rotulo}>Mês de referência</label><input id="{uid}-competencia" type="month" bind:value={d.competencia} min="2020-01" max="2099-12" placeholder="2026-12" class={campo}></div>{/if}
        {@render escolha('sistema', 'Produto', 'Nenhum', listas?.sistemas ?? [])}
        <div><label for="{uid}-forma" class={rotulo}>Forma de pagamento</label><input id="{uid}-forma" type="text" bind:value={d.forma} maxlength="255" autocomplete="off" placeholder="PIX, boleto, transferência" class={campo}></div>
    </div>
</Janela>
