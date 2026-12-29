import { pedir } from './api';
import { comecoDaSemana, comoHora, dias, diasEntre, ehDia, minutos, semanaCurta, somarDias, somarMeses } from './dias';
import { quadro } from './quadro.svelte';
import { avisar, fazer, frase } from './recados.svelte';
import { diaEMes, diaIso, nomeCurto, PRIORIDADES } from './texto';
import type { Categoria, Compromisso, FaixaDaAgenda, Tarefa } from './tipos';
import { ui } from './ui.svelte';

/** O que cada cor quer dizer. As cores são as do sistema, as mesmas da Agenda antiga. */
export const CATEGORIAS: Record<Categoria, { rotulo: string; cor: string }> = {
    interna: { rotulo: 'Reunião interna', cor: 'exame' },
    cliente: { rotulo: 'Com cliente', cor: 'good' },
    desenvolvimento: { rotulo: 'Desenvolvimento', cor: 'retorno' },
    deploy: { rotulo: 'Deploy / manutenção', cor: 'warn' },
    externo: { rotulo: 'Externo / evento', cor: 'pergunta' },
    foco: { rotulo: 'Foco / pessoal', cor: 'triagem' },
};
export const corDe = (c: { categoria: Categoria }) => (CATEGORIAS[c.categoria] ?? CATEGORIAS.interna).cor;

export const DIAS_DA_LISTA = 21;
/** Prazo mais velho que isto não aparece como atrasado: já não é pendência, é esquecimento. */
const ATRASO_MAXIMO = 365;
/** Folga dos dois lados do que está na tela: andar de semana em semana não espera o servidor. */
const FOLGA = 45;

export type Visao = 'semana' | 'mes' | 'lista';

/** Prazo de tarefa ou compromisso, do jeito que uma linha da tela precisa. */
export interface Item {
    chave: string;
    dia: string;
    ordem: string;
    titulo: string;
    rotulo: string;
    meta: string;
    cor: string;
    tarefa?: Tarefa;
    compromisso?: Compromisso;
}
/** Um pedaço de compromisso dentro de um dia, em minutos. */
export interface Pedaco { dia: string; inicio: number; fim: number }
export interface Bloco extends Pedaco { c: Compromisso; coluna: number; colunas: number }
/** Os que não couberam lado a lado: viram um "+3" que abre o dia. */
export interface Resto extends Pedaco { quantos: number; colunas: number }
/** Mais que isto numa coluna de dia, e nenhum se lê. */
const LADO_A_LADO = 4;

const DIA = 1440;

/**
 * Em que horas de cada dia o compromisso acontece. Três dias das 9h às 18h são três expedientes,
 * e não um bloco de 57 horas; se o fim é mais cedo que o início, ele atravessa a noite.
 */
export function pedacos(c: Pick<Compromisso, 'data' | 'hora' | 'data_fim' | 'hora_fim'>): Pedaco[] {
    const [inicio, fim] = [minutos(c.hora), minutos(c.hora_fim)];
    const todos = dias(c.data, c.data_fim);
    if (c.data === c.data_fim || fim > inicio) return todos.map((dia) => ({ dia, inicio, fim: Math.max(fim, inicio) }));
    return todos.map((dia) => ({ dia, inicio: dia === c.data ? inicio : 0, fim: dia === c.data_fim ? fim : DIA })).filter((p) => p.fim > p.inicio);
}

/** Os que se cruzam dividem a largura; os que só se encostam, não. */
export function emColunas(lista: (Pedaco & { c: Compromisso })[]): Bloco[] {
    const blocos: Bloco[] = [];
    let grupo: Bloco[] = [];
    let livres: number[] = [];
    let fimDoGrupo = -1;
    const fechar = () => {
        for (const b of grupo) b.colunas = livres.length;
        blocos.push(...grupo);
        [grupo, livres, fimDoGrupo] = [[], [], -1];
    };
    for (const p of lista.toSorted((a, b) => a.inicio - b.inicio || b.fim - a.fim || a.c.id - b.c.id)) {
        // Um de 5 minutos ocupa na tela o mesmo que um de 15: conta como ele, senão os dois se tapam.
        const fim = Math.min(DIA, Math.max(p.fim, p.inicio + 15));
        if (p.inicio >= fimDoGrupo) fechar();
        let coluna = livres.findIndex((ate) => ate <= p.inicio);
        if (coluna < 0) coluna = livres.length;
        livres[coluna] = fim;
        fimDoGrupo = Math.max(fimDoGrupo, fim);
        grupo.push({ ...p, fim, coluna, colunas: 1 });
    }
    fechar();
    return blocos;
}

/** Troca o que não cabe por um "+N" na última coluna. */
export function semEspremer(blocos: Bloco[]): { blocos: Bloco[]; restos: Resto[] } {
    const cabem: Bloco[] = [];
    const restos: Resto[] = [];
    let atual: Resto | null = null;
    for (const b of blocos) {
        if (b.colunas <= LADO_A_LADO) cabem.push(b);
        else if (b.coluna < LADO_A_LADO - 1) cabem.push({ ...b, colunas: LADO_A_LADO });
        else if (atual && b.inicio < atual.fim) [atual.quantos, atual.fim] = [atual.quantos + 1, Math.max(atual.fim, b.fim)];
        else restos.push((atual = { dia: b.dia, inicio: b.inicio, fim: b.fim, quantos: 1, colunas: LADO_A_LADO }));
    }
    return { blocos: cabem, restos };
}

export const quando = (c: Compromisso, dia = c.data) => {
    // Um dia só, ou o mesmo horário todo dia.
    if (c.data === c.data_fim || c.hora_fim > c.hora) return `${c.hora}–${c.hora_fim}`;
    if (dia === c.data) return `começa às ${c.hora}`;
    return dia === c.data_fim ? `até ${c.hora_fim}` : 'o dia todo';
};
export type Horario = Pick<Compromisso, 'data' | 'hora' | 'data_fim' | 'hora_fim'>;
/** Terminar à meia-noite em ponto é ocupar um dia só, até o fim dele. */
export const terminaAMeiaNoite = (c: Horario) => c.hora_fim === '00:00' && diasEntre(c.data, c.data_fim) === 1;
export const viraANoite = (c: Horario) => c.data !== c.data_fim && minutos(c.hora_fim) <= minutos(c.hora) && !terminaAMeiaNoite(c);
/** O compromisso ligado a uma tarefa ou a um projeto, fora da Agenda. */
export const itemDe = (c: Compromisso): Item => ({ chave: `c${c.id}`, dia: c.data, ordem: '', titulo: c.titulo, rotulo: c.data === c.data_fim ? quando(c) : `até ${diaEMes(c.data_fim)}`, meta: nomes(c.pessoas), cor: corDe(c), compromisso: c });
/** O último dia que ele ocupa: é nele que fica a borda de estender. */
export const ultimoDia = (c: Horario) => (terminaAMeiaNoite(c) ? c.data : c.data_fim);
/** "sex, 25/12, 10:00–11:00", "25/12 a 27/12, 10:00–11:00" ou "25/12 às 22:00 até 26/12 às 01:30". */
export const porInteiro = (c: Horario) => {
    if (viraANoite(c)) return `${diaEMes(c.data)} às ${c.hora} até ${diaEMes(c.data_fim)} às ${c.hora_fim}`;
    const ate = ultimoDia(c);
    return `${ate === c.data ? `${semanaCurta(c.data)}, ${diaEMes(c.data)}` : `${diaEMes(c.data)} a ${diaEMes(ate)}`}, ${c.hora}–${c.hora_fim}`;
};
/** O que o servidor recebe: o compromisso inteiro, e do término só o jeito que a pessoa escolheu. */
export const corpoDe = (c: Omit<Compromisso, 'id' | 'criado_por'>) => ({
    titulo: c.titulo, descricao: c.descricao, categoria: c.categoria, data: c.data, hora: c.hora, duracao_modo: c.duracao_modo,
    ...(c.duracao_modo ? { duracao_horas: c.duracao_horas } : { data_fim: c.data_fim, hora_fim: c.hora_fim }),
    tarefa: c.tarefa, sistema: c.categoria === 'deploy' ? c.sistema : null, pessoas: c.pessoas,
});

export const nomes = (ids: number[]) => ids.map((id) => nomeCurto(quadro.nome(id) ?? '')).filter(Boolean).join(', ');

/** A Agenda do time: os compromissos que o servidor manda, ao lado dos prazos que já estão no quadro. */
class Agenda {
    visao = $state<Visao>('semana');
    em = $state('');
    pessoas = $state.raw<number[]>([]);
    /** O dia aberto no painel ao lado. */
    dia = $state<string | null>(null);

    erro = $state('');
    #faixa = $state.raw<(FaixaDaAgenda & { de: string; ate: string }) | null>(null);
    #marca = $state('');
    #pedido: AbortController | undefined;
    #pedindo: { de: string; ate: string } | null = null;

    hoje = $derived(diaIso(quadro.agora));
    pronta = $derived(!!this.#faixa);
    compromissos = $derived(this.#faixa?.compromissos ?? []);
    equipe = $derived(this.#faixa?.equipe ?? []);
    #comReuniao = $derived(new Set(this.#faixa?.com_reuniao));

    /** O que está na tela. */
    faixa = $derived.by(() => {
        if (this.visao === 'lista') return { de: this.hoje, ate: somarDias(this.hoje, DIAS_DA_LISTA) };
        if (this.visao === 'semana') {
            const de = comecoDaSemana(this.em);
            return { de, ate: somarDias(de, 6) };
        }
        // Sempre seis semanas: com cinco num mês e seis no outro, a grade inteira mudaria de altura.
        const de = comecoDaSemana(`${this.em.slice(0, 8)}01`);
        return { de, ate: somarDias(de, 41) };
    });

    constructor() {
        this.lerEndereco();
    }

    lerEndereco() {
        const p = new URLSearchParams(location.search);
        const visao = p.get('visao');
        const em = p.get('em');
        // No celular sete colunas não cabem: lá a Agenda abre na lista.
        const padrao = matchMedia('(max-width: 767px)').matches ? 'lista' : 'semana';
        this.visao = visao === 'semana' || visao === 'mes' || visao === 'lista' ? visao : padrao;
        this.em = ehDia(em) ? em : diaIso(Date.now() / 1000);
        this.pessoas = [...p.getAll('pessoas[]'), ...p.getAll('pessoas')].map(Number).filter(Boolean);
        // A lista não anda de data: o dia pedido abre ao lado dela.
        this.dia = this.visao === 'lista' && ehDia(em) ? em : null;
    }
    endereco = $derived.by(() => {
        const p = new URLSearchParams({ visao: this.visao });
        if (this.visao !== 'lista') p.set('em', this.em);
        for (const id of this.pessoas) p.append('pessoas[]', String(id));
        return `agenda?${p}`;
    });

    /** Muda o que se olha, e o "voltar" do navegador desfaz. */
    olhar(para: { visao?: Visao; em?: string }) {
        const antes = this.endereco;
        Object.assign(this, para);
        if (this.endereco !== antes) history.pushState(null, '', this.endereco);
    }
    andar(sentido: 1 | -1) {
        this.olhar({ em: this.visao === 'mes' ? somarMeses(this.em, sentido) : somarDias(this.em, 7 * sentido) });
    }
    /** Vai até um dia, de qualquer lugar do sistema. */
    abrirNo(dia: string) {
        this.em = dia;
        ui.irPara('agenda', this.endereco);
        this.dia = this.visao === 'lista' ? dia : null;
    }
    alternarPessoa(id: number) {
        this.pessoas = this.pessoas.includes(id) ? this.pessoas.filter((p) => p !== id) : [...this.pessoas, id];
    }

    /** Garante os compromissos destes dias, sem pedir de novo o que já tem. */
    async cobrir(de: string, ate: string) {
        const dentro = (f: { de: string; ate: string } | null) => !!f && f.de <= de && f.ate >= ate;
        const fresca = !this.#marca || this.#faixa?.marca === this.#marca;
        if (dentro(this.#faixa) && fresca && !this.erro) return;
        if (dentro(this.#pedindo)) return;
        // A janela pode olhar longe do que está na tela: a tela não pode ficar vazia por isso.
        const tela = this.faixa;
        await this.#pedir(somarDias(de < tela.de ? de : tela.de, -FOLGA), somarDias(ate > tela.ate ? ate : tela.ate, FOLGA));
    }
    async #pedir(de: string, ate: string) {
        this.#pedido?.abort();
        const { signal } = (this.#pedido = new AbortController());
        this.#pedindo = { de, ate };
        const antes = this.#marca;
        try {
            const f = await pedir<FaixaDaAgenda>('GET', `api/agenda?de=${de}&ate=${ate}`, undefined, signal);
            this.#faixa = { ...f, de, ate };
            this.erro = '';
            this.#pedindo = null;
            // A notícia de mudança chegou enquanto esta resposta, já velha, vinha no caminho.
            if (this.#marca !== antes && f.marca !== this.#marca) await this.#pedir(de, ate);
        } catch (e) {
            if (signal.aborted) return;
            this.#pedindo = null;
            this.erro = frase(e);
        }
    }
    async reler() {
        if (this.#faixa) await this.#pedir(this.#faixa.de, this.#faixa.ate);
    }
    tentarDeNovo() {
        const { de, ate } = this.faixa;
        return this.#pedir(somarDias(de, -FOLGA), somarDias(ate, FOLGA));
    }
    /** O servidor conta que a Agenda mudou; quem a tem na tela lê de novo. */
    receber(marca: string) {
        this.#marca = marca;
        if (this.#faixa && this.#faixa.marca !== marca) this.reler();
    }
    get marca() {
        return this.#marca;
    }

    #serve = (ids: (number | undefined)[]) => !this.pessoas.length || ids.some((id) => id !== undefined && this.pessoas.includes(id));

    /** Os prazos por dia, já no recorte de pessoas. */
    prazos = $derived.by(() => {
        const limite = somarDias(this.hoje, 2);
        const itens = [...quadro.tarefas.values()].filter((t) => t.prazo && this.#serve([t.responsavel]))
            .map((t) => this.#prazo(t, limite)).sort((a, b) => a.dia.localeCompare(b.dia) || a.tarefa!.id - b.tarefa!.id);
        return Map.groupBy(itens, (i) => i.dia);
    });
    #prazo(t: Tarefa, limite: string): Item {
        const base = PRIORIDADES[t.prioridade];
        let [rotulo, cor] = ['Prazo', t.prioridade === 'baixa' ? 'good' : base.cor!];
        if (t.bloqueio) [rotulo, cor] = ['Prazo · bloqueada', 'bloqueio'];
        else if (t.retorno) [rotulo, cor] = ['Prazo · em retorno', 'retorno'];
        else if (t.prazo! <= limite && this.pronta && !this.#comReuniao.has(t.id)) [rotulo, cor] = ['Prazo · sem reunião', 'warn'];
        return {
            chave: `t${t.id}`, dia: t.prazo!, ordem: '', titulo: t.titulo, rotulo, cor, tarefa: t,
            meta: [`#${t.id}`, quadro.sistema(t.sistema)?.nome, t.responsavel ? nomeCurto(quadro.nome(t.responsavel) ?? '') : 'sem responsável'].filter(Boolean).join(' · '),
        };
    }
    #visiveis = $derived(this.compromissos.filter((c) => this.#serve(c.pessoas)));
    #porDia = $derived.by(() => {
        const m = new Map<string, Item[]>();
        for (const c of this.#visiveis) {
            for (const dia of dias(c.data, c.data_fim)) {
                // Terminou à meia-noite em ponto: não chega a tocar o dia seguinte.
                if (dia !== c.data && dia === c.data_fim && c.hora_fim === '00:00') continue;
                const l = m.get(dia) ?? [];
                l.push({
                    chave: `c${c.id}`, dia, ordem: dia === c.data ? c.hora : '00:00', titulo: c.titulo, compromisso: c, cor: corDe(c),
                    rotulo: quando(c, dia), meta: nomes(c.pessoas),
                });
                m.set(dia, l);
            }
        }
        for (const l of m.values()) l.sort((a, b) => a.ordem.localeCompare(b.ordem) || a.compromisso!.id - b.compromisso!.id);
        return m;
    });
    /** O que há num dia: os prazos primeiro, depois os compromissos pela hora. */
    doDia(dia: string): Item[] {
        return [...(this.prazos.get(dia) ?? []), ...(this.#porDia.get(dia) ?? [])];
    }
    atrasadas = $derived.by(() => {
        const desde = somarDias(this.hoje, -ATRASO_MAXIMO);
        return [...this.prazos].filter(([dia]) => dia < this.hoje && dia >= desde).flatMap(([, l]) => l);
    });
    blocos(dia: string) {
        return semEspremer(emColunas(this.#visiveis.flatMap((c) => pedacos(c).filter((p) => p.dia === dia).map((p) => ({ ...p, c })))));
    }

    /** Quanto cada pessoa tem no dia, com ou sem recorte. `fora` é o compromisso que se está editando. */
    carga(dia: string, fora?: number): Map<number, number> {
        const m = new Map<number, number>();
        const soma = (id: number | undefined) => { if (id) m.set(id, (m.get(id) ?? 0) + 1); };
        for (const t of quadro.tarefas.values()) if (t.prazo === dia) soma(t.responsavel);
        for (const c of this.compromissos) if (c.id !== fora && pedacos(c).some((p) => p.dia === dia)) c.pessoas.forEach(soma);
        return m;
    }
    /** Quem já tem outro compromisso nas mesmas horas, e qual. */
    conflitos(c: Pick<Compromisso, 'data' | 'hora' | 'data_fim' | 'hora_fim'>, fora?: number): Map<number, Compromisso> {
        const m = new Map<number, Compromisso>();
        const meus = pedacos(c);
        for (const outro of this.compromissos) {
            if (outro.id === fora || outro.data > c.data_fim || outro.data_fim < c.data) continue;
            if (pedacos(outro).some((o) => meus.some((p) => p.dia === o.dia && p.inicio < o.fim && o.inicio < p.fim))) {
                for (const id of outro.pessoas) if (!m.has(id)) m.set(id, outro);
            }
        }
        return m;
    }

    mexe = (c: Compromisso) => quadro.eu.agenda.editar && (quadro.eu.triar || c.criado_por === quadro.eu.id);
    /** Quem arrasta um prazo: a triagem, ou quem responde pela tarefa. */
    arrasta = (t: Tarefa) => quadro.eu.agenda.editar && (quadro.eu.triar || t.responsavel === quadro.eu.id);

    novo(dados: Partial<Compromisso> = {}) {
        ui.compromisso = { ...dados, data: dados.data ?? (this.visao === 'lista' || !quadro.eu.agenda.ler ? this.hoje : this.#diaDaVez()) };
    }
    /** Na semana de hoje, hoje; em outra, o primeiro dia útil dela. */
    #diaDaVez() {
        const { de, ate } = this.faixa;
        if (this.hoje >= de && this.hoje <= ate) return this.hoje;
        return this.visao === 'semana' ? somarDias(de, 1) : `${this.em.slice(0, 8)}01`;
    }
    /** Solta o prazo em outro dia. O card já aparece lá; se o servidor recusar, volta. */
    async levarPrazo(id: number, para: string) {
        const t = quadro.tarefas.get(id);
        if (!t || t.prazo === para) return;
        quadro.tarefas.set(id, { ...t, prazo: para });
        const deu = await fazer('POST', `api/agenda/tarefas/${id}/prazo`, { prazo: para, de: t.prazo });
        if (!deu) await quadro.recarregar();
    }
    /** Grava o que foi puxado na tela: o compromisso já aparece no lugar novo; se o servidor recusar, volta. */
    async gravarPuxado(c: Compromisso, { data, hora, data_fim, hora_fim, duracao_modo, duracao_horas }: Compromisso, copiar: boolean) {
        const lugar = { data, hora, data_fim, hora_fim, duracao_modo, duracao_horas };
        // O resto é o que está valendo agora: alguém pode ter mudado o título enquanto ele estava na mão.
        const novo = { ...(this.compromissos.find((x) => x.id === c.id) ?? c), ...lugar };
        const chocam = [...this.conflitos(novo, copiar ? undefined : c.id).keys()].filter((p) => novo.pessoas.includes(p));
        if (!copiar) this.#trocar(novo);
        try {
            const { id } = await pedir<{ id?: number }>(copiar ? 'POST' : 'PUT', `api/agenda/compromissos${copiar ? '' : `/${c.id}`}`, corpoDe(novo));
            if (copiar) await this.reler();
            const choque = chocam.length ? ` No mesmo horário já ${chocam.length > 1 ? 'têm' : 'tem'} compromisso: ${nomes(chocam)}.` : '';
            avisar(`${copiar ? 'Duplicado para' : 'Agora é'} ${porInteiro(novo)}.${choque}`, false, {
                nome: 'Desfazer',
                fazer: async () => {
                    if (copiar) await fazer('DELETE', `api/agenda/compromissos/${id}`);
                    else await fazer('PUT', `api/agenda/compromissos/${c.id}`, corpoDe({
                        ...(this.compromissos.find((x) => x.id === c.id) ?? c), data: c.data, hora: c.hora, data_fim: c.data_fim, hora_fim: c.hora_fim,
                        duracao_modo: c.duracao_modo, duracao_horas: c.duracao_horas,
                    }));
                    await this.reler();
                },
            });
        } catch (e) {
            avisar(frase(e), true);
            await this.reler();
        }
    }
    #trocar(c: Compromisso) {
        if (this.#faixa) this.#faixa = { ...this.#faixa, compromissos: this.#faixa.compromissos.map((x) => (x.id === c.id ? c : x)) };
    }
    async virarTarefa(id: number) {
        const c = await pedir<{ compromisso: number; titulo: string; resumo: string | null; prazo: string | null }>('GET', `api/compromissos/${id}`).catch(() => null);
        if (c) ui.nova = { titulo: c.titulo, resumo: c.resumo ?? '', prazo: c.prazo ?? '', compromisso: c.compromisso };
        return !!c;
    }
}
export const agenda = new Agenda();

/** Onde um compromisso termina, contando as horas de duração. */
export function terminaEm(data: string, hora: string, horas: number) {
    const total = minutos(hora) + Math.round(horas * 60);
    return { data_fim: somarDias(data, Math.floor(total / DIA)), hora_fim: comoHora(total % DIA) };
}
