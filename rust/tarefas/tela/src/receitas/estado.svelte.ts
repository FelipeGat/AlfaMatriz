import { Lancamentos, mesCurto, type Pedido } from '../financeiro/lancamentos.svelte';
import { comoDocumento, reais } from '../funil/formato';
import { achatar, plural } from '../texto';
import type { Completo, Listas, Prevista, Rascunho, Receita, Tipo } from './tipos';

export const TIPOS: Record<Tipo, string> = {
    locacao_sistema: 'Mensalidade de revenda',
    locacao_cliente: 'Mensalidade de cliente',
    avulsa: 'Avulsa',
    direta: 'Venda direta',
};

/** As palavras são as do Mercado Pago. `vivo`: ainda pode ser pago pelo cliente. */
export const BOLETOS: Record<string, { nome: string; cor: string | null; vivo?: boolean }> = {
    pending: { nome: 'Boleto a pagar', cor: 'brand-text', vivo: true },
    in_process: { nome: 'Boleto em análise', cor: 'brand-text', vivo: true },
    approved: { nome: 'Boleto pago', cor: 'good' },
    cancelled: { nome: 'Boleto cancelado', cor: 'warn' },
    rejected: { nome: 'Boleto recusado', cor: 'crit' },
    refunded: { nome: 'Boleto devolvido', cor: 'warn' },
    charged_back: { nome: 'Boleto contestado', cor: 'crit' },
};
export const boletoDe = (r: Receita) => r.boleto && (BOLETOS[r.boleto.status ?? 'pending'] ?? { nome: 'Com boleto', cor: null, vivo: true });
export const boletoVivo = (r: Receita) => r.status === 'pendente' && !!boletoDe(r)?.vivo;
/** O boleto que não vale mais numa receita que ainda se espera receber. */
export const boletoPerdido = (r: Receita) => r.status === 'pendente' && !!r.boleto && !boletoDe(r)!.vivo && r.boleto.status !== 'approved';

export const deQuem = (r: Receita) => r.cliente?.nome ?? r.revenda?.nome ?? 'Sem cliente';

/** O que a Alfa tem a receber. */
class Receitas extends Lancamentos<Receita, Prevista, Completo, Rascunho, Listas> {
    constructor() {
        super({
            tela: 'receitas', um: 'receita', varios: 'receitas', aberto: 'pendente',
            quitada: { chave: 'recebida', nome: 'Recebidas', outroMes: 'Venciam aqui e foram recebidas em outro mês' },
            filtros: ['cliente', 'revenda', 'tipo'],
        });
    }
    /** Quem veio ver as cobranças de um cliente quer todas, e não só as deste mês. */
    protected override arrumar(p: Pedido): Pedido { return p.cliente && !p.mes && !p.de ? { ...p, mes: 'todos' } : p; }
    protected notaDas() { return 'Pela conta de hoje do Faturamento. Viram cobrança no fechamento do mês.'; }
    protected palavrasDe(r: Receita) {
        return [r.descricao, r.cliente?.nome, r.revenda?.nome, r.documento, r.documento && comoDocumento(r.documento), TIPOS[r.tipo], reais(r.valor), (r.valor / 100).toFixed(2).replace('.', ','), r.competencia && mesCurto(r.competencia)];
    }
    protected passa(r: Receita) {
        const { cliente, revenda, tipo } = this.pedido;
        return (!cliente || String(r.cliente?.id) === cliente) && (!revenda || String(r.revenda?.id ?? 'sem') === revenda) && (!tipo || r.tipo === tipo);
    }
    /** Previsto é sempre mensalidade de revenda, sem cliente. */
    previstas = $derived.by(() => {
        const { cliente, revenda, tipo } = this.pedido;
        if (cliente || (tipo && tipo !== 'locacao_sistema')) return [];
        return (this.dados?.previstas ?? []).filter((p) => (!revenda || String(p.revenda.id) === revenda) && this.achou(achatar(`${p.revenda.nome}\n${reais(p.valor)}\nprevista`)));
    });
    daRevenda = $derived(this.recortePorNome('revenda', 'Revenda', 'Sem revenda', (r) => r.revenda));
    doTipo = $derived(this.recorteDe('tipo', 'Tipo', Object.entries(TIPOS).map(([valor, rotulo]) => ({ valor, rotulo })), (r, v) => r.tipo === v));
    clienteEscolhido = $derived(this.pedido.cliente ? this.dados?.itens.find((r) => String(r.cliente?.id) === this.pedido.cliente)?.cliente?.nome ?? 'Este cliente' : '');
    contexto = $derived(this.quantas ? plural(this.quantas, 'receita', 'receitas') : '');
}

export const receitas = new Receitas();
