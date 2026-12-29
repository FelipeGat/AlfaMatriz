import { pedir } from '../api';
import { diasEntre, somarDias } from '../dias';
import { filtros } from '../filtros.svelte';
import { manutencao } from '../manutencao/estado.svelte';
import { quadro } from '../quadro.svelte';
import { frase } from '../recados.svelte';
import { diaEMes, diaIso, diaInteiro, plural } from '../texto';
import type { Etapa, Sistema, Tarefa } from '../tipos';
import { ui } from '../ui.svelte';
import type { Completo, Historia, Projeto } from './tipos';

/** O que já saiu da fila. */
export const ANDANDO = ['em_desenvolvimento', 'em_revisao', 'em_staging', 'em_producao'] as const;
export const CASAS = ['fila', ...ANDANDO] as const;
export type Casa = (typeof CASAS)[number];
export const nomeDaCasa = (c: Casa) => (c === 'fila' ? 'Na fila' : quadro.etapa(c).rotulo);
/** Sem o "Em", que se repete: lado a lado no celular, não caberia. */
export const nomeCurtoDaCasa = (c: Casa) => { const n = nomeDaCasa(c).replace(/^(Em|Na) /, ''); return n.charAt(0).toUpperCase() + n.slice(1); };
const casaDe = (e: Etapa): Casa | null => (e === 'aberta' || e === 'backlog' ? 'fila' : (ANDANDO as readonly string[]).includes(e) ? (e as Casa) : null);

/** Tanto tempo na mesma etapa já não é andamento. */
export const DIAS_PARADA = 14;
export const PROBLEMAS = {
    travada: { nome: 'Travada', uma: 'travada', varias: 'travadas', cor: 'crit' },
    vencida: { nome: 'Prazo vencido', uma: 'vencida', varias: 'vencidas', cor: 'crit' },
    pergunta: { nome: 'Espera resposta', uma: 'sem resposta', varias: 'sem resposta', cor: 'warn' },
    parada: { nome: 'Parada', uma: 'parada', varias: 'paradas', cor: 'warn' },
} as const;
export type Problema = keyof typeof PROBLEMAS;
/** Um só por tarefa, o mais grave: assim a soma é a de tarefas. */
export function problemaDe(t: Tarefa, hoje: string): Problema | null {
    if (t.bloqueio) return 'travada';
    if (t.prazo && t.prazo < hoje) return 'vencida';
    if (t.pergunta) return 'pergunta';
    return casaDe(t.etapa) !== 'fila' && quadro.agora - t.entrou_em > DIAS_PARADA * 86_400 ? 'parada' : null;
}
export interface Linha {
    s: Sistema;
    casas: Record<Casa, Tarefa[]>;
    andando: number;
    emperradas: { t: Tarefa; por: Problema }[];
    /** Quem está com alguma na mão, de quem tem mais para quem tem menos. */
    gente: string[];
    h: Projeto | undefined;
}
/** "3 paradas, 2 travadas". */
export function porQue(l: Linha): string {
    return (Object.keys(PROBLEMAS) as Problema[]).flatMap((p) => {
        const n = l.emperradas.filter((x) => x.por === p).length;
        return n ? [`${n} ${PROBLEMAS[p][n === 1 ? 'uma' : 'varias']}`.replaceAll(' ', '\u00a0')] : [];
    }).join(', ');
}
/** "Hoje", "Ontem", "há 17 dias" ou a data. */
export function faz(dia: string, hoje: string): string {
    const n = diasEntre(dia, hoje);
    return n <= 0 ? 'Hoje' : n === 1 ? 'Ontem' : n <= 60 ? `há ${n} dias` : diaInteiro(dia);
}
/** O changelog antigo guardou de tudo neste campo. Só mostra o que é versão. */
export const versao = (v: string | null) => (v && /^([a-z]+-)?v\d/i.test(v) ? v : null);
/** "16/12 a 22/12", da mais antiga à que termina hoje. */
export const semana = (i: number, hoje: string) => {
    const fim = somarDias(hoje, (i - 7) * 7);
    return { de: diaEMes(somarDias(fim, -6)), ate: diaEMes(fim) };
};

export type Pedido = Partial<Record<'ver' | 'so', string>>;
const RITMO = 5 * 60_000;
const doEndereco = (): Pedido => Object.fromEntries([...new URLSearchParams(location.search)].filter(([k, v]) => v && ['ver', 'so'].includes(k)));

/** Por onde anda o trabalho de cada produto. O que está em curso vem do quadro, ao vivo; o que passou, do servidor. */
class Projetos {
    pedido = $state.raw<Pedido>(ui.tela === 'projetos' ? doEndereco() : {});
    dados = $state.raw<Completo | null>(null);
    erro = $state('');
    carregando = $state(false);
    /** A etapa em que a pessoa clicou, para o painel já abrir nela. */
    casa = $state<Casa | null>(null);
    /** Os que acabaram de mudar, para a tela apontar. */
    mudaram = $derived(new Set([...quadro.mudaram].map((id) => quadro.tarefas.get(id)?.sistema)));
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;

    hoje = $derived(diaIso(quadro.agora));
    linhas = $derived.by((): Linha[] => {
        const historia = new Map(this.dados?.projetos.map((p) => [p.id, p]));
        const por = new Map<number, Linha>();
        for (const s of quadro.sistemas.values()) {
            if (s.ativo && s.natureza !== 'vixcard') por.set(s.id, { s, casas: { fila: [], em_desenvolvimento: [], em_revisao: [], em_staging: [], em_producao: [] }, andando: 0, emperradas: [], gente: [], h: historia.get(s.id) });
        }
        const mao = new Map<Linha, Map<string, number>>();
        for (const t of quadro.tarefas.values()) {
            const [l, casa] = [t.sistema && por.get(t.sistema), casaDe(t.etapa)];
            if (!l || !casa) continue;
            l.casas[casa].push(t);
            const p = problemaDe(t, this.hoje);
            if (p) l.emperradas.push({ t, por: p });
            if (casa === 'fila') continue;
            l.andando++;
            const nome = quadro.nome(t.responsavel);
            if (!nome) continue;
            if (!mao.has(l)) mao.set(l, new Map());
            mao.get(l)!.set(nome, (mao.get(l)!.get(nome) ?? 0) + 1);
        }
        for (const [l, m] of mao) l.gente = [...m].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0], 'pt-BR')).map(([n]) => n);
        return [...por.values()].sort((a, b) => b.andando - a.andando || b.casas.fila.length - a.casas.fila.length || a.s.nome.localeCompare(b.s.nome, 'pt-BR'));
    });
    comProblema = $derived(this.linhas.filter((l) => l.emperradas.length));
    soEmperradas = $derived(this.pedido.so === 'emperradas' && this.comProblema.length > 0);
    lista = $derived(this.soEmperradas ? this.comProblema : this.linhas);
    ativos = $derived(this.linhas.filter((l) => l.andando));
    semSistema = $derived([...quadro.tarefas.values()].filter((t) => !t.sistema).length);
    aberto = $derived(Math.trunc(Number(this.pedido.ver)) || null);
    atual = $derived(this.linhas.find((l) => l.s.id === this.aberto));
    /** A casa mais cheia dá o tom das outras. */
    maior = $derived(Math.max(1, ...this.linhas.flatMap((l) => ANDANDO.map((c) => l.casas[c].length))));
    maiorFila = $derived(Math.max(1, ...this.linhas.map((l) => l.casas.fila.length)));

    contexto = $derived(this.linhas.length ? `${plural(this.linhas.length, 'projeto', 'projetos')} · ${this.ativos.length} em andamento` : '');

    /** O fundo da casa: quanto mais tarefas, mais forte. A fila é cinza, porque ainda não é trabalho. */
    fundo(casa: Casa, n: number): string | undefined {
        if (!n) return undefined;
        if (casa === 'fila') return `rgb(var(--ink) / ${(0.05 + 0.09 * Math.sqrt(n / this.maiorFila)).toFixed(3)})`;
        return `rgb(var(--brand) / ${(0.1 + 0.32 * Math.sqrt(n / this.maior)).toFixed(3)})`;
    }

    #escrever(p: Pedido) {
        this.pedido = p;
        const q = new URLSearchParams(Object.entries(p).filter((x): x is [string, string] => !!x[1])).toString();
        history.replaceState(null, '', q ? `projetos?${q}` : 'projetos');
    }
    filtrarEmperradas = () => this.#escrever({ ...this.pedido, so: this.soEmperradas ? undefined : 'emperradas' });
    abrir = (id: number | null, casa: Casa | null = null) => {
        this.casa = casa;
        this.#escrever({ ...this.pedido, ver: id ? String(id) : undefined });
    };
    /** Pelo menu: começa limpo, e o "voltar" do navegador volta. */
    ir(p: Pedido) {
        history.pushState(null, '', 'projetos');
        this.#escrever(p);
    }
    lerEndereco() {
        this.casa = null;
        this.pedido = doEndereco();
    }
    verNoQuadro(sistema: string) {
        filtros.limpar();
        ui.aba = 'quadro';
        ui.irPara('tarefas');
        filtros.sistema = sistema;
    }
    verAtualizacoes(id: number) {
        manutencao.ir({ aba: 'atualizacoes', sistema: String(id) });
        ui.tela = 'manutencao';
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        this.#velho = false;
        try {
            this.dados = await pedir<Completo>('GET', 'api/projetos', undefined, em.signal);
            this.#lidoEm = quadro.agora;
            this.erro = '';
        } catch (e) {
            if (em.signal.aborted) return;
            this.erro = frase(e);
        }
        this.carregando = false;
    }
    /** O quadro mudou, ou saiu um changelog: pode ter sido uma entrega. */
    receber() {
        this.#velho = true;
        if (ui.tela === 'projetos' && document.visibilityState === 'visible') this.carregar();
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
        };
    }
    historia = (id: number, sinal: AbortSignal) => pedir<Historia>('GET', `api/projetos/${id}`, undefined, sinal);
}

export const projetos = new Projetos();
