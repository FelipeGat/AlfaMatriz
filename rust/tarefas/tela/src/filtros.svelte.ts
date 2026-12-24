import { pedir } from './api';
import { quadro } from './quadro.svelte';
import { achatar, PRIORIDADES, TIPOS } from './texto';
import type { Etapa, Prioridade, Tarefa } from './tipos';
import { ui } from './ui.svelte';

export const SITUACOES = {
    esperando_mim: 'Só as que esperam por você',
    travadas: 'Só as travadas',
    em_curso: 'Só as em curso',
    prontas: 'Só as prontas p/ subir',
    para_arquivar: 'Só as paradas (p/ arquivar)',
} as const;
export type Situacao = keyof typeof SITUACOES;
export type Raias = 'nenhuma' | 'responsavel' | 'sistema';

export const naSituacao: Record<Situacao, (t: Tarefa) => boolean> = {
    esperando_mim: (t) => t.pergunta?.para === quadro.eu.id,
    travadas: (t) => !!t.bloqueio,
    em_curso: (t) => !t.bloqueio,
    prontas: (t) => t.etapa === 'em_staging' && !!t.veredito?.aprovado,
    para_arquivar: (t) => t.parada,
};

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
    #doServidor = $state.raw<ReadonlySet<number>>(new Set());
    #procurado = '';

    constructor() {
        const p = new URLSearchParams(location.search);
        this.busca = p.get('busca') ?? '';
        this.sistema = p.get('sistema') ?? '';
        this.responsavel = p.get('responsavel') ?? '';
        this.tipo = p.get('tipo') ?? '';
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

    /** O que está recortando a tela, e como tirar cada um. */
    recortes = $derived.by((): { chave: string; rotulo: string; tirar: () => void }[] => {
        const lista: { chave: string; rotulo: string; tirar: () => void }[] = [];
        const por = (chave: string, rotulo: string, tirar: () => void) => lista.push({ chave, rotulo, tirar });
        if (this.busca.trim()) por('busca', `"${this.busca.trim()}"`, () => (this.busca = ''));
        if (this.sistema) por('sistema', this.sistema === 'sem' ? 'Sem sistema' : quadro.sistema(Number(this.sistema))?.nome ?? 'Sistema', () => (this.sistema = ''));
        if (this.responsavel) por('responsavel', this.responsavel === 'sem' ? 'Sem responsável' : quadro.nome(Number(this.responsavel)) ?? 'Responsável', () => (this.responsavel = ''));
        if (this.tipo) por('tipo', TIPOS[this.tipo as keyof typeof TIPOS] ?? this.tipo, () => (this.tipo = ''));
        for (const p of this.prioridades) por(`prioridade-${p}`, PRIORIDADES[p]?.rotulo ?? p, () => (this.prioridades = this.prioridades.filter((x) => x !== p)));
        if (this.situacao && ui.aba === 'quadro') por('situacao', SITUACOES[this.situacao], () => (this.situacao = ''));
        if (this.motivo && ui.aba === 'arquivadas') por('motivo', quadro.motivosDoArquivo.find(([m]) => m === this.motivo)?.[1] ?? this.motivo, () => (this.motivo = ''));
        if (this.desfecho && ui.aba === 'historico') por('desfecho', this.desfecho === 'concluida' ? 'Concluída' : 'Cancelada', () => (this.desfecho = ''));
        return lista;
    });
    get quantos() {
        return this.recortes.length;
    }

    limpar() {
        this.busca = this.sistema = this.responsavel = this.tipo = this.situacao = this.motivo = this.desfecho = '';
        this.prioridades = [];
    }

    guardarNoEndereco() {
        const p = new URLSearchParams();
        if (ui.aba === 'historico') p.set('aba', 'historico');
        for (const campo of ['busca', 'sistema', 'responsavel', 'tipo'] as const) {
            if (this[campo].trim()) p.set(campo, this[campo].trim());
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
        for (const campo of ['busca', 'sistema', 'responsavel', 'tipo', 'desfecho'] as const) {
            if (this[campo].trim()) p.set(campo, this[campo].trim());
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
        if (chave !== this.#procurado) this.#doServidor = new Set();
        this.#procurado = chave;
        if (termo.length < 2 || ui.aba === 'historico') return () => {};
        const desistir = new AbortController();
        const espera = setTimeout(async () => {
            try {
                this.#doServidor = new Set(await pedir<number[]>('GET', `api/busca?q=${encodeURIComponent(termo)}${arquivadas ? '&arquivadas=true' : ''}`, undefined, desistir.signal));
            } catch {
                // Sem o servidor, fica valendo o que a tela já achou sozinha.
            }
        }, 200);
        return () => {
            clearTimeout(espera);
            desistir.abort();
        };
    }

    #passa = $derived.by(() => {
        const termo = achatar(this.busca.trim());
        const numero = /^#?\d+$/.test(termo) ? Number(termo.replace('#', '')) : null;
        return (t: Tarefa) => {
            if (this.sistema === 'sem' ? t.sistema : this.sistema && String(t.sistema) !== this.sistema) return false;
            if (this.responsavel === 'sem'
                ? t.responsavel
                : this.responsavel && String(t.responsavel) !== this.responsavel) return false;
            if (this.tipo && t.tipo !== this.tipo) return false;
            if (this.prioridades.length && !this.prioridades.includes(t.prioridade)) return false;
            if (this.situacao && ui.aba === 'quadro' && !naSituacao[this.situacao](t)) return false;
            if (this.motivo && ui.aba === 'arquivadas' && t.arquivada?.motivo !== this.motivo) return false;
            if (!termo) return true;
            return t.id === numero
                || this.#doServidor.has(t.id)
                || achatar([
                    t.titulo,
                    t.resumo ?? '',
                    quadro.nome(t.responsavel) ?? '',
                    quadro.sistema(t.sistema)?.nome ?? '',
                ].join('\n')).includes(termo);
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
    comoTabela = $derived(this.agrupado && this.recortes.length > 0 && !this.comoQuadro);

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
