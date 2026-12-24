import type { Desenho } from './Icone.svelte';
import { quadro } from './quadro.svelte';
import { PORTOES, temPortoes } from './regras';
import { diaIso, duracao } from './texto';
import type { EtapaNaTela, Tarefa } from './tipos';

type Nivel = 'critico' | 'atencao' | 'marca';
export interface Pendencia {
    tipo: 'pergunta' | 'validar' | 'retorno' | 'prazo' | 'sem_validador';
    t: Tarefa;
    motivo: string;
    desde: number | null;
    nivel: Nivel;
    icone: Desenho;
    acao: string;
}

/** Parada além do limite da etapa, ou além do dobro dele. */
function nivelDoTempo(t: Tarefa): Nivel {
    const limite = quadro.etapa(t.etapa).horas_ate_envelhecer;
    if (limite === null) return 'marca';
    const horas = (quadro.agora - t.entrou_em) / 3600;
    return horas >= limite * 2 ? 'critico' : horas >= limite ? 'atencao' : 'marca';
}
const noExame = (t: Tarefa) => temPortoes(t.tipo) && PORTOES.includes(t.etapa) && !t.veredito?.aprovado;

/** O que pede uma ação desta pessoa. Primeiro o que trava outra pessoa; por último o que é só organizar. */
export function pendencias(): Pendencia[] {
    const eu = quadro.eu.id;
    const todas = [...quadro.tarefas.values()].sort((a, b) => a.entrou_em - b.entrou_em);
    const saida: Pendencia[] = [];
    for (const t of todas.filter((t) => t.pergunta?.para === eu).sort((a, b) => a.pergunta!.em - b.pergunta!.em)) {
        const de = quadro.nome(t.pergunta!.de);
        saida.push({ tipo: 'pergunta', t, motivo: `Pergunta${de ? ` de ${de}` : ''} esperando você`, desde: t.pergunta!.em, nivel: 'atencao', icone: 'duvida', acao: 'Responder' });
    }
    for (const t of todas.filter((t) => noExame(t) && t.apontado === eu)) {
        const revisa = t.etapa === 'em_revisao';
        saida.push({
            tipo: 'validar', t, motivo: `Para você ${revisa ? 'revisar' : 'validar'} · ${quadro.etapa(t.etapa).rotulo}`,
            desde: t.entrou_em, nivel: nivelDoTempo(t), icone: 'eye', acao: revisa ? 'Revisar' : 'Validar',
        });
    }
    for (const t of todas.filter((t) => t.retorno && t.responsavel === eu)) {
        saida.push({ tipo: 'retorno', t, motivo: t.retorno!.rotulo, desde: t.entrou_em, nivel: 'atencao', icone: 'voltou', acao: 'Corrigir' });
    }
    const hoje = diaIso(quadro.agora);
    const amanha = diaIso(quadro.agora + 86400);
    for (const t of todas.filter((t) => t.responsavel === eu && t.prazo && t.prazo <= amanha).sort((a, b) => a.prazo!.localeCompare(b.prazo!))) {
        const dias = Math.round((Date.parse(hoje) - Date.parse(t.prazo!)) / 86_400_000);
        saida.push({
            tipo: 'prazo', t, motivo: dias > 0 ? `Prazo venceu há ${dias} ${dias === 1 ? 'dia' : 'dias'}` : dias === 0 ? 'Prazo vence hoje' : 'Prazo vence amanhã',
            desde: null, nivel: dias > 0 ? 'critico' : 'atencao', icone: 'relogio', acao: 'Abrir',
        });
    }
    if (quadro.eu.triar) {
        for (const t of todas.filter((t) => noExame(t) && !t.apontado)) {
            saida.push({
                tipo: 'sem_validador', t, motivo: `Ninguém apontado para ${t.etapa === 'em_revisao' ? 'revisar' : 'validar'} · ${quadro.etapa(t.etapa).rotulo}`,
                desde: t.entrou_em, nivel: nivelDoTempo(t), icone: 'user-plus', acao: 'Apontar',
            });
        }
    }
    return saida;
}

/** As que a pessoa faz, valida ou abriu, das mais paradas para as mais novas. */
export function minhas(): { t: Tarefa; etapa: EtapaNaTela; papeis: string; parada: string; nivel: Nivel }[] {
    const eu = quadro.eu.id;
    return [...quadro.tarefas.values()]
        .map((t) => ({
            t,
            papeis: [t.responsavel === eu && 'você faz', t.apontado === eu && 'você valida', t.criada_por === eu && 'você abriu'].filter(Boolean).join(' · '),
        }))
        .filter((m) => m.papeis)
        .sort((a, b) => a.t.entrou_em - b.t.entrou_em)
        .map((m) => ({ ...m, etapa: quadro.etapa(m.t.etapa), parada: duracao(quadro.agora - m.t.entrou_em), nivel: nivelDoTempo(m.t) }));
}
