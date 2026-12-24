import { tick } from 'svelte';
import { comArquivos, pedir } from './api';
import { avisar, fazer, frase } from './recados.svelte';
import { quadro } from './quadro.svelte';
import { PORTOES, temPortoes } from './regras';
import type { Etapa, Tarefa } from './tipos';

/** O que o painel pergunta antes de mover. */
export interface Receita {
    verbo: string;
    rotulo: string;
    porque: string;
    exemplo?: string;
    acao: string;
    cor: 'warn' | 'brand' | 'good' | 'crit';
    campo?: 'motivo' | 'versao' | 'notas';
    obrigatorio?: boolean;
    aprovacao?: boolean;
    entrega?: boolean;
    imagens?: boolean;
    pessoa?: string;
}
export type Destino = Etapa | 'bloqueio';

const DEPOIS_DA_REVISAO: Etapa[] = ['em_staging', 'em_producao', 'concluida'];

/** Este movimento é uma volta? Quem volta precisa dizer por quê. */
const ehVolta = (de: Etapa, para: Destino) =>
    (para === 'em_revisao' && DEPOIS_DA_REVISAO.includes(de)) || (para === 'em_staging' && de === 'em_producao');

export function perguntaAntes(t: Tarefa, para: Destino): boolean {
    if (para === 'bloqueio' || para === 'cancelada' || para === 'concluida') return true;
    if (para === 'em_desenvolvimento') return PORTOES.includes(t.etapa) || t.etapa === 'concluida';
    return PORTOES.includes(para) && temPortoes(t.tipo);
}

/** O nome do movimento no menu e o que ele vai pedir. */
export function noMenu(t: Tarefa, para: Etapa): { rotulo: string; dica: string | null } {
    const volta = ehVolta(t.etapa, para);
    let rotulo = quadro.etapa(para).rotulo;
    if (para === 'em_desenvolvimento' && PORTOES.includes(t.etapa)) rotulo = 'Devolver para correção';
    else if (volta) rotulo = para === 'em_revisao' ? 'Devolver para revisão' : 'Devolver para o staging';

    let dica: string | null = 'pede motivo';
    if (!perguntaAntes(t, para)) dica = null;
    else if (para === 'em_producao') dica = 'pede versão';
    else if (para === 'concluida' && temPortoes(t.tipo)) dica = t.etapa === 'em_producao' ? null : 'pede versão';
    else if (para === 'concluida') dica = null;
    else if (para === 'em_revisao' && !volta) dica = 'pede entrega';
    else if (para === 'em_staging' && !volta) dica = 'apontar quem';
    return { rotulo, dica };
}

export function receita(t: Tarefa, para: Destino): Receita {
    const dev = temPortoes(t.tipo);
    const de = t.etapa;
    const volta = ehVolta(de, para);
    switch (para) {
        case 'bloqueio':
            return {
                verbo: 'Marcando como', rotulo: 'Bloqueada', cor: 'warn', campo: 'motivo', obrigatorio: true, acao: 'Bloquear tarefa',
                porque: 'A tarefa fica onde está, só passa a contar como travada. Diga o que está esperando: é esse texto que permite outra pessoa destravar depois.',
                exemplo: 'Esperando quem, o quê…',
            };
        case 'em_desenvolvimento':
            if (de === 'concluida') {
                return {
                    verbo: 'Reabrindo em', rotulo: 'Em andamento', cor: 'warn', campo: 'motivo', obrigatorio: true, acao: 'Reabrir tarefa',
                    porque: dev
                        ? 'O código desta tarefa está em produção. Diga o que apareceu: é o que quem recebe o card lê antes de mexer, e a tarefa refaz revisão e staging antes de subir de novo.'
                        : 'Diga por que ela está voltando. Sem isso, o card chega em Em andamento sem ninguém saber o que reabriu.',
                    exemplo: dev ? 'O que apareceu em produção…' : 'Por que está voltando…',
                };
            }
            return {
                verbo: 'Devolvendo para', rotulo: 'Em andamento', cor: 'warn', campo: 'motivo', obrigatorio: true, imagens: true, acao: 'Devolver para correção',
                porque: de === 'em_revisao'
                    ? 'Diga o que precisa ser corrigido no PR. Sem isso, quem recebe abre o card sem saber o que reprovou.'
                    : de === 'em_staging'
                        ? 'Falhou em staging, e o código JÁ está na main. Diga o que quebrou e se precisa voltar a versão (deploy/voltar.sh) ou dá para corrigir seguindo em frente.'
                        : 'Reprovou NO AR: o defeito está com o cliente enquanto o card volta. Diga o que apareceu e se a tag precisa ser revertida (deploy/voltar.sh).',
                exemplo: de === 'em_revisao'
                    ? 'O que precisa ser corrigido no PR…'
                    : de === 'em_staging'
                        ? 'O que quebrou no staging · voltar ou corrigir em frente…'
                        : 'O que apareceu no ar · reverter ou corrigir em frente…',
            };
        case 'em_revisao':
            if (volta) {
                return {
                    verbo: 'Devolvendo para', rotulo: 'Em revisão', cor: 'warn', campo: 'motivo', obrigatorio: true, pessoa: 'Quem revisa?', acao: 'Devolver para revisão',
                    porque: de === 'em_staging'
                        ? 'Voltando do staging para o exame: o código JÁ está na main. Diga por que o PR precisa ser reexaminado.'
                        : de === 'em_producao'
                            ? 'Voltando da conferência direto para o exame: a versão que subiu continua no ar. Diga o que precisa ser reexaminado.'
                            : 'Reabrindo direto na revisão: a versão que subiu continua no ar. Diga o que precisa ser reexaminado.',
                    exemplo: 'Por que está voltando para a revisão…',
                };
            }
            return {
                verbo: 'Enviando para', rotulo: 'Em revisão', cor: 'brand', entrega: true, pessoa: 'Quem revisa?', acao: 'Enviar para revisão',
                porque: 'O PR vai para exame. Diga o que foi feito e como testar no staging: é o que quem revisa e quem testa leem primeiro. Aponte quem revisa e o sino avisa a pessoa.',
            };
        case 'em_staging':
            if (volta) {
                return {
                    verbo: 'Devolvendo para', rotulo: 'Em staging', cor: 'warn', campo: 'motivo', obrigatorio: true, pessoa: 'Quem testa?', acao: 'Devolver para o staging',
                    porque: 'Reprovou no ar sem que o defeito seja do código: a tag sai do staging, e é para lá que o card volta para ela ser revertida (deploy/voltar.sh) ou refeita. Diga o que apareceu: é o que quem mexer na tag lê antes.',
                    exemplo: 'O que apareceu no ar · reverter ou subir outra tag…',
                };
            }
            return {
                verbo: 'Enviando para', rotulo: 'Em staging', cor: 'brand', pessoa: 'Quem testa?', acao: 'Enviar para staging',
                porque: 'O código vai rodar no staging. Aponte quem testa e o sino avisa a pessoa na hora. Sem apontar, a coluna fica como fila.',
            };
        case 'em_producao':
            return {
                verbo: 'Subindo para', rotulo: 'Em produção', cor: 'brand', campo: 'versao', obrigatorio: true, aprovacao: dev, pessoa: 'Quem valida no ar?', acao: 'Subiu para produção',
                porque: 'A tag subiu e o vigia aplicou. Registre a versão, que é ela que responde "desde quando o cliente tem isso", e aponte quem confere no ar. Sem apontar, a coluna fica como fila.',
                exemplo: 'v1.4.2',
            };
        case 'cancelada':
            return {
                verbo: 'Encerrando como', rotulo: 'Cancelada', cor: 'crit', campo: 'motivo', obrigatorio: true, acao: 'Cancelar tarefa',
                porque: 'Cancelar encerra a tarefa. O motivo fica no histórico, e é o que explica a decisão para quem a reabrir um dia.',
                exemplo: 'Motivo do cancelamento…',
            };
        case 'concluida':
            if (dev && de !== 'em_producao') {
                return {
                    verbo: 'Encerrando como', rotulo: 'Concluída', cor: 'good', campo: 'versao', obrigatorio: true, acao: 'Subiu para produção',
                    porque: 'Concluída significa no ar E CONFERIDO. Sem o veredito de quem validou em produção o encerramento é recusado: o caminho é subir para Em produção e apontar quem confere.',
                    exemplo: 'v1.4.2',
                };
            }
            return dev
                ? {
                    verbo: 'Encerrando como', rotulo: 'Concluída', cor: 'good', acao: 'Dar por entregue',
                    porque: 'A versão já foi registrada na subida da tag. Encerrar dá a tarefa por entregue, e só passa com o veredito de quem conferiu no ar.',
                }
                : {
                    verbo: 'Encerrando como', rotulo: 'Concluída', cor: 'good', campo: 'notas', acao: 'Encerrar tarefa',
                    porque: 'Tarefa operacional não passa por PR nem por tag. Registre o que foi feito: é o que sobra como prova depois.',
                    exemplo: 'O que foi feito…',
                };
        default:
            throw new Error(`Mover para ${para} não pergunta nada.`);
    }
}

/** O painel aberto. O que já foi digitado mora aqui: o card pode ser redesenhado no meio. */
export class Pendente {
    texto = $state('');
    feito = $state('');
    testar = $state('');
    pr = $state('');
    pessoa = $state('');
    aprovado = $state(true);
    imagens = $state.raw<File[]>([]);
    enviando = $state(false);
    readonly id: number;
    readonly de: Etapa;
    readonly receita: Receita;

    constructor(t: Tarefa, readonly para: Destino, readonly ordem: number[]) {
        this.id = t.id;
        this.de = t.etapa;
        this.receita = receita(t, para);
    }

    falta = $derived.by(() =>
        this.receita.entrega ? !this.feito.trim() || !this.testar.trim() : !!this.receita.obrigatorio && !this.texto.trim());
}

/** Rola até o card, se ele estiver no quadro. */
export async function mostrarCard(id: number) {
    await tick();
    document.querySelector(`[data-quadro] [data-tarefa="${id}"]`)
        ?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
}

class Movimento {
    pendente = $state.raw<Pendente | null>(null);

    /** Move na hora, ou abre o painel que pergunta o que falta. */
    pedir(t: Tarefa, para: Destino, ordem: number[] = []) {
        if (!perguntaAntes(t, para)) return this.#mover(t.id, { para, de: t.etapa, ordem });
        const p = new Pendente(t, para, ordem);
        this.pendente = p;
        if (p.receita.entrega) {
            pedir<{ texto: string | null }>('GET', `api/tarefas/${t.id}/pr-commits`).then(({ texto }) => {
                if (texto && !p.pr.trim()) p.pr = texto;
            }).catch(() => { /* É só uma sugestão: sem ela, o campo fica em branco. */ });
        }
    }

    async confirmar() {
        const p = this.pendente;
        if (!p || p.falta || p.enviando) return;
        p.enviando = true;
        const r = p.receita;
        const texto = p.texto.trim();
        const deu = p.para === 'bloqueio'
            ? await fazer('POST', `api/tarefas/${p.id}/bloquear`, { motivo: texto })
            : await this.#mover(p.id, {
                para: p.para,
                de: p.de,
                ordem: p.ordem,
                ...(r.campo && texto ? { [r.campo]: texto } : {}),
                ...(r.pessoa && p.pessoa ? { interlocutor: Number(p.pessoa) } : {}),
                ...(r.aprovacao ? { aprovado: p.aprovado } : {}),
                ...(r.entrega ? { o_que_foi_feito: p.feito.trim(), como_testar: p.testar.trim(), pr_commits: p.pr.trim() } : {}),
            }, p.imagens);
        p.enviando = false;
        if (deu && this.pendente === p) this.pendente = null;
    }

    async #mover(id: number, dados: { para: Destino; de: Etapa; ordem: number[] }, imagens: File[] = []): Promise<boolean> {
        const para = dados.para as Etapa;
        if (!quadro.etapa(para).encerrada) quadro.adiantar(id, para, dados.ordem);
        mostrarCard(id);
        try {
            const { aviso } = await pedir<{ aviso?: string }>('POST', `api/tarefas/${id}/mover`, comArquivos(dados, imagens));
            if (aviso) avisar(aviso);
            return true;
        } catch (e) {
            avisar(frase(e), true);
            await quadro.recarregar();
            return false;
        }
    }

    /** Muda a ordem dentro da mesma coluna. */
    async ordenar(id: number, etapa: Etapa, ordem: number[]) {
        quadro.adiantar(id, etapa, ordem);
        if (!await fazer('POST', 'api/quadro/posicionar', { etapa, ordem })) await quadro.recarregar();
    }

    destravar(id: number) {
        return fazer('POST', `api/tarefas/${id}/bloquear`, {});
    }
}

export const movimento = new Movimento();
