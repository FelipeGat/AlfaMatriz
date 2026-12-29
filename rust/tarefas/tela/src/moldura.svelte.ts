import { agenda } from './compromissos.svelte';
import { pedir } from './api';
import { carteira } from './carteira/estado.svelte';
import { faturamento } from './faturamento/estado.svelte';
import { funil } from './funil/estado.svelte';
import { manutencao } from './manutencao/estado.svelte';
import { monitor } from './monitor/estado.svelte';
import { produtos } from './produtos/estado.svelte';
import { projetos } from './projetos/estado.svelte';
import { caixa } from './caixa/estado.svelte';
import { cobrancas } from './cobranca/estado.svelte';
import { despesas } from './despesas/estado.svelte';
import { receitas } from './receitas/estado.svelte';
import { quadro } from './quadro.svelte';
import { avisar, frase } from './recados.svelte';
import { conversas } from './salas.svelte';
import type { AvisoDoSino, ItemDoMenu, Sino } from './tipos';
import { guardar, ler, ui } from './ui.svelte';

// As chaves são as do AlfaMatriz: menu recolhido lá continua recolhido aqui.
const RAIL = 'alfamatriz:rail';
const GRUPOS = 'alfamatriz:grupos-menu';
const VISTO = 'alfamatriz:sino-visto';
const TOCADO = 'alfamatriz:sino-tocado';

function lista(chave: string): string[] {
    try {
        const v: unknown = JSON.parse(ler(chave) ?? '[]');
        return Array.isArray(v) ? v : [];
    } catch {
        return [];
    }
}

/** O que fica em volta do quadro: o menu e o sino. */
class Moldura {
    aberto = $state(!document.documentElement.classList.contains('rail-fechado'));
    /** Abaixo de 1024px o menu é gaveta; no celular, a aba "Mais". */
    gaveta = $state(false);
    conta = $state(false);
    fechados = $state.raw(lista(GRUPOS));

    painel = $state(false);
    sino = $state.raw<Sino>({ nao_lidos: 0, ultimo: 0, ultimo_sonoro: 0, avisos: [] });
    #visto = $state(Number(ler(VISTO)) || 0);
    /** Chegou aviso que a pessoa ainda não viu. */
    chama = $derived(this.sino.nao_lidos > 0 && this.sino.ultimo > this.#visto);
    #sonoro: number | null = null;

    trocarMenu() {
        if (matchMedia('(max-width: 1023px)').matches) {
            this.gaveta = true;
            return;
        }
        this.aberto = !this.aberto;
        document.documentElement.classList.toggle('rail-fechado', !this.aberto);
        guardar(RAIL, this.aberto ? 'aberto' : 'fechado');
    }
    trocarGrupo(nome: string) {
        this.fechados = this.fechados.includes(nome) ? this.fechados.filter((g) => g !== nome) : [...this.fechados, nome];
        guardar(GRUPOS, JSON.stringify(this.fechados));
    }

    receber(sino: Sino) {
        this.sino = sino;
        if (this.painel) this.#ver();
        // O primeiro só ensina o que já existia: não é aviso novo.
        if (this.#sonoro !== null && sino.ultimo_sonoro > this.#sonoro) this.#tocar(sino.ultimo_sonoro);
        this.#sonoro = sino.ultimo_sonoro;
    }
    trocarPainel() {
        this.painel = !this.painel;
        if (this.painel) this.#ver();
    }
    #ver() {
        this.#visto = this.sino.ultimo;
        guardar(VISTO, String(this.#visto));
    }
    /** Com várias abas abertas, só uma toca. */
    #tocar(id: number) {
        if (!conversas.som || (Number(ler(TOCADO)) || 0) >= id) return;
        guardar(TOCADO, String(id));
        conversas.tocar();
    }

    lido = (id: number) => this.#marcar(`api/avisos/${id}/lido`);
    lidos = () => this.#marcar('api/avisos/lidos');
    async #marcar(caminho: string) {
        try {
            this.receber(await pedir<Sino>('POST', caminho));
        } catch (e) {
            avisar(frase(e), true);
        }
    }
    /** O aviso que se resolve aqui abre sem trocar de página. */
    resolver(a: AvisoDoSino) {
        this.painel = false;
        this.gaveta = false;
        if (!a.lido) this.lido(a.id);
        if (a.dia) agenda.abrirNo(a.dia);
        else if (a.tarefa) ui.abrir(a.tarefa);
        else if (a.espera) ui.espera = 'lista';
    }

    endereco(item: Pick<ItemDoMenu, 'caminho' | 'tela'>) {
        if (item.tela && item.tela !== 'tarefas') return item.tela;
        return item.caminho ? quadro.casa + item.caminho : './';
    }
    /** Item que mora aqui troca na hora; com Ctrl ou ⌘ a pessoa quer outra aba, e o navegador cuida. */
    seguir(e: MouseEvent, item: ItemDoMenu) {
        if (!item.tela || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        this.gaveta = false;
        // O menu sempre abre no começo, inclusive para quem está num cliente do Monitor ou com o Funil filtrado.
        const doComeco = { funil, monitor, manutencao, revendas: carteira, produtos, faturamento, receitas, despesas, caixa, 'cobranca-revendas': cobrancas, projetos }[item.tela as string];
        if (doComeco) doComeco.ir({});
        if (item.tela === ui.tela) return;
        if (doComeco) ui.tela = item.tela;
        else ui.irPara(item.tela, item.tela === 'agenda' ? agenda.endereco : './');
    }
}

export const moldura = new Moldura();

/** Leva o foco para o que abriu e o devolve ao fechar. */
export function focar(el: HTMLElement) {
    const antes = document.activeElement;
    el.focus();
    return () => { if (antes instanceof HTMLElement) antes.focus(); };
}
