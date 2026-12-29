import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { diasEntre, ehDia } from '../dias';
import { comMaiuscula, fimDoMes, mesFalado } from '../faturamento/estado.svelte';
import { quadro } from '../quadro.svelte';
import { avisar, fazer, frase } from '../recados.svelte';
import type { Recorte, Valor } from '../recortes.svelte';
import { achatar, diaIso, plural } from '../texto';
import { ui } from '../ui.svelte';
import type { Lancado, Nome, Pacote } from './tipos';

export type Pedido = Partial<Record<string, string>>;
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
const RITMO = 5 * 60_000;
const valido = (mes?: string) => (mes && (mes === 'todos' || /^20[2-9]\d-(0[1-9]|1[0-2])$/.test(mes)) ? mes : undefined);

export const pago = (r: Lancado) => r.valor_pago ?? r.valor;
export const mesCurto = (c: string) => `${c.slice(5, 7)}/${c.slice(0, 4)}`;
/** "Dezembro de 2026" */
export const nomeDoMes = (m: string) => comMaiuscula(mesFalado(m));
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
 * O que a Alfa tem a receber ou a pagar: o período, os filtros, os grupos e a conversa com o servidor.
 * O endereço diz o mês, os filtros e o que está aberto. `T` é o lançamento, `P` o previsto, `D` o pacote da
 * tela, `R` o rascunho do formulário e `L` as listas dele.
 */
export abstract class Lancamentos<T extends Lancado, P extends { valor: number }, D extends Pacote<T>, R, L> {
    readonly modo: Modo;
    readonly situacoes: Record<string, string>;
    #chaves: string[];
    pedido = $state.raw<Pedido>({});
    dados = $state.raw<D | null>(null);
    erro = $state('');
    carregando = $state(false);
    criando = $state.raw<R | null>(null);
    /** Os que a pessoa vai dar como pagos, na janela. */
    baixando = $state.raw<T[] | null>(null);
    marcadas = new SvelteSet<number>();
    /** Os que acabaram de mudar, para a tela apontar. */
    mudaram = new SvelteSet<number>();
    #listas: Promise<L> | undefined;
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;
    /** O período que está na tela: enquanto o outro não chega, é o de antes. */
    #lido = $state('');

    constructor(modo: Modo) {
        this.modo = modo;
        this.situacoes = { aberta: 'Em aberto', atraso: 'Em atraso', [modo.quitada.chave]: modo.quitada.nome, cancelada: 'Canceladas' };
        this.#chaves = ['mes', 'de', 'ate', 'ver', 'situacao', ...modo.filtros, 'busca', ...(modo.outras ?? [])];
        if (ui.tela === modo.tela) this.pedido = this.#doEndereco();
    }

    /** As palavras que a busca encontra. */
    protected abstract palavrasDe(r: T): (string | null | undefined | false)[];
    /** Se passa nos filtros que só esta tela tem. */
    protected abstract passa(r: T): boolean;
    /** O que ainda não virou lançamento, já filtrado. */
    abstract previstas: P[];
    protected abstract notaDas(previstas: P[]): string;
    /** O que o endereço ou um link de outra tela não disse. `cru`: o endereço inteiro, com os nomes antigos. */
    protected arrumar(p: Pedido, _cru: Pedido = {}): Pedido { return p; }

    #doEndereco(): Pedido {
        const cru: Pedido = Object.fromEntries([...new URLSearchParams(location.search)].filter(([, v]) => v));
        const p: Pedido = Object.fromEntries(Object.entries(cru).filter(([k]) => this.#chaves.includes(k)));
        p.mes = valido(p.mes);
        if (!ehDia(p.de ?? null) || !ehDia(p.ate ?? null)) p.de = p.ate = undefined;
        // Os links das telas antigas diziam `status=pendente` ou `status_filtro=vencido`.
        const antiga = cru.status ?? cru.status_filtro ?? '';
        p.situacao = p.situacao && p.situacao in this.situacoes ? p.situacao : antiga === 'pago' ? this.modo.quitada.chave : ANTIGAS[antiga];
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
    situacao = $derived(this.pedido.situacao);
    termo = $derived((this.pedido.busca ?? '').trim());

    #dentro = (d: string) => {
        const { de, ate } = this.dados!.periodo;
        return (!de || d >= de) && (!ate || d <= ate);
    };
    #textos = $derived.by(() => new Map((this.dados?.itens ?? []).map((r) => [r.id, achatar(this.palavrasDe(r).filter(Boolean).join('\n'))])));
    #palavras = $derived(achatar(this.termo).split(/\s+/).filter(Boolean));
    protected achou = (texto: string) => this.#palavras.every((p) => texto.includes(p));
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
    filtrando = $derived.by(() => ['busca', 'situacao', ...this.modo.filtros].some((k) => this.pedido[k]?.trim()));

    aberta = $derived(Math.trunc(Number(this.pedido.ver)) || null);
    conta = (id: number | null) => this.dados?.contas.find((c) => c.id === id);
    ativas = $derived(this.dados?.contas.filter((c) => c.ativa) ?? []);

    #escrever(p: Pedido) {
        const { tela } = this.modo;
        const era = this.#consulta;
        this.pedido = p;
        const q = new URLSearchParams(this.#chaves.map((k) => [k, p[k] ?? '']).filter(([, v]) => v)).toString();
        history.replaceState(null, '', q ? `${tela}?${q}` : tela);
        if (era !== this.#consulta && ui.tela === tela) this.carregar();
    }
    filtrar = (p: Pedido) => { this.marcadas.clear(); this.mostrar(p); };
    /** Muda o endereço sem perder o que está marcado. */
    protected mostrar(p: Pedido) { this.#escrever({ ...this.pedido, ...p }); }
    trocarSituacao = (s: string) => this.filtrar({ situacao: this.situacao === s ? undefined : s });
    limpar = () => this.filtrar(Object.fromEntries(['busca', 'situacao', ...this.modo.filtros].map((k) => [k, undefined])));
    trocarMes = (mes: string) => { if (valido(mes)) this.filtrar({ mes: mes === this.atual ? undefined : mes, de: undefined, ate: undefined }); };
    /** Começa pelo mês que já estava na tela. */
    escolherDatas = () => this.filtrar({ mes: undefined, de: `${this.mes}-01`, ate: fimDoMes(this.mes) });
    abrir(id: number | null) { this.mostrar({ ver: id ? String(id) : undefined }); }
    marcar(id: number) {
        if (!this.marcadas.delete(id)) this.marcadas.add(id);
    }
    marcarGrupo(l: T[]) {
        const todas = l.every((r) => this.marcadas.has(r.id));
        for (const r of l) if (todas) this.marcadas.delete(r.id); else this.marcadas.add(r.id);
    }
    /** Pelo menu: começa no mês de hoje, e o "voltar" do navegador volta. */
    ir(p: Pedido) {
        history.pushState(null, '', this.modo.tela);
        this.marcadas.clear();
        this.#escrever(this.arrumar({ ...p }));
    }
    lerEndereco() {
        const era = this.#consulta;
        this.marcadas.clear();
        this.pedido = this.#doEndereco();
        if (era !== this.#consulta && ui.tela === this.modo.tela) this.carregar();
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        const consulta = this.#consulta;
        this.carregando = true;
        this.#velho = false;
        try {
            const d = await pedir<D>('GET', `api/${this.modo.tela}?${consulta}`, undefined, em.signal);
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
        if (ui.tela === this.modo.tela && document.visibilityState === 'visible') this.carregar();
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
            this.criando = this.baixando = null;
            this.marcadas.clear();
        };
    }

    /** Uma ficha: `caminho` é o que vem depois do nome da tela. */
    ler<F>(caminho: string | number, sinal: AbortSignal) { return pedir<F>('GET', `api/${this.modo.tela}/${caminho}`, undefined, sinal); }
    /** Lidas uma vez por visita: mudam pouco, e só os formulários precisam. */
    listas() {
        return (this.#listas ??= pedir<L>('GET', `api/${this.modo.tela}/listas`).catch((e) => { this.#listas = undefined; throw e; }));
    }

    /** Grava e mostra como ficou. Recusou também relê: pode ser que outra pessoa já tenha mexido. */
    async mandar(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, `api/${this.modo.tela}/${caminho}`, corpo);
        await this.carregar();
        return deu;
    }
    /** Para as janelas: devolve a frase da recusa, que aparece nelas mesmas. Vazia, deu certo. */
    async gravar(caminho: string, corpo: object): Promise<{ erro: string; id?: number }> {
        try {
            const { aviso, id } = await pedir<{ aviso: string; id?: number }>('POST', `api/${this.modo.tela}${caminho}`, corpo);
            avisar(aviso);
            await this.carregar();
            return { erro: '', id };
        } catch (e) {
            await this.carregar();
            return { erro: frase(e) };
        }
    }
}
// Os pedaços de tela servem às duas, e só usam o que elas têm em comum.
export type Lista<T extends Lancado = any> = Lancamentos<T, any, Pacote<T>, any, any>;
