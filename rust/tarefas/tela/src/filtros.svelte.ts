import { pedir } from './api';
import { campoDe, camposDaAba, diaValido, existe, intervalo, naData, porDatas } from './datas';
import { quadro } from './quadro.svelte';
import { temPortoes } from './regras';
import { achatar, diaIso, ORIGENS } from './texto';
import type { Etapa, Prioridade, Tarefa } from './tipos';
import { ui } from './ui.svelte';

export const SITUACOES = {
    esperando_mim: 'Esperando você',
    travadas: 'Travadas',
    em_curso: 'Não travadas',
    a_revisar: 'A aprovar na revisão',
    a_testar: 'A aprovar no staging',
    a_conferir: 'A aprovar em produção',
    // A revisão não tem aprovadas: aprovar ali já é mandar para o staging.
    prontas: 'Aprovadas no staging',
    aprovadas: 'Aprovadas em produção',
    para_arquivar: 'Paradas (p/ arquivar)',
} as const;
export type Situacao = keyof typeof SITUACOES;
export type Origem = keyof typeof ORIGENS;
export type Raias = 'nenhuma' | 'responsavel' | 'sistema';

/** Sem veredito nesta passagem. A reprovada não entra: ela espera correção, e não aprovação. */
const aAprovar = (etapa: Etapa) => (t: Tarefa) => t.etapa === etapa && temPortoes(t.tipo) && !t.veredito;

export const naSituacao: Record<Situacao, (t: Tarefa) => boolean> = {
    esperando_mim: (t) => t.pergunta?.para === quadro.eu.id,
    travadas: (t) => !!t.bloqueio,
    em_curso: (t) => !t.bloqueio,
    a_revisar: aAprovar('em_revisao'),
    a_testar: aAprovar('em_staging'),
    a_conferir: aAprovar('em_producao'),
    prontas: (t) => t.etapa === 'em_staging' && !!t.veredito?.aprovado,
    aprovadas: (t) => t.etapa === 'em_producao' && !!t.veredito?.aprovado,
    para_arquivar: (t) => t.parada,
};

/** Onde o servidor achou o termo, quando ele não está à vista no card. */
const LUGARES: Record<string, string> = {
    descricao: 'na descrição', bloqueio: 'no motivo do bloqueio', retorno: 'no motivo da devolução', versao: 'na versão',
    arquivo: 'na nota do arquivamento', conversa: 'na conversa', checklist: 'no checklist', historico: 'no histórico da tarefa',
    teste: 'no relatório de teste', anexo: 'no nome de um anexo', entrega: 'na entrega',
};

/** Se o termo está na tarefa: no que o card mostra ou no que só o servidor acha. */
export function bate(t: Tarefa, termo: string, doServidor: ReadonlyMap<number, string>): boolean {
    return termo.replace('#', '') === String(t.id)
        || doServidor.has(t.id)
        || achatar([t.titulo, t.resumo ?? '', quadro.nome(t.responsavel) ?? '', quadro.sistema(t.sistema)?.nome ?? ''].join('\n')).includes(achatar(termo));
}

/** Por que a tarefa apareceu, quando o termo não está no que o card mostra. */
export function achadoEm(t: Tarefa, procurado: string, doServidor: ReadonlyMap<number, string>): string | null {
    const termo = achatar(procurado);
    const tem = (texto?: string) => !!texto && achatar(texto).includes(termo);
    if (!termo || tem(t.titulo) || tem(t.resumo) || termo.replace('#', '') === String(t.id)) return null;
    if (tem(quadro.nome(t.responsavel))) return 'no responsável';
    if (tem(quadro.sistema(t.sistema)?.nome)) return 'no sistema';
    return LUGARES[doServidor.get(t.id) ?? ''] ?? null;
}

export interface Faixa {
    chave: string;
    titulo: string | null;
    colunas: Record<Etapa, Tarefa[]>;
    sobrecarga: boolean;
}

/**
 * O recorte da tela. Mora no endereço, com os mesmos nomes da tela atual: o link guardado
 * nos favoritos continua valendo, e o F5 não perde nada.
 */
class Filtros {
    busca = $state('');
    sistema = $state('');
    responsavel = $state('');
    tipo = $state('');
    /** Quem abriu: o vigia de logs ou uma pessoa. */
    origem = $state<Origem | ''>('');
    /** A opção escolhida (`criada_7d`) e, no "Entre datas", as duas pontas. */
    data = $state('');
    dataDe = $state('');
    dataAte = $state('');
    /** Muda uma vez por dia, e não a cada volta do relógio. */
    #hoje = $derived(diaIso(quadro.agora));
    intervalo = $derived(this.data ? intervalo(this.data, this.#hoje, this.dataDe, this.dataAte) : { de: '', ate: '' });
    /** A opção que vale na aba. "Entre datas" sem nenhuma data ainda não filtra. */
    #dataEm = (aba: string) => (this.data && camposDaAba(aba).includes(campoDe(this.data)) && (this.intervalo.de || this.intervalo.ate) ? this.data : '');
    dataAtiva = $derived(this.#dataEm(ui.aba));
    prioridades = $state<Prioridade[]>([]);
    situacao = $state<Situacao | ''>('');
    /** Só nas Arquivadas: por que saiu do quadro. */
    motivo = $state('');
    raias = $state<Raias>('nenhuma');
    /** Só no Histórico. */
    desfecho = $state<'' | 'concluida' | 'cancelada'>('');
    pagina = $state(1);
    /** Raias com filtro viram tabela. Aqui a pessoa pediu o quadro mesmo assim. */
    comoQuadro = $state(false);
    /** O que só o servidor acha: comentário, checklist, motivo, anexo. */
    #doServidor = $state.raw<ReadonlyMap<number, string>>(new Map());
    /** Quantas encerradas o mesmo recorte acharia no Histórico. */
    encerradas = $state(0);
    termo = $derived(this.busca.trim());
    #procurado = '';

    constructor() {
        // A Agenda e o Monitor também têm endereço com filtro, e o deles não é o do quadro.
        const p = new URLSearchParams(ui.tela === 'tarefas' ? location.search : '');
        this.busca = p.get('busca') ?? '';
        this.sistema = p.get('sistema') ?? '';
        this.responsavel = p.get('responsavel') ?? '';
        this.tipo = p.get('tipo') ?? '';
        const origem = p.get('origem') ?? '';
        this.origem = origem in ORIGENS ? (origem as Origem) : '';
        const data = p.get('data') ?? '';
        this.data = existe(data) ? data : '';
        this.dataDe = diaValido(p.get('data_de') ?? '');
        this.dataAte = diaValido(p.get('data_ate') ?? '');
        this.prioridades = p.getAll('prioridade[]') as Prioridade[];
        const situacao = p.get('situacao') ?? '';
        this.situacao = situacao in SITUACOES ? (situacao as Situacao) : '';
        this.motivo = p.get('motivo') ?? '';
        const raias = p.get('raias');
        this.raias = raias === 'responsavel' || raias === 'sistema' ? raias : 'nenhuma';
        const desfecho = p.get('desfecho');
        this.desfecho = desfecho === 'concluida' || desfecho === 'cancelada' ? desfecho : '';
        this.pagina = Math.max(1, Number(p.get('pagina')) || 1);
        this.comoQuadro = p.get('vista') === 'quadro';
    }

    /** Quantos recortes valem agora, a busca inclusive. */
    quantos = $derived(
        [this.termo, this.sistema, this.responsavel, this.tipo, this.origem, this.dataAtiva, ui.aba === 'quadro' && this.situacao,
            ui.aba === 'arquivadas' && this.motivo, ui.aba === 'historico' && this.desfecho].filter(Boolean).length + this.prioridades.length,
    );

    limpar() {
        this.busca = this.sistema = this.responsavel = this.tipo = this.origem = this.data = this.dataDe = this.dataAte = this.situacao = this.motivo = this.desfecho = '';
        this.prioridades = [];
    }

    guardarNoEndereco() {
        const p = new URLSearchParams();
        if (ui.aba === 'historico') p.set('aba', 'historico');
        for (const campo of ['busca', 'sistema', 'responsavel', 'tipo', 'origem'] as const) {
            if (this[campo].trim()) p.set(campo, this[campo].trim());
        }
        if (this.dataAtiva) {
            p.set('data', this.dataAtiva);
            if (porDatas(this.dataAtiva)) {
                if (this.intervalo.de) p.set('data_de', this.intervalo.de);
                if (this.intervalo.ate) p.set('data_ate', this.intervalo.ate);
            }
        }
        for (const x of this.prioridades) p.append('prioridade[]', x);
        if (ui.aba === 'arquivadas') {
            p.set('situacao', 'arquivadas');
            if (this.motivo) p.set('motivo', this.motivo);
        } else if (ui.aba === 'quadro' && this.situacao) p.set('situacao', this.situacao);
        if (ui.aba === 'historico') {
            if (this.desfecho) p.set('desfecho', this.desfecho);
            if (this.pagina > 1) p.set('pagina', String(this.pagina));
        } else {
            if (this.raias !== 'nenhuma') p.set('raias', this.raias);
            if (this.comoQuadro) p.set('vista', 'quadro');
        }
        const q = p.toString();
        history.replaceState(null, '', q ? `?${q}` : location.pathname);
    }

    /** O que vai na pergunta ao Histórico, que é paginado no servidor. */
    get paraOHistorico(): string {
        const p = new URLSearchParams({ pagina: String(this.pagina) });
        for (const campo of ['busca', 'sistema', 'responsavel', 'tipo', 'origem', 'desfecho'] as const) {
            if (this[campo].trim()) p.set(campo, this[campo].trim());
        }
        const data = this.#dataEm('historico');
        if (data) {
            // O servidor recebe os dias prontos: a conta de "últimos 7 dias" fica num lugar só.
            p.set('data', campoDe(data));
            if (this.intervalo.de) p.set('data_de', this.intervalo.de);
            if (this.intervalo.ate) p.set('data_ate', this.intervalo.ate);
        }
        if (this.prioridades.length) p.set('prioridade', this.prioridades.join(','));
        return p.toString();
    }

    /** Espera a pessoa parar de digitar. Devolve como desistir. */
    procurarNoServidor(): () => void {
        const termo = this.busca.trim();
        const arquivadas = ui.aba === 'arquivadas';
        // Quando o quadro muda, a mesma busca é refeita sem esconder o que já tinha achado.
        const chave = `${arquivadas} ${termo}`;
        if (chave !== this.#procurado) this.#doServidor = new Map();
        this.#procurado = chave;
        if (!termo || ui.aba !== 'quadro') this.encerradas = 0;
        if (termo.length < 2 || ui.aba === 'historico') return () => {};
        const desistir = new AbortController();
        const espera = setTimeout(async () => {
            // Sem o servidor, fica valendo o que a tela já achou sozinha.
            pedir<{ id: number; onde: string }[]>('GET', `api/busca?q=${encodeURIComponent(termo)}${arquivadas ? '&arquivadas=true' : ''}`, undefined, desistir.signal)
                .then((l) => (this.#doServidor = new Map(l.map((a) => [a.id, a.onde]))), () => {});
            if (ui.aba === 'quadro') {
                pedir<{ total: number }>('GET', `api/historico?${this.paraOHistorico}`, undefined, desistir.signal)
                    .then((h) => (this.encerradas = h.total), () => (this.encerradas = 0));
            }
        }, 200);
        return () => {
            clearTimeout(espera);
            desistir.abort();
        };
    }

    achadoEm = (t: Tarefa) => achadoEm(t, this.termo, this.#doServidor);

    #passa = $derived.by(() => {
        return (t: Tarefa) => {
            if (this.sistema === 'sem' ? t.sistema : this.sistema && String(t.sistema) !== this.sistema) return false;
            if (this.responsavel === 'sem'
                ? t.responsavel
                : this.responsavel && String(t.responsavel) !== this.responsavel) return false;
            if (this.tipo && t.tipo !== this.tipo) return false;
            if (this.origem && !!t.do_vigia !== (this.origem === 'vigia')) return false;
            if (this.dataAtiva && !naData(t, this.dataAtiva, this.intervalo)) return false;
            if (this.prioridades.length && !this.prioridades.includes(t.prioridade)) return false;
            if (this.situacao && ui.aba === 'quadro' && !naSituacao[this.situacao](t)) return false;
            if (this.motivo && ui.aba === 'arquivadas' && t.arquivada?.motivo !== this.motivo) return false;
            return !this.termo || bate(t, this.termo, this.#doServidor);
        };
    });

    /** As colunas do recorte, na ordem que o servidor decidiu. */
    colunas = $derived.by(() => {
        const saida = {} as Record<Etapa, Tarefa[]>;
        for (const e of quadro.etapas) {
            const daEtapa = ui.aba === 'arquivadas'
                ? (quadro.arquivadas ?? []).filter((t) => t.etapa === e.chave)
                : (quadro.ordem[e.chave] ?? []).map((id) => quadro.tarefas.get(id));
            saida[e.chave] = daEtapa.filter((t): t is Tarefa => !!t && this.#passa(t));
        }
        return saida;
    });

    visiveis = $derived(Object.values(this.colunas).reduce((n, c) => n + c.length, 0));

    /** Filtrada por uma pessoa só, a raia por pessoa repetiria o filtro: o quadro fica plano. */
    agrupado = $derived(
        (this.raias === 'responsavel' && !this.responsavel) || (this.raias === 'sistema' && !this.sistema),
    );

    /** Agrupado e filtrado, o que se quer é uma lista: a grade ficaria quase toda vazia. */
    comoTabela = $derived(this.agrupado && this.quantos > 0 && !this.comoQuadro);

    faixas = $derived.by((): Faixa[] => {
        if (!this.agrupado) return [{ chave: 'todas', titulo: null, colunas: this.colunas, sobrecarga: false }];

        const porPessoa = this.raias === 'responsavel';
        const faixas = new Map<string, Faixa>();
        for (const { chave: etapa } of quadro.etapas) {
            for (const t of this.colunas[etapa]) {
                const id = porPessoa ? t.responsavel : t.sistema;
                const chave = id === undefined ? 'sem' : String(id);
                let faixa = faixas.get(chave);
                if (!faixa) {
                    const nome = id === undefined ? undefined : porPessoa ? quadro.nome(id) : quadro.sistema(id)?.nome;
                    faixa = {
                        chave,
                        titulo: nome ?? (porPessoa ? 'Sem responsável' : 'Sem sistema'),
                        colunas: Object.fromEntries(quadro.etapas.map((e) => [e.chave, []])) as unknown as Record<Etapa, Tarefa[]>,
                        sobrecarga: false,
                    };
                    faixas.set(chave, faixa);
                }
                faixa.colunas[etapa].push(t);
            }
        }
        for (const f of faixas.values()) {
            f.sobrecarga = porPessoa && f.chave !== 'sem'
                && f.colunas.em_desenvolvimento.filter((t) => !t.bloqueio).length > 2;
        }
        // "Sem responsável" é pergunta em aberto, e não mais uma pessoa: vai por último.
        return [...faixas.values()].sort((a, b) =>
            Number(a.chave === 'sem') - Number(b.chave === 'sem') || a.titulo!.localeCompare(b.titulo!, 'pt-BR'));
    });
}

export const filtros = new Filtros();
