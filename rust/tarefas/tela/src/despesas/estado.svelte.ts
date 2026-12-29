import { emReais, Lancamentos, mesCurto, somaDe, type Pedido } from '../financeiro/lancamentos.svelte';
import type { Nome } from '../financeiro/tipos';
import { fimDoMes, outroMes } from '../faturamento/estado.svelte';
import { comoDocumento, reais } from '../funil/formato';
import { achatar, plural } from '../texto';
import type { Completo, Despesa, Prevista, Rascunho, Recorrente } from './tipos';

/** O dia em que a conta de um mês vence: em mês curto, o último dele. */
export const venceEm = (mes: string, dia: number) => `${mes}-${String(Math.min(dia, Number(fimDoMes(mes).slice(8)))).padStart(2, '0')}`;
/** Medido pelo mês inteiro, como no servidor: a que começa no dia 20 já vale para aquele mês. */
export const valeEm = (x: Pick<Recorrente, 'ativa' | 'inicio' | 'fim'>, mes: string) => x.ativa && x.inicio.slice(0, 7) <= mes && (!x.fim || x.fim.slice(0, 7) >= mes);
/** Quantos meses vão de um ao outro, contando os dois. */
export const mesesAte = (de: string, ate: string) => (Number(ate.slice(0, 4)) - Number(de.slice(0, 4))) * 12 + Number(ate.slice(5, 7)) - Number(de.slice(5, 7)) + 1;

export interface GrupoDeRecorrentes { chave: 'ativas' | 'pausadas' | 'terminadas'; nome: string; itens: Recorrente[]; soma: number }

/** O que a Alfa tem a pagar, e o que se repete todo mês. */
class Despesas extends Lancamentos<Despesa, Prevista, Completo, Rascunho, Nome[]> {
    constructor() {
        super({
            tela: 'despesas', um: 'despesa', varios: 'despesas', aberto: 'em_aberto',
            quitada: { chave: 'paga', nome: 'Pagas', outroMes: 'Venciam aqui e foram pagas em outro mês' },
            filtros: ['fornecedor', 'categoria', 'tipo', 'centro'], outras: ['visao', 'fixa'],
        });
    }
    protected override arrumar(p: Pedido, cru: Pedido = {}): Pedido {
        const tipo = p.tipo ?? cru.tipo_filtro;
        return { ...p, tipo: tipo === 'fixa' || tipo === 'avulsa' ? tipo : undefined, visao: p.visao === 'recorrentes' ? p.visao : undefined };
    }
    protected notaDas(l: Prevista[]) {
        // O dia 1º deste mês já passou.
        const deste = l.filter((p) => p.competencia === this.atual).length;
        if (deste === l.length) return 'Se repetem todo mês, e a conta deste mês ainda não foi lançada.';
        return `Se repetem todo mês. ${deste ? 'As dos próximos meses entram' : 'Entram'} sozinhas no dia 1º do mês de cada uma.`;
    }
    #categorias = $derived(new Map((this.dados?.categorias ?? []).map((c) => [c.id, c])));
    categoria = (id: number | null) => (id ? this.#categorias.get(id) : undefined);
    centro = (id: number | null) => this.dados?.centros.find((c) => c.id === id);
    /** Com um centro só, perguntar qual é não diz nada. */
    temCentros = $derived((this.dados?.centros.length ?? 0) > 1);

    #falado = (r: Despesa | Prevista | Recorrente) => [r.descricao, r.fornecedor?.nome, this.categoria(r.categoria)?.nome, this.categoria(r.categoria)?.grupo, reais(r.valor), emReais(r.valor)];
    protected palavrasDe(r: Despesa) {
        return [...this.#falado(r), r.documento, r.documento && comoDocumento(r.documento), r.forma, r.valor_pago !== null && emReais(r.valor_pago), r.competencia && mesCurto(r.competencia)];
    }
    #passa = (r: Despesa | Prevista) => {
        const { fornecedor, categoria, centro } = this.pedido;
        return (!fornecedor || String(r.fornecedor?.id ?? 'sem') === fornecedor) && (!categoria || String(r.categoria ?? 'sem') === categoria) && (!centro || String(r.centro ?? 'sem') === centro);
    };
    protected passa(r: Despesa) { return this.#passa(r) && (!this.pedido.tipo || r.repete === (this.pedido.tipo === 'fixa')); }
    previstas = $derived.by(() => (this.pedido.tipo === 'avulsa' ? [] : this.dados?.previstas ?? []).filter((p) => this.#passa(p) && this.achou(achatar([...this.#falado(p), 'prevista'].filter(Boolean).join('\n')))));

    recortes = $derived([
        this.recortePorNome('fornecedor', 'Fornecedor', 'Sem fornecedor', (r) => r.fornecedor),
        this.recortePorNome('categoria', 'Categoria', 'Sem categoria', (r) => this.categoria(r.categoria) ?? null),
        this.recorteDe('tipo', 'Tipo', [{ valor: 'fixa', rotulo: 'Recorrente' }, { valor: 'avulsa', rotulo: 'Avulsa' }], (r, v) => r.repete === (v === 'fixa')),
        ...(this.temCentros ? [this.recortePorNome('centro', 'Centro de custo', 'Sem centro de custo', (r) => this.centro(r.centro) ?? null)] : []),
    ]);

    // ---- as que se repetem ----

    nasRecorrentes = $derived(this.pedido.visao === 'recorrentes');
    fixa = $derived(Math.trunc(Number(this.pedido.fixa)) || null);
    trocarVisao(visao: 'contas' | 'recorrentes') { this.filtrar({ visao: visao === 'recorrentes' ? visao : undefined, busca: undefined }); }
    override abrir(id: number | null) { this.mostrar({ ver: id ? String(id) : undefined, fixa: undefined }); }
    abrirFixa(id: number | null) { this.mostrar({ fixa: id ? String(id) : undefined, ver: undefined }); }

    /** As que valem no mês de hoje. */
    vigentes = $derived((this.dados?.recorrentes ?? []).filter((x) => valeEm(x, this.atual)));
    porMes = $derived(somaDe(this.vigentes));
    emDozeMeses = $derived.by(() => {
        const meses = Array.from({ length: 12 }, (_, i) => outroMes(this.atual, i));
        return meses.reduce((n, m) => n + somaDe((this.dados?.recorrentes ?? []).filter((x) => valeEm(x, m))), 0);
    });
    /** A que acaba antes das outras, dentro de um ano. */
    proximaAAcabar = $derived(this.vigentes.filter((x) => x.fim && mesesAte(this.atual, x.fim) <= 12).sort((a, b) => a.fim!.localeCompare(b.fim!))[0]);
    /** Se a conta do mês de hoje ainda vai nascer. */
    faltaLancar = (x: Recorrente) => !x.deste_mes && valeEm(x, this.atual);
    gruposDeRecorrentes = $derived.by((): GrupoDeRecorrentes[] => {
        const l = (this.dados?.recorrentes ?? []).filter((x) => this.achou(achatar(this.#falado(x).filter(Boolean).join('\n'))));
        const acabou = (x: Recorrente) => !!x.fim && x.fim.slice(0, 7) < this.atual;
        const g = (chave: GrupoDeRecorrentes['chave'], nome: string, itens: Recorrente[]) => ({ chave, nome, itens, soma: somaDe(itens) });
        return [g('ativas', 'Ativas', l.filter((x) => x.ativa && !acabou(x))), g('pausadas', 'Pausadas', l.filter((x) => !x.ativa && !acabou(x))), g('terminadas', 'Terminadas', l.filter(acabou))].filter((x) => x.itens.length);
    });
    contexto = $derived.by(() => {
        if (this.nasRecorrentes) return this.vigentes.length ? plural(this.vigentes.length, 'ativa', 'ativas') : '';
        return this.quantas ? plural(this.quantas, 'despesa', 'despesas') : '';
    });
    lancar = (mes: string, recorrentes: number[]) => this.mandar('POST', 'lancar', { mes, recorrentes });

    /** O plano de contas, em grupos. A que foi desativada só aparece para quem já a usa. */
    categorias(esta: number | null): [string, Nome[]][] {
        const grupos = new Map<string, Nome[]>();
        for (const c of this.dados?.categorias ?? []) if (c.ativa || c.id === esta) grupos.set(c.grupo, [...(grupos.get(c.grupo) ?? []), c]);
        return [...grupos];
    }
}

export const despesas = new Despesas();
