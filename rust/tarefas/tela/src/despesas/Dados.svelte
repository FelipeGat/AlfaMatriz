<script lang="ts">
    import type { Snippet } from 'svelte';
    import Campo from '../carteira/Campo.svelte';
    import Quadro from '../carteira/Quadro.svelte';
    import { comEste, emReais, opcoesDe } from '../financeiro/lancamentos.svelte';
    import type { Nome } from '../financeiro/tipos';
    import { emCentavos, reais } from '../funil/formato';
    import { avisar, frase } from '../recados.svelte';
    import { despesas } from './estado.svelte';
    import type { Despesa, Recorrente } from './tipos';

    /** A ficha da despesa e a da recorrente. `solto`: se o valor e a conta ainda mudam. `datas`: o que só uma delas tem. */
    let { x, edita, solto = edita, salvar, datas }: { x: Despesa | Recorrente; edita: boolean; solto?: boolean; salvar: (corpo: object) => Promise<boolean>; datas: Snippet } = $props();
    let fornecedores = $state.raw<Nome[] | null>(null);
    $effect(() => { if (edita) despesas.listas().then((l) => (fornecedores = l), (e) => avisar(`Não consegui trazer os fornecedores: ${frase(e)}`, true)); });
    const numero = (chave: string) => (v: string | null) => salvar({ [chave]: Number(v) || null });
    async function mudarValor(v: string | null) {
        const n = emCentavos(v ?? '');
        if (n) return salvar({ valor: n });
        avisar('Escreva o valor assim: 199 ou 199,90.', true);
        return false;
    }
    let centros = $derived(comEste((despesas.dados?.centros ?? []).filter((c) => c.ativa), despesas.centro(x.centro)));
</script>

<Quadro>
    <Campo rotulo={'dia' in x ? 'Valor por mês' : 'Valor'} valor={emReais(x.valor)} mostrar={(t) => { const n = emCentavos(t); return n ? reais(n) : t; }} salvar={mudarValor} edita={solto} exemplo="199,90" />
    {@render datas()}
    <Campo rotulo="Conta de onde sai" valor={x.conta ? String(x.conta) : null} opcoes={opcoesDe(comEste(despesas.ativas, despesas.conta(x.conta)), 'Escolher na baixa')} salvar={numero('conta')} edita={solto} />
    <Campo rotulo="Forma de pagamento" valor={x.forma} salvar={(v) => salvar({ forma: v })} {edita} exemplo="PIX, boleto…" mostrar={(t) => t.charAt(0).toUpperCase() + t.slice(1)} />
    <Campo rotulo="Fornecedor" valor={x.fornecedor ? String(x.fornecedor.id) : null} falado={x.fornecedor?.nome} opcoes={opcoesDe(comEste(fornecedores ?? [], x.fornecedor), 'Nenhum')} salvar={numero('fornecedor')} edita={edita && !!fornecedores} />
    <Campo rotulo="Categoria" valor={x.categoria ? String(x.categoria) : null} opcoes={[['', 'Nenhuma']]} grupos={despesas.categorias(x.categoria)} salvar={numero('categoria')} {edita} />
    {#if despesas.temCentros}<Campo rotulo="Centro de custo" valor={x.centro ? String(x.centro) : null} opcoes={opcoesDe(centros, 'Nenhum')} salvar={numero('centro')} {edita} casas="col-span-6" />{/if}
</Quadro>
