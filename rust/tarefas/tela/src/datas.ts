/**
 * O filtro por data. Cada opção já diz qual data e qual período, com os mesmos nomes do endereço
 * da tela em PHP (`App\Support\FiltroDeData`): `criada_7d`, `prazo_atrasadas`, `encerrada_datas`.
 */
import { diaInteiro, diaIso } from './texto';
import type { Tarefa } from './tipos';

export type Campo = 'criada' | 'prazo' | 'encerrada';
/** Do dia tal ao dia tal, os dois inclusive. Vazio é sem limite. */
export interface Intervalo { de: string; ate: string }

export const GRUPOS: Record<Campo, { rotulo: string; opcoes: Record<string, string> }> = {
    criada: { rotulo: 'Criada', opcoes: { criada_hoje: 'Hoje', criada_7d: 'Últimos 7 dias', criada_30d: 'Últimos 30 dias', criada_mes: 'Este mês', criada_datas: 'Entre datas…' } },
    // Prazo olha para a frente: "7 dias" aqui é o que vence, e não o que venceu.
    prazo: { rotulo: 'Prazo', opcoes: { prazo_atrasadas: 'Atrasadas', prazo_hoje: 'Vence hoje', prazo_7d: 'Próximos 7 dias', prazo_30d: 'Próximos 30 dias', prazo_mes: 'Este mês', prazo_datas: 'Entre datas…' } },
    encerrada: { rotulo: 'Encerrada', opcoes: { encerrada_hoje: 'Hoje', encerrada_7d: 'Últimos 7 dias', encerrada_30d: 'Últimos 30 dias', encerrada_mes: 'Este mês', encerrada_datas: 'Entre datas…' } },
};
/** No Histórico nada mais vence; no quadro e no arquivo nada encerrou. */
export const camposDaAba = (aba: string): Campo[] => (aba === 'historico' ? ['encerrada', 'criada'] : ['criada', 'prazo']);
export const campoDe = (opcao: string) => opcao.split('_')[0] as Campo;
export const existe = (opcao: string) => !!GRUPOS[campoDe(opcao)]?.opcoes?.[opcao];
export const porDatas = (opcao: string) => opcao.endsWith('_datas');

const somar = (dia: string, n: number) => new Date(Date.parse(`${dia}T00:00:00Z`) + n * 86_400_000).toISOString().slice(0, 10);
/** Uma data que existe: "2026-02-31" não passa. */
export const diaValido = (v: string) => (/^\d{4}-\d{2}-\d{2}$/.test(v) && !Number.isNaN(Date.parse(`${v}T00:00:00Z`)) && somar(v, 0) === v ? v : '');

export function intervalo(opcao: string, hoje: string, de: string, ate: string): Intervalo {
    const periodo = opcao.split('_')[1];
    if (periodo === 'datas') return de && ate && ate < de ? { de: ate, ate: de } : { de, ate };
    if (periodo === 'atrasadas') return { de: '', ate: somar(hoje, -1) };
    if (periodo === 'mes') {
        const primeiro = `${hoje.slice(0, 7)}-01`;
        return { de: primeiro, ate: somar(`${somar(primeiro, 31).slice(0, 7)}-01`, -1) };
    }
    // "7 dias" conta o dia de hoje: hoje e mais seis.
    const resto = { hoje: 1, '7d': 7, '30d': 30 }[periodo!]! - 1;
    return campoDe(opcao) === 'prazo' ? { de: hoje, ate: somar(hoje, resto) } : { de: somar(hoje, -resto), ate: hoje };
}

/** Criação e prazo a tela confere sozinha; o encerramento só o servidor sabe. */
export function naData(t: Tarefa, opcao: string, { de, ate }: Intervalo): boolean {
    const dentro = (dia?: string) => !!dia && (!de || dia >= de) && (!ate || dia <= ate);
    if (campoDe(opcao) === 'criada') return dentro(diaIso(t.criada_em));
    // A mesma regra do vermelho no card: em produção, o prazo foi cumprido.
    if (opcao === 'prazo_atrasadas' && t.etapa === 'em_producao') return false;
    // O prazo do time ou o combinado com o cliente: o card mostra os dois.
    return dentro(t.prazo) || dentro(t.combinado_para);
}

/** "Criada: últimos 7 dias", "Prazo: 01/12/2026 a 15/12/2026". */
export function emPalavras(opcao: string, { de, ate }: Intervalo): string {
    const { rotulo, opcoes } = GRUPOS[campoDe(opcao)];
    if (opcao === 'prazo_atrasadas') return 'Atrasadas';
    if (opcao === 'prazo_hoje') return 'Vence hoje';
    if (!porDatas(opcao)) return `${rotulo}: ${opcoes[opcao]!.toLowerCase()}`;
    if (!ate) return `${rotulo}: desde ${diaInteiro(de)}`;
    return `${rotulo}: ${de ? `${diaInteiro(de)} a` : 'até'} ${diaInteiro(ate)}`;
}
