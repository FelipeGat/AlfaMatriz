import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { diasEntre, ehDia } from '../dias';
import { comMaiuscula, fimDoMes, mesFalado } from '../faturamento/estado.svelte';
import { comoDocumento, reais } from '../funil/formato';
import { quadro } from '../quadro.svelte';
import { avisar, fazer, frase } from '../recados.svelte';
import type { Recorte, Valor } from '../recortes.svelte';
import { achatar, diaIso, plural } from '../texto';
import { ui } from '../ui.svelte';
import type { Completo, Ficha, Listas, Nome, Prevista, Rascunho, Receita, Tipo } from './tipos';

export const TIPOS: Record<Tipo, string> = {
    locacao_sistema: 'Mensalidade de revenda',
    locacao_cliente: 'Mensalidade de cliente',
    avulsa: 'Avulsa',
    direta: 'Venda direta',
};
export const SITUACOES = { aberta: 'Em aberto', atraso: 'Em atraso', recebida: 'Recebidas', cancelada: 'Canceladas' } as const;
export type Situacao = keyof typeof SITUACOES;

/** As palavras são as do Mercado Pago. `vivo`: ainda pode ser pago pelo cliente. */
const BOLETOS: Record<string, { nome: string; cor: string | null; vivo?: boolean }> = {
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
export const recebido = (r: Receita) => r.valor_pago ?? r.valor;
export const mesCurto = (c: string) => `${c.slice(5, 7)}/${c.slice(0, 4)}`;
/** "há 48 dias", "vence hoje", "em 3 dias". */
export function quandoVence(dia: string, hoje: string): string {
    const n = diasEntre(hoje, dia);
    if (n === 0) return 'vence hoje';
    if (n === 1) return 'vence amanhã';
    return n > 0 ? `em ${n} dias` : `há ${plural(-n, 'dia', 'dias')}`;
}

export interface Grupo { chave: string; nome: string; cor?: string; nota?: string; receitas: Receita[]; previstas?: Prevista[]; soma: number }

/** `cliente` e `revenda` filtram; `ver` é a receita aberta. */
export type Pedido = Partial<Record<'mes' | 'de' | 'ate' | 'ver' | 'situacao' | 'cliente' | 'revenda' | 'tipo' | 'busca', string>>;
const CHAVES = ['mes', 'de', 'ate', 'ver', 'situacao', 'cliente', 'revenda', 'tipo', 'busca'] as const;
const ANTIGAS: Record<string, Situacao> = { pendente: 'aberta', vencido: 'atraso', pago: 'recebida', cancelado: 'cancelada' };
const RITMO = 5 * 60_000;
const valido = (mes?: string) => (mes && (mes === 'todos' || /^20[2-9]\d-(0[1-9]|1[0-2])$/.test(mes)) ? mes : undefined);

function doEndereco(): Pedido {
    const cru = Object.fromEntries([...new URLSearchParams(location.search)].filter(([, v]) => v));
    const p = Object.fromEntries(Object.entries(cru).filter(([k]) => (CHAVES as readonly string[]).includes(k))) as Pedido;
    p.mes = valido(p.mes);
    if (!ehDia(p.de ?? null) || !ehDia(p.ate ?? null)) p.de = p.ate = undefined;
    // Os links antigos diziam `status=pendente`.
    p.situacao = p.situacao && p.situacao in SITUACOES ? p.situacao : ANTIGAS[cru.status ?? ''];
    // Quem veio ver as cobranças de um cliente quer todas, e não só as deste mês.
    if (p.cliente && !p.mes && !p.de) p.mes = 'todos';
    return p;
}

/** O que a Alfa tem a receber. O endereço diz o mês, os filtros e a receita aberta. */
class Receitas {
    pedido = $state.raw<Pedido>(ui.tela === 'receitas' ? doEndereco() : {});
    dados = $state.raw<Completo | null>(null);
    erro = $state('');
    carregando = $state(false);
    criando = $state.raw<Rascunho | null>(null);
    /** As que a pessoa vai marcar como recebidas, na janela. */
    recebendo = $state.raw<Receita[] | null>(null);
    marcadas = new SvelteSet<number>();
    /** As que acabaram de mudar, para a tela apontar. */
    mudaram = new SvelteSet<number>();
    #listas: Promise<Listas> | undefined;
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;
    /** O período que está na tela: enquanto o outro não chega, é o de antes. */
    #lido = $state('');

    hoje = $derived(diaIso(quadro.agora));
    atual = $derived(this.hoje.slice(0, 7));
    porDatas = $derived(!!this.pedido.de);
    todos = $derived(!this.porDatas && this.pedido.mes === 'todos');
    mes = $derived(this.pedido.mes && !this.todos ? this.pedido.mes : this.atual);
    #consulta = $derived(this.porDatas ? `de=${this.pedido.de}&ate=${this.pedido.ate}` : `mes=${this.todos ? 'todos' : this.mes}`);
    trocando = $derived(!!this.dados && this.#lido !== this.#consulta);
    /** "em dezembro de 2026" */
    noPeriodo = $derived(this.porDatas ? 'nessas datas' : this.todos ? 'em todos os meses' : `em ${mesFalado(this.mes).replace(` de ${this.atual.slice(0, 4)}`, '')}`);
    situacao = $derived(this.pedido.situacao as Situacao | undefined);
    termo = $derived((this.pedido.busca ?? '').trim());

    #dentro = (d: string) => {
        const { de, ate } = this.dados!.periodo;
        return (!de || d >= de) && (!ate || d <= ate);
    };
    #textos = $derived(new Map((this.dados?.itens ?? []).map((r) => [r.id, achatar([
        r.descricao, r.cliente?.nome, r.revenda?.nome, r.documento, r.documento && comoDocumento(r.documento), TIPOS[r.tipo], reais(r.valor), (r.valor / 100).toFixed(2).replace('.', ','), r.competencia && mesCurto(r.competencia),
    ].filter(Boolean).join('\n'))])));
    #palavras = $derived(achatar(this.termo).split(/\s+/).filter(Boolean));
    /** O que os filtros escolhem, sem a situação nem o mês. */
    #recorte = $derived.by(() => {
        const { cliente, revenda, tipo } = this.pedido;
        return (this.dados?.itens ?? []).filter((r) => this.#palavras.every((p) => this.#textos.get(r.id)!.includes(p))
            && (!cliente || String(r.cliente?.id) === cliente) && (!revenda || (r.revenda ? String(r.revenda.id) : 'sem') === revenda) && (!tipo || r.tipo === tipo));
    });
    /** Previsto é sempre mensalidade de revenda, sem cliente. */
    previstas = $derived.by(() => {
        const { cliente, revenda, tipo } = this.pedido;
        if (cliente || (tipo && tipo !== 'locacao_sistema')) return [];
        return (this.dados?.previstas ?? []).filter((p) => (!revenda || String(p.revenda.id) === revenda) && this.#palavras.every((x) => achatar(`${p.revenda.nome}\n${reais(p.valor)}\nprevista`).includes(x)));
    });

    abertas = $derived(this.#recorte.filter((r) => r.status === 'pendente').sort((a, b) => a.vencimento.localeCompare(b.vencimento) || a.id - b.id));
    atrasadas = $derived(this.abertas.filter((r) => r.vencimento < this.hoje));
    aVencer = $derived(this.abertas.filter((r) => r.vencimento >= this.hoje));
    recebidas = $derived(this.#recorte.filter((r) => r.status === 'pago' && this.#dentro(r.pago_em ?? r.vencimento)).sort((a, b) => (b.pago_em ?? b.vencimento).localeCompare(a.pago_em ?? a.vencimento) || b.id - a.id));
    noMes = $derived(this.abertas.filter((r) => this.#dentro(r.vencimento)));

    #grupo = (chave: string, nome: string, receitas: Receita[], mais: Partial<Grupo> = {}): Grupo => ({ chave, nome, receitas, soma: receitas.reduce((n, r) => n + r.valor, 0), ...mais });
    grupos = $derived.by((): Grupo[] => {
        if (!this.dados) return [];
        const g = this.#grupo;
        const { situacao, atrasadas, aVencer, recebidas } = this;
        const recebidasEm = (l: Receita[]) => ({ soma: l.reduce((n, r) => n + recebido(r), 0), cor: 'good' });
        const canceladas = this.#recorte.filter((r) => r.status === 'cancelado' && this.#dentro(r.vencimento));
        const todas = ((): Grupo[] => {
            if (situacao === 'atraso') {
                const faixa = (de: number, ate: number) => atrasadas.filter((r) => { const n = diasEntre(r.vencimento, this.hoje); return n >= de && n <= ate; });
                return [g('mais', 'Mais de 30 dias', faixa(31, 1e6), { cor: 'crit' }), g('meio', 'De 16 a 30 dias', faixa(16, 30), { cor: 'crit' }), g('pouco', 'Até 15 dias', faixa(1, 15), { cor: 'crit' })];
            }
            if (situacao === 'aberta') return [g('atraso', 'Em atraso', atrasadas, { cor: 'crit' }), g('vencer', 'A vencer', aVencer)];
            if (situacao === 'recebida') return [g('recebidas', 'Recebidas', recebidas, recebidasEm(recebidas))];
            if (situacao === 'cancelada') return [g('canceladas', 'Canceladas', canceladas)];
            // O que atrasou continua por receber: aparece no mês de hoje, venha de quando vier.
            const comHoje = this.#dentro(this.hoje);
            const outroDia = this.#recorte.filter((r) => r.status === 'pago' && !recebidas.includes(r) && this.#dentro(r.vencimento));
            return [
                g('atraso', 'Em atraso', comHoje ? atrasadas : atrasadas.filter((r) => this.#dentro(r.vencimento)), { cor: 'crit' }),
                g('vencer', 'A vencer', aVencer.filter((r) => this.#dentro(r.vencimento))),
                g('previstas', 'Previstas', [], { previstas: this.previstas, soma: this.previstas.reduce((n, p) => n + p.valor, 0), nota: 'Pela conta de hoje do Faturamento. Viram cobrança no fechamento do mês.' }),
                g('recebidas', 'Recebidas', recebidas, recebidasEm(recebidas)),
                g('outro-dia', 'Venciam aqui e foram recebidas em outro mês', outroDia, recebidasEm(outroDia)),
                g('canceladas', 'Canceladas', canceladas),
            ];
        })();
        return todas.filter((x) => x.receitas.length || x.previstas?.length);
    });
    quantas = $derived(this.grupos.reduce((n, g) => n + g.receitas.length + (g.previstas?.length ?? 0), 0));
    /** Quem saiu da lista sai também da escolha. */
    escolhidas = $derived(this.grupos.flatMap((g) => g.receitas).filter((r) => r.status === 'pendente' && this.marcadas.has(r.id)));

    #recorteDe(chave: 'revenda' | 'tipo', rotulo: string, valores: Omit<Valor, 'n'>[], de: (r: Receita, v: string) => boolean): Recorte {
        const escolhido = this.pedido[chave];
        return {
            chave, rotulo, escolhidos: escolhido ? [escolhido] : [],
            valores: valores.map((v): Valor => ({ ...v, n: (this.dados?.itens ?? []).filter((r) => de(r, v.valor)).length })).filter((v) => v.n || v.valor === escolhido),
            alternar: (v) => this.filtrar({ [chave]: this.pedido[chave] === v ? undefined : v }),
        };
    }
    daRevenda = $derived.by(() => {
        const nomes = new Map((this.dados?.itens ?? []).filter((r) => r.revenda).map((r) => [String(r.revenda!.id), r.revenda!.nome]));
        const r = this.#recorteDe('revenda', 'Revenda', [...[...nomes].map(([valor, rotulo]) => ({ valor, rotulo })), { valor: 'sem', rotulo: 'Sem revenda' }], (x, v) => (x.revenda ? String(x.revenda.id) : 'sem') === v);
        r.valores.sort((a, b) => Number(a.valor === 'sem') - Number(b.valor === 'sem') || a.rotulo.localeCompare(b.rotulo, 'pt-BR'));
        return r;
    });
    doTipo = $derived(this.#recorteDe('tipo', 'Tipo', Object.entries(TIPOS).map(([valor, rotulo]) => ({ valor, rotulo })), (r, v) => r.tipo === v));
    clienteEscolhido = $derived(this.pedido.cliente ? this.dados?.itens.find((r) => String(r.cliente?.id) === this.pedido.cliente)?.cliente?.nome ?? 'Este cliente' : '');
    filtrando = $derived([this.termo, this.pedido.cliente, this.pedido.revenda, this.pedido.tipo, this.pedido.situacao].some(Boolean));

    contexto = $derived(this.quantas ? plural(this.quantas, 'receita', 'receitas') : '');
    aberta = $derived(Math.trunc(Number(this.pedido.ver)) || null);
    conta = (id: number | null) => this.dados?.contas.find((c) => c.id === id);
    ativas = $derived(this.dados?.contas.filter((c) => c.ativa) ?? []);

    #escrever(p: Pedido) {
        const era = this.#consulta;
        this.pedido = p;
        const q = new URLSearchParams(CHAVES.map((k) => [k, p[k] ?? '']).filter(([, v]) => v)).toString();
        history.replaceState(null, '', q ? `receitas?${q}` : 'receitas');
        if (era !== this.#consulta && ui.tela === 'receitas') this.carregar();
    }
    filtrar = (p: Pedido) => { this.marcadas.clear(); this.#escrever({ ...this.pedido, ...p }); };
    trocarSituacao = (s: Situacao) => this.filtrar({ situacao: this.situacao === s ? undefined : s });
    limpar = () => this.filtrar({ busca: undefined, cliente: undefined, revenda: undefined, tipo: undefined, situacao: undefined });
    trocarMes = (mes: string) => { if (valido(mes)) this.filtrar({ mes: mes === this.atual ? undefined : mes, de: undefined, ate: undefined }); };
    /** Começa pelo mês que já estava na tela. */
    escolherDatas = () => this.filtrar({ mes: undefined, de: `${this.mes}-01`, ate: fimDoMes(this.mes) });
    abrir = (id: number | null) => this.#escrever({ ...this.pedido, ver: id ? String(id) : undefined });
    marcar(id: number) {
        if (!this.marcadas.delete(id)) this.marcadas.add(id);
    }
    marcarGrupo(l: Receita[]) {
        const todas = l.every((r) => this.marcadas.has(r.id));
        for (const r of l) if (todas) this.marcadas.delete(r.id); else this.marcadas.add(r.id);
    }
    /** Pelo menu: começa no mês de hoje, e o "voltar" do navegador volta. */
    ir(p: Pedido) {
        history.pushState(null, '', 'receitas');
        this.marcadas.clear();
        this.#escrever(p.cliente && !p.mes ? { ...p, mes: 'todos' } : p);
    }
    lerEndereco() {
        const era = this.#consulta;
        this.marcadas.clear();
        this.pedido = doEndereco();
        if (era !== this.#consulta && ui.tela === 'receitas') this.carregar();
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        const consulta = this.#consulta;
        this.carregando = true;
        this.#velho = false;
        try {
            const d = await pedir<Completo>('GET', `api/receitas?${consulta}`, undefined, em.signal);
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
        if (ui.tela === 'receitas' && document.visibilityState === 'visible') this.carregar();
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
            this.criando = this.recebendo = null;
            this.marcadas.clear();
        };
    }

    ficha = (id: number, sinal: AbortSignal) => pedir<Ficha>('GET', `api/receitas/${id}`, undefined, sinal);
    /** Lidas uma vez por visita: mudam pouco, e só os formulários precisam. */
    listas() {
        return (this.#listas ??= pedir<Listas>('GET', 'api/receitas/listas').catch((e) => { this.#listas = undefined; throw e; }));
    }

    /** Grava e mostra como ficou. Recusou também relê: pode ser que outra pessoa já tenha mexido. */
    async mandar(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, `api/receitas/${caminho}`, corpo);
        await this.carregar();
        return deu;
    }
    /** Para as janelas: devolve a frase da recusa, que aparece nelas mesmas. Vazia, deu certo. */
    async gravar(caminho: string, corpo: object): Promise<{ erro: string; id?: number }> {
        try {
            const { aviso, id } = await pedir<{ aviso: string; id?: number }>('POST', `api/receitas${caminho}`, corpo);
            avisar(aviso);
            await this.carregar();
            return { erro: '', id };
        } catch (e) {
            await this.carregar();
            return { erro: frase(e) };
        }
    }
}

export const receitas = new Receitas();

/** "Dezembro de 2026" */
export const nomeDoMes = (m: string) => comMaiuscula(mesFalado(m));
export const opcoesDe = (l: Nome[], vazio: string) => [['', vazio], ...l.map((x) => [String(x.id), x.nome])] as [string, string][];
