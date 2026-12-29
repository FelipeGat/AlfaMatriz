import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { ehDia } from '../dias';
import { comMaiuscula, fimDoMes, mesFalado } from '../faturamento/estado.svelte';
import { quadro } from '../quadro.svelte';
import { avisar, fazer, frase } from '../recados.svelte';
import { achatar, diaIso } from '../texto';
import { ui } from '../ui.svelte';
import type { DoPeriodo } from './tipos';

export type Pedido = Partial<Record<string, string>>;
export type TelaDoFinanceiro = 'receitas' | 'despesas' | 'caixa';

const RITMO = 5 * 60_000;
const valido = (mes?: string) => (mes && (mes === 'todos' || /^20[2-9]\d-(0[1-9]|1[0-2])$/.test(mes)) ? mes : undefined);
/** "Dezembro de 2026" */
export const nomeDoMes = (m: string) => comMaiuscula(mesFalado(m));

/** O que Receitas, Despesas e Caixa têm em comum: o período, a busca, o endereço e a conversa com o servidor. */
export abstract class PorPeriodo<D extends DoPeriodo> {
    readonly tela: TelaDoFinanceiro;
    /** Com o artigo: "as receitas", "o Caixa". */
    readonly nome: string;
    #chaves: string[];
    /** O que "Limpar" desliga, além da busca. */
    #filtros: string[];
    pedido = $state.raw<Pedido>({});
    dados = $state.raw<D | null>(null);
    erro = $state('');
    carregando = $state(false);
    /** Os que acabaram de mudar, para a tela apontar. */
    mudaram = new SvelteSet<number>();
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;
    /** O período que está na tela: enquanto o outro não chega, é o de antes. */
    #lido = $state('');

    constructor(tela: TelaDoFinanceiro, nome: string, filtros: string[], outras: string[] = []) {
        this.tela = tela;
        this.nome = nome;
        this.#filtros = ['busca', ...filtros];
        this.#chaves = ['mes', 'de', 'ate', 'ver', ...filtros, 'busca', ...outras];
    }

    /** O que o endereço ou um link de outra tela não disse. `cru`: o endereço inteiro, com os nomes antigos. */
    protected arrumar(p: Pedido, _cru: Pedido = {}): Pedido { return p; }
    /** O que estava escolhido e deixa de valer quando a lista muda. */
    protected soltar() {}
    /** As janelas que não ficam abertas para a próxima visita. */
    protected abstract sair(): void;

    protected doEndereco(): Pedido {
        const cru: Pedido = Object.fromEntries([...new URLSearchParams(location.search)].filter(([, v]) => v));
        const p: Pedido = Object.fromEntries(Object.entries(cru).filter(([k]) => this.#chaves.includes(k)));
        p.mes = valido(p.mes);
        if (!ehDia(p.de ?? null) || !ehDia(p.ate ?? null)) p.de = p.ate = undefined;
        return this.arrumar(p, cru);
    }

    hoje = $derived(diaIso(quadro.agora));
    atual = $derived(this.hoje.slice(0, 7));
    porDatas = $derived(!!this.pedido.de);
    todos = $derived(!this.porDatas && this.pedido.mes === 'todos');
    mes = $derived(this.pedido.mes && !this.todos ? this.pedido.mes : this.atual);
    #consulta = $derived(this.porDatas ? `de=${this.pedido.de}&ate=${this.pedido.ate}` : `mes=${this.todos ? 'todos' : this.mes}`);
    trocando = $derived(!!this.dados && this.#lido !== this.#consulta);
    /** "em dezembro de 2026" */
    noPeriodo = $derived(this.porDatas ? 'nessas datas' : this.todos ? 'em todos os meses' : `em ${mesFalado(this.mes).replace(` de ${this.atual.slice(0, 4)}`, '')}`);
    /** O mesmo, curto, para o nome dos números do alto. */
    periodoCurto = $derived(this.porDatas ? 'nas datas' : this.todos ? '' : `em ${mesFalado(this.mes).split(' ')[0]}`);
    termo = $derived((this.pedido.busca ?? '').trim());
    #palavras = $derived(achatar(this.termo).split(/\s+/).filter(Boolean));
    protected achou = (texto: string) => this.#palavras.every((p) => texto.includes(p));
    filtrando = $derived.by(() => this.#filtros.some((k) => this.pedido[k]?.trim()));
    aberta = $derived(Math.trunc(Number(this.pedido.ver)) || null);

    #escrever(p: Pedido) {
        const era = this.#consulta;
        this.pedido = p;
        const q = new URLSearchParams(this.#chaves.map((k) => [k, p[k] ?? '']).filter(([, v]) => v)).toString();
        history.replaceState(null, '', q ? `${this.tela}?${q}` : this.tela);
        if (era !== this.#consulta && ui.tela === this.tela) this.carregar();
    }
    filtrar = (p: Pedido) => { this.soltar(); this.mostrar(p); };
    /** Muda o endereço sem perder o que está marcado. */
    protected mostrar(p: Pedido) { this.#escrever({ ...this.pedido, ...p }); }
    limpar = () => this.filtrar(Object.fromEntries(this.#filtros.map((k) => [k, undefined])));
    trocarMes = (mes: string) => { if (valido(mes)) this.filtrar({ mes: mes === this.atual ? undefined : mes, de: undefined, ate: undefined }); };
    /** Começa pelo mês que já estava na tela. */
    escolherDatas = () => this.filtrar({ mes: undefined, de: `${this.mes}-01`, ate: fimDoMes(this.mes) });
    abrir(id: number | null) { this.mostrar({ ver: id ? String(id) : undefined }); }
    /** Pelo menu: começa no mês de hoje, e o "voltar" do navegador volta. */
    ir(p: Pedido) {
        history.pushState(null, '', this.tela);
        this.soltar();
        this.#escrever(this.arrumar({ ...p }));
    }
    lerEndereco() {
        const era = this.#consulta;
        this.soltar();
        this.pedido = this.doEndereco();
        if (era !== this.#consulta && ui.tela === this.tela) this.carregar();
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        const consulta = this.#consulta;
        this.carregando = true;
        this.#velho = false;
        try {
            const d = await pedir<D>('GET', `api/${this.tela}?${consulta}`, undefined, em.signal);
            if (this.dados && this.#lido === consulta) {
                const eram = new Map(this.dados.itens.map((r) => [r.id, JSON.stringify(r)]));
                for (const r of d.itens) if (eram.get(r.id) !== JSON.stringify(r)) {
                    this.mudaram.add(r.id);
                    setTimeout(() => this.mudaram.delete(r.id), 1800);
                }
            }
            this.dados = d;
            this.#lido = consulta;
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
        if (ui.tela === this.tela && document.visibilityState === 'visible') this.carregar();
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
            this.soltar();
            this.sair();
        };
    }

    /** Uma ficha: `caminho` é o que vem depois do nome da tela. */
    ler<F>(caminho: string | number, sinal: AbortSignal) { return pedir<F>('GET', `api/${this.tela}/${caminho}`, undefined, sinal); }

    /** Grava e mostra como ficou. Recusou também relê: pode ser que outra pessoa já tenha mexido. */
    async mandar(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, `api/${this.tela}/${caminho}`, corpo);
        await this.carregar();
        return deu;
    }
    /** Fecha a ficha antes de reler a lista: aberta, ela pediria de novo o que acabou de sair. */
    async remover(caminho: string) {
        if (await fazer('DELETE', `api/${this.tela}/${caminho}`)) this.abrir(null);
        await this.carregar();
    }
    /** Para as janelas: devolve a frase da recusa, que aparece nelas mesmas. Vazia, deu certo. */
    async gravar(caminho: string, corpo: object): Promise<{ erro: string; id?: number }> {
        try {
            const { aviso, id } = await pedir<{ aviso: string; id?: number }>('POST', `api/${this.tela}${caminho}`, corpo);
            avisar(aviso);
            await this.carregar();
            return { erro: '', id };
        } catch (e) {
            await this.carregar();
            return { erro: frase(e) };
        }
    }
}
