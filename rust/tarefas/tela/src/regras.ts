import { quadro } from './quadro.svelte';
import type { Etapa, Tarefa, Tipo } from './tipos';

// Só o que a tela precisa para não oferecer o impossível. Quem decide é o servidor.

export const PORTOES: Etapa[] = ['em_revisao', 'em_staging', 'em_producao'];
export const temPortoes = (tipo: Tipo) => tipo !== 'operacional';

export function motivoParaNaoMover(t: Tarefa): string | null {
    if (t.arquivada) return 'Esta tarefa está arquivada. Desarquive antes de mover.';
    if (quadro.eu.triar || t.responsavel === quadro.eu.id) return null;
    if (!t.responsavel) return 'Esta tarefa ainda não tem responsável. Só quem faz triagem move o que está na fila.';
    return `Esta tarefa está com ${quadro.nome(t.responsavel) ?? 'outra pessoa'}. Só quem faz triagem move o trabalho de outra pessoa.`;
}

export function destinos(t: Tarefa): Etapa[] {
    if (!quadro.eu.editar || motivoParaNaoMover(t)) return [];
    if (quadro.eu.triar) {
        return quadro.todas.map((e) => e.chave).filter((e) => e !== t.etapa && (temPortoes(t.tipo) || !PORTOES.includes(e)));
    }
    return quadro.fluxo(t.tipo, t.etapa).filter((e) => e !== 'concluida' || !temPortoes(t.tipo));
}

/** O atalho de concluir só aparece onde concluir é o próximo passo. */
export const concluirCabe = (t: Tarefa) =>
    destinos(t).includes('concluida') && quadro.fluxo(t.tipo, t.etapa).includes('concluida');

/** Está num portão que pede aprovar ou reprovar? */
export const pedeVeredito = (t: Tarefa) =>
    temPortoes(t.tipo) && quadro.etapa(t.etapa).tem_veredito && !t.bloqueio && !t.arquivada;

/** Só quem foi apontado aprova. Sem apontado, qualquer um que mexa no quadro. */
export const podeValidar = (t: Tarefa) =>
    quadro.eu.editar && (quadro.eu.admin || !quadro.nome(t.apontado) || t.apontado === quadro.eu.id);
