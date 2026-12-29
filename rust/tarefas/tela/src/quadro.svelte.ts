import { SvelteMap, SvelteSet } from 'svelte/reactivity';
import { daCasa, irParaOLogin, ligacao, pedir } from './api';
import type { Completo, Etapa, EtapaNaTela, Eu, Menu, Mudanca, Ordem, Pessoa, Sino, Sistema, Tarefa, Tipo } from './tipos';

const NINGUEM: Eu = { id: 0, nome: '', email: '', ler: false, incluir: false, editar: false, excluir: false, triar: false, admin: false, exibicao: false, agenda: { ler: false, incluir: false, editar: false }, funil: { ler: false, incluir: false, editar: false, excluir: false, so_os_meus: false }, produtos: { ler: false, incluir: false, editar: false, excluir: false, historico: false }, faturamento: { ler: false, gerar: false, exportar: false, cobrancas: false, regras: false }, receitas: { ler: false, incluir: false, editar: false, excluir: false, baixar: false, historico: false, boletos: false }, boletos: { ler: false, editar: false, emitir: false }, caixa: { ler: false, incluir: false, editar: false, excluir: false, historico: false }, despesas: { ler: false, incluir: false, editar: false, excluir: false, baixar: false, historico: false }, revendas: { ler: false, incluir: false, editar: false, excluir: false }, clientes: { ler: false, incluir: false, editar: false, excluir: false, liberar: false, suspender: false }, monitor: { ler: false, exportar: false, hostinger: false }, manutencao: { ler: false, editar: false } };

/** O quadro que o servidor mandou, mantido em dia pela conexão ao vivo. */
class Quadro {
    estado = $state<'carregando' | 'pronto' | 'erro'>('carregando');
    erro = $state('');
    ligado = $state(true);
    agora = $state(Math.floor(Date.now() / 1000));
    eu = $state.raw<Eu>(NINGUEM);
    casa = $state('');
    menu = $state.raw<Menu | null>(null);
    /** Quem recebe os avisos da pessoa, que vêm pela mesma conexão. */
    aoTocarOSino: (sino: Sino) => void = () => {};
    aoMudarAAgenda: (marca: string) => void = () => {};
    aoAlertar: () => void = () => {};
    /** O vigia trouxe erro, alguém mexeu nas regras ou saiu um changelog. */
    aoMexerNaManutencao = () => {};
    aoMexerNoFunil: (marca: string) => void = () => {};
    aoMexerNaCarteira: (marca: string) => void = () => {};
    aoMexerNosProdutos: (marca: string) => void = () => {};
    aoMexerNoFaturamento: (marca: string) => void = () => {};
    aoMexerNasReceitas: (marca: string) => void = () => {};
    aoMexerNasDespesas: (marca: string) => void = () => {};
    aoMexerNoCaixa: (marca: string) => void = () => {};
    aoMexerNosBoletos: (marca: string) => void = () => {};
    minutos = $state<number | null>(null);
    demo = $state(false);
    hoje = $state(0);
    /** As oito, na ordem da esteira. */
    todas = $state.raw<EtapaNaTela[]>([]);
    /** As que viram coluna. */
    etapas = $derived(this.todas.filter((e) => !e.encerrada));
    motivosDoArquivo = $state.raw<[string, string][]>([]);
    ordem = $state.raw<Ordem>({});
    tarefas = new SvelteMap<number, Tarefa>();
    pessoas = new SvelteMap<number, Pessoa>();
    sistemas = new SvelteMap<number, Sistema>();
    /** Só carregadas quando alguém abre a aba. */
    arquivadas = $state.raw<Tarefa[] | null>(null);
    /** Os cards que acabaram de mudar, para a tela apontar. */
    mudaram = new SvelteSet<number>();
    /** Sobe a cada notícia do servidor: quem lê outra coisa sabe que é hora de reler. */
    noticias = $state(0);

    /** Quem pode receber tarefa, validar ou ser perguntado. */
    time = $derived([...this.pessoas.values()].filter((p) => p.escolhivel));

    #fluxos: Record<Tipo, Record<Etapa, Etapa[]>> | undefined;
    #versao = '';
    #adiantado = 0;
    #conexao: EventSource | undefined;

    async abrir() {
        this.estado = 'carregando';
        ligacao.renovar = async () => {
            const antes = this.eu.id;
            const q = await pedir<Completo>('GET', 'api/quadro');
            if (q.eu.id !== antes) {
                location.reload();
                return false;
            }
            this.#trocar(q);
            return true;
        };
        if (await this.recarregar()) this.#ligar();
    }

    async recarregar(): Promise<boolean> {
        try {
            this.#trocar(await pedir<Completo>('GET', 'api/quadro'));
            return true;
        } catch (e) {
            if (this.estado !== 'pronto') this.estado = 'erro';
            this.erro = (e as Error).message;
            return false;
        }
    }

    async lerArquivadas() {
        try {
            this.arquivadas = await pedir<Tarefa[]>('GET', 'api/arquivadas');
        } catch {
            // Fica o que já estava na tela; a próxima notícia tenta de novo.
            this.arquivadas ??= [];
        }
    }

    /** O relógio da tela segue o do servidor: relógio errado no aparelho não envelhece card. */
    tique() {
        this.agora = Math.floor(Date.now() / 1000) + this.#adiantado;
    }

    nome(id: number | null | undefined): string | undefined {
        return id == null ? undefined : this.pessoas.get(id)?.nome;
    }
    sistema(id: number | null | undefined): Sistema | undefined {
        return id == null ? undefined : this.sistemas.get(id);
    }
    etapa(chave: Etapa): EtapaNaTela {
        return this.todas.find((e) => e.chave === chave)!;
    }
    fluxo(tipo: Tipo, de: Etapa): Etapa[] {
        return this.#fluxos?.[tipo][de] ?? [];
    }

    /** Mostra o card já no lugar novo, sem esperar o servidor. Se ele recusar, `recarregar` desfaz. */
    adiantar(id: number, para: Etapa, ids: number[]) {
        const t = this.tarefas.get(id);
        if (!t) return;
        const sem = (e: Etapa) => (this.ordem[e] ?? []).filter((x) => x !== id);
        const resto = sem(para).filter((x) => !ids.includes(x));
        this.ordem = { ...this.ordem, [t.etapa]: sem(t.etapa), [para]: ids.length ? [...ids, ...resto] : [id, ...resto] };
        if (t.etapa !== para) this.tarefas.set(id, { ...t, etapa: para, entrou_em: this.agora });
    }

    #acertar(agora: number) {
        this.#adiantado = agora - Math.floor(Date.now() / 1000);
        this.agora = agora;
    }

    #listas(m: { pessoas?: Pessoa[]; sistemas?: Sistema[] }) {
        if (m.pessoas) {
            this.pessoas.clear();
            for (const p of m.pessoas) this.pessoas.set(p.id, p);
        }
        if (m.sistemas) {
            this.sistemas.clear();
            for (const s of m.sistemas) this.sistemas.set(s.id, s);
        }
    }

    #trocar(q: Completo) {
        this.#acertar(q.agora);
        this.#listas(q);
        this.tarefas.clear();
        for (const t of q.tarefas) this.tarefas.set(t.id, t);
        this.todas = q.etapas;
        this.#fluxos = q.fluxos;
        this.motivosDoArquivo = q.motivos_do_arquivo;
        this.ordem = q.ordem;
        this.hoje = q.hoje;
        this.eu = q.eu;
        this.casa = ligacao.casa = daCasa(q.casa);
        this.menu = q.menu;
        this.minutos = q.minutos;
        ligacao.token = q.token;
        this.demo = q.demo;
        this.#versao = q.versao;
        this.estado = 'pronto';
        this.noticias++;
    }

    #aplicar(m: Mudanca) {
        this.#acertar(m.agora);
        this.#listas(m);
        for (const id of m.sairam) this.tarefas.delete(id);
        for (const t of m.tarefas) {
            this.tarefas.set(t.id, t);
            this.mudaram.add(t.id);
            setTimeout(() => this.mudaram.delete(t.id), 1800);
        }
        this.ordem = { ...this.ordem, ...m.ordem };
        this.hoje = m.hoje;
        this.#versao = m.versao;
        this.noticias++;
    }

    #ligar() {
        this.#conexao?.close();
        const c = new EventSource(`api/quadro/ao-vivo?desde=${encodeURIComponent(this.#versao)}`);
        this.#conexao = c;
        c.addEventListener('quadro', (e) => this.#trocar(JSON.parse(e.data)));
        c.addEventListener('mudou', (e) => this.#aplicar(JSON.parse(e.data)));
        c.addEventListener('sino', (e) => this.aoTocarOSino(JSON.parse(e.data)));
        c.addEventListener('agenda', (e) => this.aoMudarAAgenda(e.data));
        c.addEventListener('monitor', () => this.aoAlertar());
        c.addEventListener('manutencao', () => this.aoMexerNaManutencao());
        c.addEventListener('funil', (e) => this.aoMexerNoFunil(e.data));
        c.addEventListener('carteira', (e) => this.aoMexerNaCarteira(e.data));
        c.addEventListener('produtos', (e) => this.aoMexerNosProdutos(e.data));
        c.addEventListener('faturamento', (e) => this.aoMexerNoFaturamento(e.data));
        c.addEventListener('receitas', (e) => this.aoMexerNasReceitas(e.data));
        c.addEventListener('despesas', (e) => this.aoMexerNasDespesas(e.data));
        c.addEventListener('caixa', (e) => this.aoMexerNoCaixa(e.data));
        c.addEventListener('cobranca-revendas', (e) => this.aoMexerNosBoletos(e.data));
        c.addEventListener('sair', (e) => {
            c.close();
            irParaOLogin(e.data);
        });
        c.onopen = () => (this.ligado = true);
        c.onerror = () => {
            this.ligado = false;
            // O navegador religa sozinho, menos quando o servidor respondeu com erro. Aí a
            // leitura inteira diz o que houve: login vencido leva para a entrada.
            if (c.readyState === EventSource.CLOSED) {
                setTimeout(async () => {
                    if (this.#conexao !== c) return;
                    await this.recarregar();
                    this.#ligar();
                }, 3000);
            }
        };
    }
}

export const quadro = new Quadro();
