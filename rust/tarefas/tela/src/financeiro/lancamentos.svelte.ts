import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { diasEntre } from '../dias';
import type { Recorte, Valor } from '../recortes.svelte';
import { achatar, plural } from '../texto';
import { ui } from '../ui.svelte';
import { nomeDoMes, PorPeriodo, type Pedido } from './periodo.svelte';
import type { Lancado, Nome, Pacote } from './tipos';

export { nomeDoMes, type Pedido };
export interface Grupo<T, P> { chave: string; nome: string; cor?: string; nota?: string; itens: T[]; previstas?: P[]; soma: number }

/** O que muda de uma tela para a outra. */
export interface Modo {
    tela: 'receitas' | 'despesas';
    um: string;
    varios: string;
    /** Como o banco chama o que ainda não foi pago. */
    aberto: string;
    /** O que já foi pago: a chave no endereço, o nome do grupo, e o do grupo de quem foi pago em outro mês. */
    quitada: { chave: string; nome: string; outroMes: string };
    /** O que filtra, além da busca e da situação, e o que mais o endereço guarda. */
    filtros: string[];
    outras?: string[];
}

const ANTIGAS: Record<string, string> = { pendente: 'aberta', em_aberto: 'aberta', vencido: 'atraso', cancelado: 'cancelada' };

export const pago = (r: Lancado) => r.valor_pago ?? r.valor;
export const mesCurto = (c: string) => `${c.slice(5, 7)}/${c.slice(0, 4)}`;
export const somaDe = (l: { valor: number }[]) => l.reduce((n, r) => n + r.valor, 0);
export const emReais = (c: number) => (c / 100).toFixed(2).replace('.', ',');
/** "há 48 dias", "vence hoje", "em 3 dias". */
export function quandoVence(dia: string, hoje: string): string {
    const n = diasEntre(hoje, dia);
    if (n === 0) return 'vence hoje';
    if (n === 1) return 'vence amanhã';
    return n > 0 ? `em ${n} dias` : `há ${plural(-n, 'dia', 'dias')}`;
}
export const opcoesDe = (l: Nome[], vazio: string) => [['', vazio], ...l.map((x) => [String(x.id), x.nome])] as [string, string][];
/** Quem saiu da lista continua neste lançamento, senão o campo mostraria outro. */
export const comEste = (l: Nome[], este: Nome | null | undefined) => (este && !l.some((x) => x.id === este.id) ? [...l, este] : l);

/**
 * O que a Alfa tem a receber ou a pagar: a situação, os outros filtros, os grupos e a baixa. `T` é o
 * lançamento, `P` o previsto, `D` o pacote da tela, `R` o rascunho do formulário e `L` as listas dele.
 */
export abstract class Lancamentos<T extends Lancado, P extends { valor: number }, D extends Pacote<T>, R, L> extends PorPeriodo<D> {
    readonly modo: Modo;
    readonly situacoes: Record<string, string>;
    criando = $state.raw<R | null>(null);
    /** Os que a pessoa vai dar como pagos, na janela. */
    baixando = $state.raw<T[] | null>(null);
    marcadas = new SvelteSet<number>();
    #listas: Promise<L> | undefined;

    constructor(modo: Modo) {
        super(modo.tela, `as ${modo.varios}`, ['situacao', ...modo.filtros], modo.outras);
        this.modo = modo;
        this.situacoes = { aberta: 'Em aberto', atraso: 'Em atraso', [modo.quitada.chave]: modo.quitada.nome, cancelada: 'Canceladas' };
        if (ui.tela === modo.tela) this.pedido = this.doEndereco();
    }

    /** As palavras que a busca encontra. */
    protected abstract palavrasDe(r: T): (string | null | undefined | false)[];
    /** Se passa nos filtros que só esta tela tem. */
    protected abstract passa(r: T): boolean;
    /** O que ainda não virou lançamento, já filtrado. */
    abstract previstas: P[];
    protected abstract notaDas(previstas: P[]): string;

    protected override doEndereco(): Pedido {
        const p = super.doEndereco();
        // Os links das telas antigas diziam `status=pendente` ou `status_filtro=vencido`.
        const q = new URLSearchParams(location.search);
        const antiga = q.get('status') || q.get('status_filtro') || '';
        return { ...p, situacao: p.situacao && p.situacao in this.situacoes ? p.situacao : antiga === 'pago' ? this.modo.quitada.chave : ANTIGAS[antiga] };
    }
    protected override soltar() { this.marcadas.clear(); }
    protected override sair() { this.criando = this.baixando = null; }

    situacao = $derived(this.pedido.situacao);

    #dentro = (d: string) => {
        const { de, ate } = this.dados!.periodo;
        return (!de || d >= de) && (!ate || d <= ate);
    };
    #textos = $derived.by(() => new Map((this.dados?.itens ?? []).map((r) => [r.id, achatar(this.palavrasDe(r).filter(Boolean).join('\n'))])));
    /** O que os filtros escolhem, sem a situação nem o mês. */
    #recorte = $derived.by(() => (this.dados?.itens ?? []).filter((r) => this.achou(this.#textos.get(r.id)!) && this.passa(r)));

    abertas = $derived.by(() => this.#recorte.filter((r) => r.status === this.modo.aberto).sort((a, b) => a.vencimento.localeCompare(b.vencimento) || a.id - b.id));
    atrasadas = $derived(this.abertas.filter((r) => r.vencimento < this.hoje));
    aVencer = $derived(this.abertas.filter((r) => r.vencimento >= this.hoje));
    quitadas = $derived(this.#recorte.filter((r) => r.status === 'pago' && this.#dentro(r.pago_em ?? r.vencimento)).sort((a, b) => (b.pago_em ?? b.vencimento).localeCompare(a.pago_em ?? a.vencimento) || b.id - a.id));
    noMes = $derived(this.abertas.filter((r) => this.#dentro(r.vencimento)));

    #grupo = (chave: string, nome: string, itens: T[], mais: Partial<Grupo<T, P>> = {}): Grupo<T, P> => ({ chave, nome, itens, soma: somaDe(itens), ...mais });
    grupos = $derived.by((): Grupo<T, P>[] => {
        if (!this.dados) return [];
        const g = this.#grupo;
        const { situacao, atrasadas, aVencer, quitadas } = this;
        const { quitada } = this.modo;
        const pagasEm = (l: T[]) => ({ soma: l.reduce((n, r) => n + pago(r), 0), cor: 'good' });
        const canceladas = this.#recorte.filter((r) => r.status === 'cancelado' && this.#dentro(r.vencimento));
        const todas = ((): Grupo<T, P>[] => {
            if (situacao === 'atraso') {
                const faixa = (de: number, ate: number) => atrasadas.filter((r) => { const n = diasEntre(r.vencimento, this.hoje); return n >= de && n <= ate; });
                return [g('mais', 'Mais de 30 dias', faixa(31, 1e6), { cor: 'crit' }), g('meio', 'De 16 a 30 dias', faixa(16, 30), { cor: 'crit' }), g('pouco', 'Até 15 dias', faixa(1, 15), { cor: 'crit' })];
            }
            if (situacao === 'aberta') return [g('atraso', 'Em atraso', atrasadas, { cor: 'crit' }), g('vencer', 'A vencer', aVencer)];
            if (situacao === quitada.chave) return [g(`${quitada.chave}s`, quitada.nome, quitadas, pagasEm(quitadas))];
            if (situacao === 'cancelada') return [g('canceladas', 'Canceladas', canceladas)];
            // O que atrasou continua em aberto: aparece no mês de hoje, venha de quando vier.
            const comHoje = this.#dentro(this.hoje);
            const outroMes = this.#recorte.filter((r) => r.status === 'pago' && !quitadas.includes(r) && this.#dentro(r.vencimento));
            return [
                g('atraso', 'Em atraso', comHoje ? atrasadas : atrasadas.filter((r) => this.#dentro(r.vencimento)), { cor: 'crit' }),
                g('vencer', 'A vencer', aVencer.filter((r) => this.#dentro(r.vencimento))),
                g('previstas', 'Previstas', [], { previstas: this.previstas, soma: somaDe(this.previstas), nota: this.notaDas(this.previstas) }),
                g(`${quitada.chave}s`, quitada.nome, quitadas, pagasEm(quitadas)),
                g('outro-dia', quitada.outroMes, outroMes, pagasEm(outroMes)),
                g('canceladas', 'Canceladas', canceladas),
            ];
        })();
        return todas.filter((x) => x.itens.length || x.previstas?.length);
    });
    quantas = $derived(this.grupos.reduce((n, g) => n + g.itens.length + (g.previstas?.length ?? 0), 0));
    /** Quem saiu da lista sai também da escolha. */
    escolhidas = $derived.by(() => this.grupos.flatMap((g) => g.itens).filter((r) => r.status === this.modo.aberto && this.marcadas.has(r.id)));

    /** Um filtro de lista: só aparecem as opções que têm lançamento. */
    protected recorteDe(chave: string, rotulo: string, valores: Omit<Valor, 'n'>[], de: (r: T, v: string) => boolean): Recorte {
        const escolhido = this.pedido[chave];
        return {
            chave, rotulo, escolhidos: escolhido ? [escolhido] : [],
            valores: valores.map((v): Valor => ({ ...v, n: (this.dados?.itens ?? []).filter((r) => de(r, v.valor)).length })).filter((v) => v.n || v.valor === escolhido),
            alternar: (v) => this.filtrar({ [chave]: this.pedido[chave] === v ? undefined : v }),
        };
    }
    /** O filtro por alguém: os nomes em ordem, e quem não tem ninguém no fim. */
    protected recortePorNome(chave: string, rotulo: string, semNinguem: string, quem: (r: T) => Nome | null): Recorte {
        const nomes = new Map((this.dados?.itens ?? []).flatMap((r) => { const x = quem(r); return x ? [[String(x.id), x.nome] as const] : []; }));
        const emOrdem = [...nomes].map(([valor, rotulo]) => ({ valor, rotulo })).sort((a, b) => a.rotulo.localeCompare(b.rotulo, 'pt-BR'));
        return this.recorteDe(chave, rotulo, [...emOrdem, { valor: 'sem', rotulo: semNinguem }], (r, v) => String(quem(r)?.id ?? 'sem') === v);
    }

    conta = (id: number | null) => this.dados?.contas.find((c) => c.id === id);
    ativas = $derived(this.dados?.contas.filter((c) => c.ativa) ?? []);

    trocarSituacao = (s: string) => this.filtrar({ situacao: this.situacao === s ? undefined : s });
    marcar(id: number) {
        if (!this.marcadas.delete(id)) this.marcadas.add(id);
    }
    marcarGrupo(l: T[]) {
        const todas = l.every((r) => this.marcadas.has(r.id));
        for (const r of l) if (todas) this.marcadas.delete(r.id); else this.marcadas.add(r.id);
    }

    /** Lidas uma vez por visita: mudam pouco, e só os formulários precisam. */
    listas() {
        return (this.#listas ??= pedir<L>('GET', `api/${this.tela}/listas`).catch((e) => { this.#listas = undefined; throw e; }));
    }
}
// Os pedaços de tela servem às duas, e só usam o que elas têm em comum.
export type Lista<T extends Lancado = any> = Lancamentos<T, any, Pacote<T>, any, any>;
