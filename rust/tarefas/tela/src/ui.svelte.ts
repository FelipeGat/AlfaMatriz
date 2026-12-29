import { quadro } from './quadro.svelte';
import type { Compromisso, Etapa, Tela } from './tipos';

export type Aba = 'quadro' | 'historico' | 'arquivadas';

/** O que o formulário já traz preenchido. */
export interface Rascunho {
    titulo?: string;
    resumo?: string;
    prazo?: string;
    compromisso?: number;
    /** A coluna em que a criação rápida foi aberta. */
    etapa?: Etapa;
    mae?: { id: number; titulo: string; tipo: string; sistema?: number };
}

export function ler(chave: string): string | null {
    try { return localStorage.getItem(chave); } catch { return null; }
}
/** Navegação anônima e cota cheia derrubam o guardado: aí a escolha vale só até fechar a página. */
export function guardar(chave: string, valor: string) {
    try { localStorage.setItem(chave, valor); } catch { /* nada a fazer */ }
}

const telaDoEndereco = (): Tela => (/\/(agenda|caixa|cobranca-revendas|despesas|faturamento|funil|manutencao|monitor|produtos|projetos|receitas|revendas)\/?$/.exec(location.pathname)?.[1] as Tela | undefined) ?? 'tarefas';

/** O que está aberto na tela. */
class Ui {
    tela = $state<Tela>(telaDoEndereco());
    aba = $state<Aba>('quadro');
    tarefa = $state<number | null>(null);
    parte = $state<'tarefa' | 'conversa'>('tarefa');
    nova = $state.raw<Rascunho | null>(null);
    /** A janela do compromisso: com `id`, o que já existe; sem, um novo. */
    compromisso = $state.raw<Partial<Compromisso> | null>(null);
    ajuda = $state<'atalhos' | 'fluxo' | null>(null);
    espera = $state<'lista' | 'aviso' | null>(null);
    conversas = $state(false);
    /** O card com o menu de mover aberto. */
    menu = $state<number | null>(null);
    /** O card escolhido pelo teclado. */
    selecionado = $state<number | null>(null);
    /** As janelas abertas, a de cima por último. */
    janelas = $state<string[]>([]);
    etapaNoCelular = $state<Etapa>('aberta');
    claro = $state(document.documentElement.classList.contains('theme-light'));
    compacto = $state(ler('alfamatriz:quadro-compacto') === '1');
    telaCheia = $state(ler('alfamatriz:quadro-tela-cheia') === '1');

    constructor() {
        const p = new URLSearchParams(location.search);
        if (p.get('aba') === 'historico') this.aba = 'historico';
        else if (p.get('situacao') === 'arquivadas') this.aba = 'arquivadas';
    }

    abrir(id: number, parte: 'tarefa' | 'conversa' = 'tarefa') {
        // A conta do telão só mostra o quadro.
        if (quadro.eu.exibicao) return;
        this.menu = null;
        this.tarefa = id;
        this.parte = parte;
    }
    /** Troca de tela sem recarregar; o "voltar" do navegador volta. */
    irPara(tela: Tela, endereco = tela === 'tarefas' ? './' : tela) {
        this.menu = null;
        this.tela = tela;
        history.pushState(null, '', endereco);
    }
    voltar() {
        this.tela = telaDoEndereco();
    }
    trocarTema() {
        this.claro = !this.claro;
        document.documentElement.classList.toggle('theme-light', this.claro);
        guardar('alfamatriz:tema', this.claro ? 'claro' : 'escuro');
    }
    trocarCompacto() {
        this.compacto = !this.compacto;
        guardar('alfamatriz:quadro-compacto', this.compacto ? '1' : '0');
    }
    trocarTelaCheia() {
        this.telaCheia = !this.telaCheia;
        guardar('alfamatriz:quadro-tela-cheia', this.telaCheia ? '1' : '0');
    }
}

export const ui = new Ui();
