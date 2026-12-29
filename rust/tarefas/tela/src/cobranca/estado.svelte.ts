import { pedir } from '../api';
import { carteira } from '../carteira/estado.svelte';
import { produtos } from '../produtos/estado.svelte';
import { quadro } from '../quadro.svelte';
import { BOLETOS, receitas } from '../receitas/estado.svelte';
import { fazer, frase } from '../recados.svelte';
import { diaIso, plural } from '../texto';
import { ui } from '../ui.svelte';
import type { Boletos, Cobranca, Falta } from './tipos';

export const FALTAS: Record<Falta, string> = { cnpj: 'o CNPJ', email: 'o e-mail', cep: 'o CEP', logradouro: 'a rua', cidade: 'a cidade', uf: 'a UF', conta: 'a conta do Caixa' };
/** O motivo, nas palavras do Mercado Pago, dito para gente. */
const MOTIVOS: Record<string, string> = { expired: 'venceu sem ser pago', rejected_by_bank: 'o banco não aceitou', by_collector: 'cancelado no Mercado Pago', by_payer: 'cancelado por quem ia pagar' };
export const motivoDe = (c: Cobranca) => MOTIVOS[c.boleto?.detalhe ?? ''];
export const boletoDe = (c: Cobranca) => c.boleto && (BOLETOS[c.boleto.status ?? 'pending'] ?? { nome: 'Com boleto', cor: null, vivo: true });
export const vivo = (c: Cobranca) => c.status === 'pendente' && !!boletoDe(c)?.vivo;
/** Ainda se espera receber, e o cliente não tem com que pagar. */
export const semBoleto = (c: Cobranca) => c.status === 'pendente' && !vivo(c) && c.boleto?.status !== 'approved';
export const somaDe = (l: Cobranca[]) => l.reduce((n, c) => n + c.valor, 0);

const doEndereco = () => Number(new URLSearchParams(location.search).get('revenda')) || null;
const RITMO = 5 * 60_000;

/** Quem paga por cliente, quanto, e o boleto que sai disso. Uma revenda por vez; o endereço diz qual. */
class Cobrancas {
    qual = $state(ui.tela === 'cobranca-revendas' ? doEndereco() : null);
    dados = $state.raw<Boletos | null>(null);
    erro = $state('');
    carregando = $state(false);
    emitindo = $state<number | null>(null);
    /** Quais cobranças estão falando com o Mercado Pago agora. */
    conferindo = $state<number | null>(null);
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;

    hoje = $derived(diaIso(quadro.agora));
    revendas = $derived(this.dados?.revendas ?? []);
    /** Sem escolha, a primeira: o servidor já manda antes quem paga por cliente. */
    revenda = $derived(this.revendas.find((r) => r.id === this.qual) ?? this.revendas[0]);
    /** Pediram uma que não está aqui: desativada ou removida. */
    sumiu = $derived(!!this.dados && this.qual !== null && !this.revendas.some((r) => r.id === this.qual));
    abertas = $derived(this.revenda?.cobrancas.filter((c) => c.status === 'pendente') ?? []);
    perdidas = $derived(this.revenda?.por_cliente ? this.abertas.filter(semBoleto) : []);
    contexto = $derived.by(() => {
        const n = this.revendas.filter((r) => r.por_cliente).length;
        return this.dados ? (n ? `${plural(n, 'revenda paga', 'revendas pagam')} por cliente` : 'nenhuma revenda paga por cliente') : '';
    });

    escolher(id: number | null) {
        this.qual = id;
        this.emitindo = null;
        history.replaceState(null, '', id ? `cobranca-revendas?revenda=${id}` : 'cobranca-revendas');
    }
    /** Do menu ou de outra tela, com a revenda ou sem ela. O "voltar" do navegador volta. */
    ir({ revenda = null }: { revenda?: number | null }) {
        history.pushState(null, '', 'cobranca-revendas');
        this.escolher(revenda);
    }
    lerEndereco() {
        this.qual = doEndereco();
        this.emitindo = null;
    }
    verCliente(id: number) {
        carteira.ir({ aba: 'clientes', cliente: String(id) });
        ui.tela = 'revendas';
    }
    verProduto(id: number) {
        produtos.ir({ ver: String(id) });
        ui.tela = 'produtos';
    }
    verReceita(id: number) {
        receitas.ir({ ver: String(id) });
        ui.tela = 'receitas';
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        this.#velho = false;
        try {
            this.dados = await pedir<Boletos>('GET', 'api/cobranca-revendas', undefined, em.signal);
            this.#lidoEm = quadro.agora;
            this.erro = '';
        } catch (e) {
            if (em.signal.aborted) return;
            this.erro = frase(e);
        }
        this.carregando = false;
    }
    receber(marca: string) {
        if (marca === this.dados?.marca) return;
        this.#velho = true;
        if (ui.tela === 'cobranca-revendas' && document.visibilityState === 'visible') this.carregar();
    }
    /** Enquanto a tela está aberta. Aba escondida não consulta; ao voltar, atualiza se mudou algo. */
    acompanhar() {
        this.carregar();
        const sozinho = () => { if (document.visibilityState === 'visible' && !this.carregando) this.carregar(); };
        const relogio = setInterval(sozinho, RITMO);
        const aoVoltar = () => {
            quadro.tique();
            if (this.#velho || quadro.agora - this.#lidoEm >= RITMO / 1000) sozinho();
        };
        document.addEventListener('visibilitychange', aoVoltar);
        return () => {
            clearInterval(relogio);
            document.removeEventListener('visibilitychange', aoVoltar);
            this.#em?.abort();
            this.carregando = false;
            this.emitindo = null;
        };
    }

    /** Mesmo recusado algo pode ter mudado do outro lado: a tela sempre lê de novo. */
    async gravar(caminho: string, corpo: object, metodo: 'PUT' | 'POST' = 'PUT'): Promise<boolean> {
        const deu = await fazer(metodo, `api/cobranca-revendas/${caminho}`, corpo);
        await this.carregar();
        return deu;
    }
    async conferir(id: number) {
        if (this.conferindo) return;
        this.conferindo = id;
        await this.gravar(`boletos/${id}/conferir`, {}, 'POST');
        this.conferindo = null;
    }
    /** Devolve a frase da recusa, que aparece na própria janela. */
    async emitir(id: number, vencimento: string, valor: number): Promise<{ aviso: string; erro: string }> {
        try {
            const { aviso } = await pedir<{ aviso: string }>('POST', `api/cobranca-revendas/boletos/${id}/emitir`, { vencimento, valor });
            return { aviso, erro: '' };
        } catch (e) {
            return { aviso: '', erro: frase(e) };
        } finally {
            await this.carregar();
        }
    }
}

export const cobrancas = new Cobrancas();
