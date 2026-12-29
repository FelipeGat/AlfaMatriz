import { despesas } from '../despesas/estado.svelte';
import { dias, somarDias } from '../dias';
import { emReais, somaDe } from '../financeiro/lancamentos.svelte';
import { PorPeriodo, type Pedido } from '../financeiro/periodo.svelte';
import { emCentavos, reais } from '../funil/formato';
import { receitas } from '../receitas/estado.svelte';
import { achatar, plural } from '../texto';
import { ui } from '../ui.svelte';
import type { DoCaixa, Movimento } from './tipos';

export const TIPOS_DE_CONTA = [['corrente', 'Conta corrente'], ['poupanca', 'Poupança'], ['cartao', 'Cartão'], ['caixa', 'Dinheiro em caixa']] as const;
export const tipoDaConta = (t: string) => TIPOS_DE_CONTA.find((x) => x[0] === t)?.[1] ?? t;
export const FILTROS: Record<string, string> = { entrada: 'Só o que entrou', saida: 'Só o que saiu', acerto: 'Só os acertos' };

/** "−R$ 5.154,44". O `|| 0` tira o sinal do zero: somar nada e inverter dá -0, que sairia "−R$ 0". */
export const falado = (c: number) => reais(c || 0).replace('-', '−');
export const comSinal = (c: number) => (c > 0 ? '+' : '') + falado(c);
/** O saldo que a pessoa escreveu: aceita o sinal, porque a conta pode estar no vermelho. */
export function lerSaldo(texto: string): number | null | undefined {
    const [, menos, resto] = /^\s*(?:r\$)?\s*([-−]?)(.*)$/is.exec(texto)!;
    const v = emCentavos(resto!);
    if (menos) return v ? -v : undefined;
    return v;
}

export interface Grupo { mes: string; itens: Movimento[]; soma: number }

/** As contas, o saldo e o que entrou e saiu. */
class Caixa extends PorPeriodo<DoCaixa> {
    criando = $state(false);
    /** A conta que a pessoa vai acertar. */
    acertando = $state<number | null>(null);

    constructor() {
        super('caixa', 'o Caixa', ['conta', 'tipo']);
        if (ui.tela === 'caixa') this.pedido = this.doEndereco();
    }
    protected override arrumar(p: Pedido): Pedido {
        return { ...p, tipo: p.tipo && p.tipo in FILTROS ? p.tipo : undefined, conta: Number(p.conta) > 0 ? p.conta : undefined };
    }
    protected override sair() { this.criando = false; this.acertando = null; }

    contas = $derived(this.dados?.contas ?? []);
    ativas = $derived(this.contas.filter((c) => c.ativa));
    conta = (id: number) => this.contas.find((c) => c.id === id);
    escolhida = $derived(this.conta(Number(this.pedido.conta)));
    escolher = (id: number) => this.filtrar({ conta: this.escolhida?.id === id ? undefined : String(id) });
    acertar(id = (this.escolhida?.ativa ? this.escolhida : this.ativas[0])?.id) { this.acertando = id ?? null; }

    /** O que há em todas as contas ativas. */
    total = $derived(this.ativas.reduce((n, c) => n + c.saldo, 0));
    saldo = $derived(this.escolhida?.saldo ?? this.total);
    previsto = $derived(this.total + (this.dados?.adiante.a_receber ?? 0) - (this.dados?.adiante.a_pagar ?? 0));
    /** Por quantos dias o dinheiro cobre as despesas, na média dos últimos três meses. */
    folga = $derived.by(() => {
        const gasto = this.dados?.adiante.gasto_por_mes ?? 0;
        return this.total > 0 && gasto > 0 ? Math.floor((this.total * 30) / gasto) : null;
    });
    /** No vermelho porque só se lançou o que saiu: ninguém disse quanto já havia. */
    semComeco = $derived(this.ativas.filter((c) => c.saldo < 0 && !c.acertada));

    /** O saldo de uma conta no fim de um dia, e se já havia algum lançamento até ele. */
    noDia(conta: number, dia: string) {
        const ate = (this.dados?.dias ?? []).filter((d) => d.conta === conta && d.dia <= dia);
        return { saldo: somaDe(ate), comecou: ate.length > 0 };
    }
    /** O saldo no fim de cada dia, dos últimos seis meses ou desde o começo. Lançamento com dia adiante leva a linha até ele: o saldo já o conta. */
    linha = $derived.by(() => {
        const daqui = new Set(this.escolhida ? [this.escolhida.id] : this.ativas.map((c) => c.id));
        const mudou = new Map<string, number>();
        for (const d of this.dados?.dias ?? []) if (daqui.has(d.conta)) mudou.set(d.dia, (mudou.get(d.dia) ?? 0) + d.valor);
        const quando = [...mudou.keys()];
        const primeiro = quando[0];
        if (!primeiro) return [];
        // Um mês no mínimo: dois pontos não desenham uma linha.
        const comeco = [somarDias(this.hoje, -182), [somarDias(primeiro, -1), somarDias(this.hoje, -30)].sort()[0]!].sort()[1]!;
        let saldo = 0;
        for (const [dia, v] of mudou) if (dia < comeco) saldo += v;
        return dias(comeco, [this.hoje, quando.at(-1)!].sort()[1]!).map((dia) => ({ dia, saldo: (saldo += mudou.get(dia) ?? 0) }));
    });

    #textos = $derived.by(() => new Map((this.dados?.itens ?? []).map((m) => [m.id, achatar([m.descricao, m.origem?.nome, this.conta(m.conta)?.nome, reais(Math.abs(m.valor)), emReais(Math.abs(m.valor))].filter(Boolean).join('\n'))])));
    /** O que a conta e a busca escolhem. */
    #recorte = $derived.by(() => (this.dados?.itens ?? []).filter((m) => (!this.pedido.conta || String(m.conta) === this.pedido.conta) && this.achou(this.#textos.get(m.id)!)));
    entradas = $derived(this.#recorte.filter((m) => m.tipo === 'entrada'));
    saidas = $derived(this.#recorte.filter((m) => m.tipo === 'saida'));
    itens = $derived.by(() => {
        const { tipo } = this.pedido;
        if (tipo === 'entrada') return this.entradas;
        if (tipo === 'saida') return this.saidas;
        return tipo ? this.#recorte.filter((m) => m.tipo === 'ajuste' || m.tipo === 'transferencia') : this.#recorte;
    });
    trocarTipo = (tipo: string) => this.filtrar({ tipo: this.pedido.tipo === tipo ? undefined : tipo });
    grupos = $derived.by((): Grupo[] => {
        const meses = new Map<string, Movimento[]>();
        for (const m of this.itens) {
            const mes = m.data.slice(0, 7);
            if (!meses.has(mes)) meses.set(mes, []);
            meses.get(mes)!.push(m);
        }
        return [...meses].map(([mes, itens]) => ({ mes, itens, soma: somaDe(itens) }));
    });
    contexto = $derived(this.itens.length ? plural(this.itens.length, 'lançamento', 'lançamentos') : '');

    /** A receita ou a despesa que gerou o lançamento, no mês em que foi paga. */
    abrirOrigem(m: Movimento) {
        const { tela, id } = m.origem!;
        const mes = m.data.slice(0, 7);
        (tela === 'receitas' ? receitas : despesas).ir({ ver: String(id), mes: mes === this.atual ? undefined : mes });
        ui.tela = tela;
    }
}

export const caixa = new Caixa();
