import { camposDaAba, GRUPOS, intervalo, naData, porDatas } from './datas';
import { filtros, naSituacao, SITUACOES, type Origem, type Raias, type Situacao } from './filtros.svelte';
import type { Desenho } from './Icone.svelte';
import { quadro } from './quadro.svelte';
import { diaIso, ORIGENS, PRIORIDADES, TIPOS } from './texto';
import type { Prioridade, Sistema, Tarefa } from './tipos';
import { ui } from './ui.svelte';

export interface Valor {
    valor: string;
    rotulo: string;
    /** Quantas tarefas da aba têm este valor. No Histórico, que é paginado, não se sabe. */
    n: number | null;
    pessoa?: { id: number; nome: string } | null;
    sistema?: Sistema | null;
    prioridade?: Prioridade;
    icone?: Desenho;
}
export interface Recorte {
    chave: string;
    rotulo: string;
    valores: Valor[];
    escolhidos: string[];
    alternar: (valor: string) => void;
    /** Uma das seções do filtro por data. */
    data?: boolean;
}

const ICONES_DA_SITUACAO: Record<Situacao, Desenho> = { esperando_mim: 'duvida', travadas: 'cadeado', em_curso: 'certo', a_revisar: 'eye', a_testar: 'eye', a_conferir: 'eye', prontas: 'subir', aprovadas: 'check', para_arquivar: 'arquivo' };
const ICONES_DO_TIPO: Record<string, Desenho> = { desenvolvimento: 'codigo', bug: 'alerta', operacional: 'lista' };

/** Todos os filtros da aba, no mesmo molde: quem desenha não precisa saber qual é qual. */
class Recortes {
    #hoje = $derived(diaIso(quadro.agora));
    lista = $derived.by((): Recorte[] => {
        const historico = ui.aba === 'historico';
        const tarefas: Tarefa[] = ui.aba === 'arquivadas' ? quadro.arquivadas ?? [] : [...quadro.tarefas.values()];
        const conta = (f: (t: Tarefa) => boolean) => (historico ? null : tarefas.filter(f).length);
        const um = (v: string) => (v ? [v] : []);
        const comTarefa = (v: Valor) => v.n === null || v.n > 0;

        const pessoas = [...quadro.pessoas.values()]
            .map((p): Valor => ({ valor: String(p.id), rotulo: p.nome, pessoa: p, n: conta((t) => t.responsavel === p.id) }))
            .filter((v) => comTarefa(v) || v.valor === filtros.responsavel || v.pessoa!.id === quadro.eu.id)
            .sort((a, b) => Number(b.pessoa!.id === quadro.eu.id) - Number(a.pessoa!.id === quadro.eu.id) || (b.n ?? 0) - (a.n ?? 0));
        const sistemas = [...quadro.sistemas.values()]
            .map((s): Valor => ({ valor: String(s.id), rotulo: s.nome, sistema: s, n: conta((t) => t.sistema === s.id) }))
            .filter((v) => comTarefa(v) || v.valor === filtros.sistema)
            .sort((a, b) => (b.n ?? 0) - (a.n ?? 0));

        const l: Recorte[] = [
            {
                chave: 'responsavel', rotulo: 'Responsável',
                valores: [...pessoas, { valor: 'sem', rotulo: 'Sem responsável', pessoa: null, n: conta((t) => !t.responsavel) }],
                escolhidos: um(filtros.responsavel),
                alternar: (v) => (filtros.responsavel = filtros.responsavel === v ? '' : v),
            },
            {
                chave: 'prioridade', rotulo: 'Prioridade',
                valores: Object.entries(PRIORIDADES).map(([k, p]) => ({ valor: k, rotulo: p.rotulo, prioridade: k as Prioridade, n: conta((t) => t.prioridade === k) })),
                escolhidos: filtros.prioridades,
                alternar: (v) => {
                    const p = v as Prioridade;
                    filtros.prioridades = filtros.prioridades.includes(p) ? filtros.prioridades.filter((x) => x !== p) : [...filtros.prioridades, p];
                },
            },
            {
                chave: 'sistema', rotulo: 'Sistema',
                valores: [...sistemas, { valor: 'sem', rotulo: 'Sem sistema', sistema: null, n: conta((t) => !t.sistema) }],
                escolhidos: um(filtros.sistema),
                alternar: (v) => (filtros.sistema = filtros.sistema === v ? '' : v),
            },
        ];
        if (ui.aba === 'quadro') l.push({
            chave: 'situacao', rotulo: 'Situação',
            valores: Object.entries(SITUACOES).map(([k, rotulo]) => ({ valor: k, rotulo, icone: ICONES_DA_SITUACAO[k as Situacao], n: conta(naSituacao[k as Situacao]) })),
            escolhidos: um(filtros.situacao),
            alternar: (v) => (filtros.situacao = filtros.situacao === v ? '' : (v as Situacao)),
        });
        if (ui.aba === 'arquivadas') l.push({
            chave: 'motivo', rotulo: 'Motivo',
            valores: quadro.motivosDoArquivo.map(([valor, rotulo]) => ({ valor, rotulo, icone: 'arquivo', n: conta((t) => t.arquivada?.motivo === valor) })),
            escolhidos: um(filtros.motivo), alternar: (v) => (filtros.motivo = filtros.motivo === v ? '' : v),
        });
        if (historico) l.push({
            chave: 'desfecho', rotulo: 'Desfecho',
            valores: [{ valor: 'concluida', rotulo: 'Concluída', icone: 'certo', n: null }, { valor: 'cancelada', rotulo: 'Cancelada', icone: 'fechar', n: null }],
            escolhidos: um(filtros.desfecho), alternar: (v) => (filtros.desfecho = filtros.desfecho === v ? '' : (v as 'concluida')),
        });
        for (const campo of camposDaAba(ui.aba)) l.push({
            chave: `data_${campo}`, rotulo: GRUPOS[campo].rotulo, data: true,
            valores: Object.entries(GRUPOS[campo].opcoes).map(([k, rotulo]) => ({
                valor: k, rotulo, icone: k === 'prazo_atrasadas' ? 'alerta' : 'calendario',
                n: porDatas(k) ? null : conta((t) => naData(t, k, intervalo(k, this.#hoje, '', ''))),
            })),
            escolhidos: filtros.data in GRUPOS[campo].opcoes ? [filtros.data] : [],
            alternar: (v) => (filtros.data = filtros.data === v ? '' : v),
        });
        l.push({
            chave: 'origem', rotulo: 'Aberta por',
            valores: Object.entries(ORIGENS).map(([k, rotulo]) => ({ valor: k, rotulo, icone: k === 'vigia' ? 'eye' : 'pessoas', n: conta((t) => !!t.do_vigia === (k === 'vigia')) })),
            escolhidos: um(filtros.origem), alternar: (v) => (filtros.origem = filtros.origem === v ? '' : (v as Origem)),
        });
        l.push({
            chave: 'tipo', rotulo: 'Tipo',
            valores: Object.entries(TIPOS).map(([k, rotulo]) => ({ valor: k, rotulo, icone: ICONES_DO_TIPO[k], n: conta((t) => t.tipo === k) })),
            escolhidos: um(filtros.tipo), alternar: (v) => (filtros.tipo = filtros.tipo === v ? '' : v),
        });
        return l;
    });

    /** Agrupar muda a arrumação, e não o que aparece: anda ao lado dos filtros, sem contar como um. */
    agrupar = $derived.by((): Recorte => ({
        chave: 'raias', rotulo: 'Agrupar por',
        valores: [{ valor: 'responsavel', rotulo: 'Responsável', icone: 'pessoas', n: null }, { valor: 'sistema', rotulo: 'Sistema', icone: 'grade', n: null }],
        escolhidos: filtros.raias === 'nenhuma' ? [] : [filtros.raias],
        alternar: (v) => (filtros.raias = filtros.raias === v ? 'nenhuma' : (v as Raias)),
    }));

    qual = (chave: string) => this.lista.find((r) => r.chave === chave)!;
}
export const recortes = new Recortes();

/** A mesma pessoa tem sempre a mesma cor. As cores são as do sistema. */
const TONS = ['pergunta', 'exame', 'amber', 'retorno', 'good', 'bloqueio', 'brand-text'];
export const tomDaPessoa = (id: number) => TONS[id % TONS.length]!;
