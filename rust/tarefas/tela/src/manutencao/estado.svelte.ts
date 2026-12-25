import { pedir } from '../api';
import { quadro } from '../quadro.svelte';
import { fazer } from '../recados.svelte';
import { hora, plural } from '../texto';
import { ui } from '../ui.svelte';
import type { Atualizacoes, Erros, Programada } from './tipos';

export type Aba = 'erros' | 'atualizacoes' | 'programadas';
export type Pedido = Partial<Record<'aba' | 'sistema' | 'ambiente' | 'situacao' | 'pagina', string>>;
export const ABAS: [Aba, string, string][] = [['erros', 'Erros', 'alert-triangle'], ['atualizacoes', 'Atualizações', 'document'], ['programadas', 'Programadas', 'clock']];
/** O servidor avisa quando algo muda. Isto é a rede para quando a ligação cai sem dizer. */
const RITMO = 5 * 60_000;

const um = <T extends string>(v: string | undefined, opcoes: readonly T[]): T => opcoes.find((o) => o === v) ?? opcoes[0]!;
/** `page` é o nome que os links antigos usam. */
const doEndereco = () => Object.fromEntries([...new URLSearchParams(location.search)].flatMap(([c, v]) => (v ? [[c === 'page' ? 'pagina' : c, v]] : []))) as Pedido;
const consulta = (p: object) => new URLSearchParams(Object.entries(p).filter(([, v]) => v)).toString();

/** Manutenção e atualizações. O endereço diz a aba e os filtros: o "voltar" e o link copiado abrem igual. */
class Manutencao {
    pedido = $state.raw<Pedido>(doEndereco());
    aba = $derived(um(this.pedido.aba, ABAS.map((a) => a[0])));
    sistema = $derived(Math.max(0, Math.trunc(Number(this.pedido.sistema)) || 0) || null);
    ambiente = $derived(um(this.pedido.ambiente, ['', 'producao', 'staging'] as const));
    situacao = $derived(um(this.pedido.situacao, ['vigiados', 'ignorados', 'todos'] as const));
    pagina = $derived(Math.max(1, Math.trunc(Number(this.pedido.pagina)) || 1));

    carregando = $state(false);
    erro = $state('');
    /** O que já veio de cada endereço: voltar a uma aba mostra na hora, e atualiza por trás. */
    #lidos = $state.raw<Record<string, { valor: unknown; em: number }>>({});
    /** Troca de filtro: a lista de antes fica, apagada, até a nova chegar. */
    #anterior = $state.raw<{ aba: Aba; valor: unknown } | null>(null);
    #em: AbortController | undefined;
    /** Mudou alguma coisa enquanto ninguém olhava. */
    #velho = false;

    caminho = $derived.by(() => {
        const sistema = this.sistema ? String(this.sistema) : '';
        if (this.aba === 'erros') return `erros?${consulta({ sistema, ambiente: this.ambiente, situacao: this.situacao })}`;
        if (this.aba === 'atualizacoes') return `atualizacoes?${consulta({ sistema, pagina: this.pagina > 1 ? String(this.pagina) : '' })}`;
        return 'programadas';
    });
    trocando = $derived(!this.#lidos[this.caminho] && !this.erro && this.#anterior?.aba === this.aba);
    valor = $derived(this.#lidos[this.caminho]?.valor ?? (this.trocando ? this.#anterior!.valor : undefined));
    erros = $derived(this.aba === 'erros' ? (this.valor as Erros | undefined) ?? null : null);
    atualizacoes = $derived(this.aba === 'atualizacoes' ? (this.valor as Atualizacoes | undefined) ?? null : null);
    /** A que terminou com a tela aberta sai sozinha. */
    programadas = $derived(this.aba === 'programadas' ? (this.valor as Programada[] | undefined)?.filter((p) => p.fim >= quadro.agora) ?? null : null);

    readonly titulo = 'Manutenção e atualizações';
    hora = $derived.by(() => {
        const lido = this.#lidos[this.caminho];
        return lido ? `atualizado às ${hora(lido.em)}` : '';
    });
    contexto = $derived.by(() => {
        if (this.trocando) return '';
        if (this.erros) return `${plural(this.erros.numeros.vigiados, 'erro vigiado', 'erros vigiados')} em ${plural(this.erros.sistemas.length, 'sistema', 'sistemas')}`;
        if (this.atualizacoes) return plural(this.atualizacoes.total, 'atualização publicada', 'atualizações publicadas');
        return this.programadas ? plural(this.programadas.length, 'janela marcada', 'janelas marcadas') : '';
    });

    endereco = (p: Pedido = this.pedido) => { const q = consulta(p); return q ? `manutencao?${q}` : 'manutencao'; };
    /** Abre outra aba. O "voltar" do navegador volta. */
    ir(p: Pedido) {
        this.pedido = p;
        history.pushState(null, '', this.endereco());
    }
    /** Muda um filtro da aba de agora, e volta à primeira página. */
    filtrar(p: Pedido) {
        this.pedido = { ...this.pedido, pagina: undefined, ...p };
        history.replaceState(null, '', this.endereco());
    }
    lerEndereco() {
        this.pedido = doEndereco();
    }

    async carregar() {
        const { caminho, aba } = this;
        if (!this.#lidos[caminho]) this.erro = '';
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        this.#velho = false;
        try {
            const valor = await pedir<object>('GET', `api/manutencao/${caminho}`, undefined, em.signal);
            this.#lidos = { ...this.#lidos, [caminho]: { valor, em: quadro.agora } };
            this.#anterior = { aba, valor };
            this.erro = '';
        } catch (e) {
            if (em.signal.aborted) return;
            this.erro = (e as Error).message;
        }
        this.carregando = false;
    }
    /** Só a tela de agora continua valendo; as outras buscam de novo quando abrirem. */
    #soltar() {
        const { caminho } = this;
        this.#lidos = this.#lidos[caminho] ? { [caminho]: this.#lidos[caminho] } : {};
    }
    /** Alguma coisa mudou no servidor. */
    receber() {
        this.#soltar();
        this.#velho = true;
        if (ui.tela === 'manutencao' && document.visibilityState === 'visible') this.carregar();
    }
    /** As janelas são compromissos da Agenda. */
    mudouAAgenda() {
        if (this.aba === 'programadas') this.receber();
    }
    /** Grava uma mudança no que o vigia ignora, e mostra como ficou. */
    async mandar(metodo: 'POST' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, `api/manutencao/${caminho}`, corpo);
        // Recusou também relê: pode ser que outra pessoa já tenha mexido.
        this.#soltar();
        await this.carregar();
        return deu;
    }
    /** Enquanto a tela está aberta. Aba escondida não consulta; ao voltar, atualiza se passou da hora. */
    acompanhar() {
        const sozinho = () => { if (document.visibilityState === 'visible' && !this.carregando) this.carregar(); };
        const relogio = setInterval(sozinho, RITMO);
        const aoVoltar = () => {
            quadro.tique();
            if (this.#velho || quadro.agora - (this.#lidos[this.caminho]?.em ?? 0) >= RITMO / 1000) sozinho();
        };
        document.addEventListener('visibilitychange', aoVoltar);
        return () => {
            clearInterval(relogio);
            document.removeEventListener('visibilitychange', aoVoltar);
            this.#em?.abort();
            this.carregando = false;
        };
    }
}

export const manutencao = new Manutencao();
export const nomeDoSistema = (id: number | null) => (id === null ? null : quadro.sistemas.get(id)?.nome ?? `Sistema ${id}`);
