import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { carteira } from '../carteira/estado.svelte';
import { produtos } from '../produtos/estado.svelte';
import { quadro } from '../quadro.svelte';
import { avisar, frase } from '../recados.svelte';
import { diaIso, plural } from '../texto';
import { ui } from '../ui.svelte';
import type { Ciclo, Revenda } from './tipos';

const porExtenso = new Intl.DateTimeFormat('pt-BR', { month: 'long', year: 'numeric', timeZone: 'UTC' });
const primeiro = (mes: string) => new Date(`${mes}-01T12:00:00Z`);
/** "2026-12" vira "dezembro de 2026". */
export const mesFalado = (mes: string) => porExtenso.format(primeiro(mes));
export const comMaiuscula = (t: string) => t.charAt(0).toUpperCase() + t.slice(1);
export function outroMes(mes: string, passo: number): string {
    const d = primeiro(mes);
    d.setUTCMonth(d.getUTCMonth() + passo);
    return d.toISOString().slice(0, 7);
}
/** "2026-12" vira "2026-12-31". */
export const fimDoMes = (mes: string) => new Date(primeiro(outroMes(mes, 1)).getTime() - 86_400_000).toISOString().slice(0, 10);
const valido = (mes: string | null) => (mes && /^20[2-9]\d-(0[1-9]|1[0-2])$/.test(mes) ? mes : '');
const doEndereco = () => valido(new URLSearchParams(location.search).get('competencia'));

/** O nome não basta: a revenda apagada não tem número, e pode haver duas cobranças dela. */
export const chaveDe = (r: Revenda) => (r.cobranca ? `c${r.cobranca.id}` : `r${r.id}`);
export const semPreco = (r: Revenda) => r.linhas.filter((l) => l.situacao === 'sem_preco');
const somar = (l: Revenda[]) => l.reduce((n, r) => n + r.total, 0);

const RITMO = 5 * 60_000;

/** O fechamento de um mês. O endereço diz qual. */
class Faturamento {
    /** Vazio é o mês de hoje. */
    mes = $state(ui.tela === 'faturamento' ? doEndereco() : '');
    dados = $state.raw<Ciclo | null>(null);
    erro = $state('');
    carregando = $state(false);
    conferindo = $state(false);
    soPendentes = $state(false);
    /** As revendas que a pessoa tirou desta vez. O normal é gerar todas. */
    tiradas = new SvelteSet<number>();
    /** Os cartões que acabaram de mudar, para a tela apontar. */
    mudaram = new SvelteSet<string>();
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;

    hoje = $derived(diaIso(quadro.agora));
    escolhido = $derived(this.mes || this.dados?.atual || this.hoje.slice(0, 7));
    /** O que está na tela ainda é de outro mês. */
    trocando = $derived(!!this.dados && this.dados.competencia !== this.escolhido);
    momento = $derived.by((): 'passado' | 'atual' | 'futuro' => {
        const [mes, atual] = [this.dados?.competencia ?? '', this.dados?.atual ?? ''];
        return mes < atual ? 'passado' : mes > atual ? 'futuro' : 'atual';
    });

    revendas = $derived(this.dados?.revendas ?? []);
    cobradas = $derived(this.revendas.filter((r) => r.cobranca && r.cobranca.status !== 'cancelado'));
    abertas = $derived(this.revendas.filter((r) => !r.cobranca && r.total > 0));
    escolhidas = $derived(this.abertas.filter((r) => !this.tiradas.has(r.id!)));
    pendentes = $derived(this.revendas.filter((r) => !r.cobranca && semPreco(r).length));
    lista = $derived(this.soPendentes && this.pendentes.length ? this.pendentes : this.revendas);
    cobrado = $derived(somar(this.cobradas));
    aberto = $derived(somar(this.abertas));
    recebido = $derived(somar(this.cobradas.filter((r) => r.cobranca!.status === 'pago')));
    aGerar = $derived(somar(this.escolhidas));

    contexto = $derived(this.dados ? plural(this.revendas.length, 'revenda', 'revendas') : '');

    #escrever(mes: string) {
        this.mes = mes;
        history.replaceState(null, '', mes ? `faturamento?competencia=${mes}` : 'faturamento');
    }
    trocarMes = (mes: string) => {
        if (mes === this.escolhido || !valido(mes)) return;
        this.#limpar();
        this.#escrever(mes === this.dados?.atual ? '' : mes);
        this.carregar();
    };
    #limpar() {
        this.tiradas.clear();
        this.soPendentes = false;
        this.conferindo = false;
    }
    trocarEscolha(id: number) {
        if (!this.tiradas.delete(id)) this.tiradas.add(id);
    }
    escolherTodas = () => {
        if (this.tiradas.size) this.tiradas.clear();
        else for (const r of this.abertas) this.tiradas.add(r.id!);
    };
    /** Pelo menu: começa no mês de hoje, e o "voltar" do navegador volta. */
    ir(_: object) {
        const mudou = this.mes !== '';
        history.pushState(null, '', 'faturamento');
        this.#limpar();
        this.#escrever('');
        if (mudou && ui.tela === 'faturamento') this.carregar();
    }
    lerEndereco() {
        const mes = doEndereco();
        if (mes === this.mes) return;
        this.#limpar();
        this.mes = mes;
        if (ui.tela === 'faturamento') this.carregar();
    }

    verProduto(id: number) {
        produtos.ir({ ver: String(id) });
        ui.tela = 'produtos';
    }
    verCliente(id: number) {
        carteira.ir({ aba: 'clientes', cliente: String(id) });
        ui.tela = 'revendas';
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        this.#velho = false;
        try {
            const d = await pedir<Ciclo>('GET', `api/faturamento${this.mes ? `?competencia=${this.mes}` : ''}`, undefined, em.signal);
            if (this.dados?.competencia === d.competencia) {
                const eram = new Map(this.dados.revendas.map((r) => [chaveDe(r), JSON.stringify(r)]));
                for (const r of d.revendas) if (eram.get(chaveDe(r)) !== JSON.stringify(r)) {
                    this.mudaram.add(chaveDe(r));
                    setTimeout(() => this.mudaram.delete(chaveDe(r)), 1800);
                }
            }
            this.dados = d;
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
        if (ui.tela === 'faturamento' && document.visibilityState === 'visible') this.carregar();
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
            this.#limpar();
        };
    }

    /** Vai o valor que a pessoa viu: se a conta mudou, o servidor recusa. Devolve a frase da recusa, que aparece na própria janela. */
    async gerar(quais: Revenda[]): Promise<string> {
        try {
            const { aviso } = await pedir<{ aviso: string }>('POST', 'api/faturamento', { competencia: this.dados!.competencia, revendas: quais.map((r) => ({ id: r.id, total: r.total })) });
            avisar(aviso);
            await this.carregar();
            return '';
        } catch (e) {
            await this.carregar();
            return frase(e);
        }
    }
}

export const faturamento = new Faturamento();
