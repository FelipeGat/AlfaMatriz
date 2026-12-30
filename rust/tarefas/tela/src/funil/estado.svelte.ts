import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { ehDia, somarMeses } from '../dias';
import { quadro } from '../quadro.svelte';
import { fazer } from '../recados.svelte';
import type { Recorte, Valor } from '../recortes.svelte';
import { acha, achatar, diaIso, plural } from '../texto';
import { guardar, ler, ui } from '../ui.svelte';
import type { Completo, Estagio, Historia, Lead } from './tipos';

export const GANHO: Estagio = 'cliente_ativo';
export const PERDIDO: Estagio = 'perdido';
export const aberto = (l: Lead) => l.estagio !== GANHO && l.estagio !== PERDIDO;

export type Temperatura = 'quente' | 'esfriando' | 'frio';
export const TEMPERATURAS: Record<Temperatura, { rotulo: string; cor: string; dica: string }> = {
    quente: { rotulo: 'Quentes', cor: 'good', dica: 'Mudou de estágio há menos de 7 dias' },
    esfriando: { rotulo: 'Esfriando', cor: 'warn', dica: 'No mesmo estágio há 7 dias ou mais' },
    frio: { rotulo: 'Frios', cor: 'crit', dica: 'No mesmo estágio há 15 dias ou mais' },
};
const PERIODOS = { mes_atual: 'Entraram neste mês', mes_anterior: 'Entraram no mês passado', personalizado: 'Escolher as datas' } as const;
type Periodo = keyof typeof PERIODOS;

export type Pedido = Partial<Record<'busca' | 'periodo' | 'periodo_de' | 'periodo_ate' | 'temperatura' | 'revenda' | 'origem' | 'interesse' | 'sistema' | 'lead', string>>;
/** O servidor avisa quando algo muda. Isto é a rede para quando a ligação cai sem dizer. */
const RITMO = 5 * 60_000;
const CHEIA = 'alfamatriz:funil-tela-cheia';
const RECOLHIDOS = 'alfamatriz:funil-estagios-recolhidos';

const doEndereco = () => Object.fromEntries([...new URLSearchParams(location.search)].filter(([, v]) => v)) as Pedido;
function guardados(): Record<string, boolean> {
    try { return JSON.parse(ler(RECOLHIDOS) ?? '{}'); } catch { return {}; }
}

/** O Funil de Vendas. O endereço diz os filtros e o lead aberto: o F5 e o link copiado abrem igual. */
class Funil {
    pedido = $state.raw<Pedido>(ui.tela === 'funil' ? doEndereco() : {});
    dados = $state.raw<Completo | null>(null);
    erro = $state('');
    carregando = $state(false);
    /** Os cards que acabaram de mudar, para a tela apontar. */
    mudaram = new SvelteSet<number>();
    /** Quer mudar de estágio, mas falta a pessoa dizer algo: por que perdeu, ou que quer mesmo criar o cliente. */
    pendente = $state.raw<{ lead: Lead; para: Estagio } | null>(null);
    criando = $state(false);
    /** O card com a lista de estágios aberta. */
    menu = $state<number | null>(null);
    noCelular = $state<Estagio>('lead');
    telaCheia = $state(ler(CHEIA) === '1');
    recolhidos = $state(guardados());
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;

    aberto = $derived(Math.trunc(Number(this.pedido.lead)) || null);
    lead = $derived(this.dados?.leads.find((l) => l.id === this.aberto));
    termo = $derived((this.pedido.busca ?? '').trim());
    periodo = $derived(this.pedido.periodo && this.pedido.periodo in PERIODOS ? (this.pedido.periodo as Periodo) : null);
    temperatura = $derived(this.pedido.temperatura && this.pedido.temperatura in TEMPERATURAS ? (this.pedido.temperatura as Temperatura) : null);
    /** Os dias de entrada que valem, com as duas pontas. */
    faixa = $derived.by((): [string, string] | null => {
        const hoje = diaIso(quadro.agora);
        const primeiro = `${hoje.slice(0, 8)}01`;
        if (this.periodo === 'mes_atual') return [primeiro, hoje];
        if (this.periodo === 'mes_anterior') return [somarMeses(primeiro, -1), diaIso(Date.parse(`${primeiro}T12:00:00Z`) / 1000 - 86400)];
        if (this.periodo !== 'personalizado') return null;
        const de = ehDia(this.pedido.periodo_de ?? null) ? this.pedido.periodo_de! : primeiro;
        const ate = ehDia(this.pedido.periodo_ate ?? null) ? this.pedido.periodo_ate! : hoje;
        return de <= ate ? [de, ate] : [ate, de];
    });

    dias = (l: Lead) => Math.max(0, Math.floor((quadro.agora - l.desde) / 86400));
    /** Quem fechou ou se perdeu não esfria mais. */
    temperaturaDe(l: Lead): Temperatura | null {
        if (!aberto(l)) return null;
        const d = this.dias(l);
        return d >= 15 ? 'frio' : d >= 7 ? 'esfriando' : 'quente';
    }
    interesse = (chave: string) => this.dados?.interesses.find((i) => i[0] === chave)?.[1] ?? chave;
    motivo = (chave: string | null) => this.dados?.motivos.find((m) => m[0] === chave)?.[1] ?? 'Sem motivo registrado';
    estagio = (chave: Estagio) => this.dados!.estagios.find((e) => e.chave === chave)!;

    /** O texto onde a busca procura, já sem acento. */
    #textos = $derived(new Map((this.dados?.leads ?? []).map((l) => [l.id, achatar([
        l.nome, l.email, l.telefone, l.cpf_cnpj, l.cpf_cnpj?.replace(/\W/g, ''), l.revenda_nome ?? 'Venda direta', quadro.sistema(l.sistema)?.nome, this.interesse(l.interesse),
        l.origem, l.vendedor, l.proximo_passo, l.observacoes, l.estagio === PERDIDO ? this.motivo(l.motivo_perda) : '',
    ].filter(Boolean).join('\n'))])));
    #noPeriodo = $derived.by(() => {
        const { faixa } = this;
        return (this.dados?.leads ?? []).filter((l) => { const d = diaIso(l.criado); return !faixa || (d >= faixa[0] && d <= faixa[1]); });
    });
    /** O recorte dos números. A busca e a temperatura só escolhem o que se vê: mudariam a taxa de conversão sem sentido. */
    base = $derived.by(() => {
        const { revenda, origem, interesse, sistema } = this.pedido;
        return this.#noPeriodo.filter((l) => (!revenda || (l.revenda ? String(l.revenda) : 'direta') === revenda) && (!origem || (l.origem ?? 'sem') === origem)
            && (!interesse || l.interesse === interesse) && (!sistema || String(l.sistema) === sistema));
    });
    /** Quantos há de cada temperatura, para os botões dizerem. */
    porTemperatura = $derived(this.base.reduce((n, l) => { const t = this.temperaturaDe(l); if (t) n[t]++; return n; }, { quente: 0, esfriando: 0, frio: 0 }));
    visiveis = $derived.by(() => {
        const palavras = achatar(this.termo).split(/\s+/).filter(Boolean);
        return this.base.filter((l) => (!this.temperatura || this.temperaturaDe(l) === this.temperatura) && palavras.every((p) => acha(this.#textos.get(l.id)!, p)));
    });
    colunas = $derived(Map.groupBy(this.visiveis, (l) => l.estagio));
    /** Quantos filtros valem agora. */
    quantos = $derived([this.termo, this.periodo, this.temperatura, this.pedido.revenda, this.pedido.origem, this.pedido.interesse, this.pedido.sistema].filter(Boolean).length);

    #recorte(chave: 'revenda' | 'origem' | 'interesse' | 'sistema', rotulo: string, valores: Omit<Valor, 'n'>[], de: (l: Lead) => string): Recorte {
        const conta = Map.groupBy(this.#noPeriodo, de);
        const escolhido = this.pedido[chave];
        return {
            chave, rotulo, escolhidos: escolhido ? [escolhido] : [],
            valores: valores.map((v): Valor => ({ ...v, n: conta.get(v.valor)?.length ?? 0 })).filter((v) => v.n || v.valor === escolhido).sort((a, b) => b.n! - a.n!),
            alternar: (v) => this.filtrar({ [chave]: this.pedido[chave] === v ? undefined : v }),
        };
    }
    doPeriodo = $derived.by((): Recorte => ({
        chave: 'periodo', rotulo: 'Quando o lead entrou', escolhidos: [this.periodo ?? ''],
        valores: [{ valor: '', rotulo: 'Todo o período', n: null }, ...Object.entries(PERIODOS).map(([valor, rotulo]) => ({ valor, rotulo, n: null }))],
        alternar: (v) => this.filtrar({ periodo: v || undefined, periodo_de: undefined, periodo_ate: undefined }),
    }));
    daRevenda = $derived.by(() => {
        // Pelo nome que vem no lead: a revenda pode já ter saído da lista das que se escolhe.
        const nomes = new Map((this.dados?.leads ?? []).filter((l) => l.revenda).map((l) => [String(l.revenda), l.revenda_nome ?? 'Revenda removida']));
        return this.#recorte('revenda', 'Revenda', [...[...nomes].map(([valor, rotulo]) => ({ valor, rotulo })), { valor: 'direta', rotulo: 'Venda direta' }], (l) => (l.revenda ? String(l.revenda) : 'direta'));
    });
    outros = $derived.by(() => {
        const origens = new Set([...(this.dados?.origens ?? []), ...(this.dados?.leads ?? []).flatMap((l) => l.origem ?? [])]);
        return [
            this.#recorte('origem', 'Origem', [...[...origens].map((o) => ({ valor: o, rotulo: o })), { valor: 'sem', rotulo: 'Sem origem' }], (l) => l.origem ?? 'sem'),
            this.#recorte('interesse', 'Interesse', (this.dados?.interesses ?? []).map(([valor, rotulo]) => ({ valor, rotulo })), (l) => l.interesse),
            this.#recorte('sistema', 'Sistema', [...quadro.sistemas.values()].map((s) => ({ valor: String(s.id), rotulo: s.nome, sistema: s })), (l) => String(l.sistema ?? '')),
        ].filter((r) => r.valores.length);
    });

    contexto = $derived.by(() => {
        if (!this.dados) return '';
        const total = plural(this.dados.leads.length, 'lead', 'leads');
        return `${this.quantos ? `${this.visiveis.length} de ` : ''}${total}${quadro.eu.funil.so_os_meus ? ' da sua carteira' : ''}`;
    });

    #escrever(p: Pedido) {
        this.pedido = p;
        const q = new URLSearchParams(Object.entries(p).filter((x): x is [string, string] => !!x[1])).toString();
        history.replaceState(null, '', q ? `funil?${q}` : 'funil');
    }
    filtrar = (p: Pedido) => this.#escrever({ ...this.pedido, ...p });
    limpar = () => this.#escrever(this.pedido.lead ? { lead: this.pedido.lead } : {});
    abrir(id: number | null) {
        this.menu = null;
        this.filtrar({ lead: id ? String(id) : undefined });
    }
    /** Pelo menu: começa limpo, e o "voltar" do navegador volta. */
    ir(p: Pedido) {
        history.pushState(null, '', 'funil');
        this.#escrever(p);
    }
    lerEndereco() {
        this.pedido = doEndereco();
    }
    trocarTelaCheia() {
        this.telaCheia = !this.telaCheia;
        guardar(CHEIA, this.telaCheia ? '1' : '0');
    }
    recolher(e: Estagio, sim: boolean) {
        this.recolhidos[e] = sim;
        guardar(RECOLHIDOS, JSON.stringify(this.recolhidos));
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        this.#velho = false;
        try {
            const d = await pedir<Completo>('GET', 'api/funil', undefined, em.signal);
            if (this.dados && this.dados.marca !== d.marca) {
                const antes = new Map(this.dados.leads.map((l) => [l.id, JSON.stringify(l)]));
                for (const l of d.leads) if (antes.get(l.id) !== JSON.stringify(l)) this.#apontar(l.id);
            }
            this.dados = d;
            this.#lidoEm = quadro.agora;
            this.erro = '';
        } catch (e) {
            if (em.signal.aborted) return;
            this.erro = (e as Error).message;
        }
        this.carregando = false;
    }
    #apontar(id: number) {
        this.mudaram.add(id);
        setTimeout(() => this.mudaram.delete(id), 1800);
    }
    /** O servidor diz como o funil está agora. */
    receber(marca: string) {
        if (marca === this.dados?.marca) return;
        this.#velho = true;
        if (ui.tela === 'funil' && document.visibilityState === 'visible') this.carregar();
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
            this.menu = this.pendente = null;
        };
    }

    historia = (id: number, sinal: AbortSignal) => pedir<Historia>('GET', `api/funil/${id}`, undefined, sinal);
    /** Grava e mostra como ficou. Recusou também relê: pode ser que outra pessoa já tenha mexido. */
    async mandar(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, `api/funil${caminho}`, corpo);
        await this.carregar();
        return deu;
    }
    /** Muda de estágio. Perder pede o motivo, e fechar pela primeira vez cria o cliente: os dois perguntam antes. */
    mover(l: Lead, para: Estagio) {
        this.menu = null;
        if (l.estagio === para) return;
        if (para === PERDIDO || (para === GANHO && !l.cliente)) this.pendente = { lead: l, para };
        else this.gravarMudanca(l, para);
    }
    async gravarMudanca(l: Lead, para: Estagio, motivo?: string): Promise<boolean> {
        // O card já aparece no lugar novo. Se o servidor recusar, a leitura seguinte desfaz.
        this.dados = { ...this.dados!, leads: this.dados!.leads.map((x) => (x.id === l.id ? { ...x, estagio: para, desde: quadro.agora, motivo_perda: motivo ?? null } : x)) };
        this.#apontar(l.id);
        return this.mandar('POST', `/${l.id}/mover`, { de: l.estagio, para, motivo });
    }
}

export const funil = new Funil();
