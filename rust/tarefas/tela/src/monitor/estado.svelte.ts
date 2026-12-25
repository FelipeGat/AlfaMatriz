import { pedir } from '../api';
import { quadro } from '../quadro.svelte';
import { hora, plural } from '../texto';
import { ui } from '../ui.svelte';
import { horaComSegundos, instante } from './formato';
import type { Alertas, Cliente, ClienteNaLista, Hostinger, Incidente, NoAcesso, Relatorio, Retrato, Servidor, VisaoGeral } from './tipos';

export type Aba = 'geral' | 'acesso' | 'clientes' | 'incidentes' | 'relatorios';
export type Pedido = Partial<Record<'ver' | 'servidor' | 'cliente' | 'fonte' | 'situacao' | 'busca' | 'estado' | 'dias' | 'sev' | 'visao' | 'origem' | 'kind' | 'periodo' | 'lembretes' | 'janela' | 'pagina', string>>;

export const ABAS: [Aba, string, string][] = [['geral', 'Geral', 'bolt'], ['acesso', 'Acesso', 'key'], ['clientes', 'Clientes', 'users'], ['incidentes', 'Incidentes', 'alert-triangle'], ['relatorios', 'Relatórios', 'chart-bar']];
export const FONTES = ['AlfaControl', 'AlfaGym', 'AlfaJornada'];
export const JANELAS: [string, string][] = [['24h', '24 horas'], ['7d', '7 dias'], ['30d', '30 dias']];
/** O dado muda no monitor a cada 5 s; a tela o busca neste ritmo, e na hora quando chega um alerta. */
const RITMO = 30_000;

const um = <T extends string>(v: string | undefined, opcoes: readonly T[]): T => opcoes.find((o) => o === v) ?? opcoes[0]!;
/** `page` é o nome que os links antigos usam. */
const doEndereco = () => Object.fromEntries([...new URLSearchParams(location.search)].flatMap(([c, v]) => (v ? [[c === 'page' ? 'pagina' : c, v]] : []))) as Pedido;
const consulta = (p: object) => new URLSearchParams(Object.entries(p).filter(([, v]) => v)).toString();

/** As telas do Monitor. O endereço diz qual, com que filtro: o "voltar" e o link copiado abrem igual. */
class Monitor {
    pedido = $state.raw<Pedido>(doEndereco());
    aba = $derived(um(this.pedido.ver, ABAS.map((a) => a[0])));
    tela = $derived(this.pedido.servidor ? 'servidor' as const : this.pedido.cliente ? 'cliente' as const : this.aba);

    fonte = $derived(um(this.pedido.fonte, FONTES));
    situacao = $derived(um(this.pedido.situacao, ['todos', 'online', 'offline'] as const));
    busca = $derived((this.pedido.busca ?? '').trim());
    estado = $derived(um(this.pedido.estado, ['aberto', 'historico'] as const));
    dias = $derived(Number(um(this.pedido.dias, ['7', '1', '30'])));
    sev = $derived(um(this.pedido.sev, ['', 'crit', 'warn'] as const));
    porCliente = $derived(this.pedido.visao === 'cliente');
    alertas = $derived(this.aba === 'incidentes' && this.pedido.origem === 'alertas');
    kind = $derived(this.pedido.kind ?? '');
    periodo = $derived(um(this.pedido.periodo, ['7', '30', '90']));
    lembretes = $derived(this.pedido.lembretes === '1');
    janela = $derived(um(this.pedido.janela, ['24h', '7d', '30d']));
    pagina = $derived(Math.max(1, Math.trunc(Number(this.pedido.pagina)) || 1));

    /** Clientes do Acesso que a pessoa abriu ou recolheu: a atualização sozinha não desfaz a escolha. */
    abertos = $state<Record<string, boolean>>({});
    carregando = $state(false);
    erro = $state('');
    /** O que já veio de cada endereço: voltar a uma aba mostra na hora, e atualiza por trás. */
    #lidos = $state.raw<Record<string, { valor: unknown; em: number }>>({});
    #em: AbortController | undefined;

    caminho = $derived.by(() => {
        switch (this.tela) {
            case 'servidor': return `servidores/${encodeURIComponent(this.pedido.servidor!)}`;
            case 'cliente': return `clientes/${encodeURIComponent(this.pedido.cliente!)}`;
            case 'acesso': return `acesso?fonte=${this.fonte}`;
            case 'incidentes': return this.alertas
                ? `alertas?${consulta({ kind: this.kind, periodo: this.periodo, lembretes: this.lembretes ? '1' : '', pagina: this.pagina > 1 ? String(this.pagina) : '' })}`
                : `incidentes?${consulta({ estado: this.estado, dias: this.estado === 'historico' ? String(this.dias) : '', sev: this.sev })}`;
            case 'relatorios': return `relatorio?janela=${this.janela}`;
            default: return this.tela;
        }
    });
    /** Troca de filtro nos incidentes: a lista de antes fica, apagada, até a nova chegar. */
    #anterior = $state.raw<{ de: string; valor: unknown } | null>(null);
    #lista = $derived(this.tela === 'incidentes' ? `incidentes${this.alertas ? ':alertas' : ''}` : '');
    trocando = $derived(!this.#lidos[this.caminho] && !this.erro && !!this.#lista && this.#anterior?.de === this.#lista);
    valor = $derived(this.#lidos[this.caminho]?.valor ?? (this.trocando ? this.#anterior!.valor : undefined));
    /** O retrato do AlfaMonitor que a tela mostra. Os alertas recebidos são nossos, e não têm um. */
    retrato = $derived(this.valor === undefined || this.alertas ? null : (this.tela === 'geral' ? (this.valor as { visao: Retrato<object> }).visao : this.valor as Retrato<object>));

    #como = <T>() => (this.retrato?.dados ?? null) as T | null;
    geral = $derived(this.tela === 'geral' ? this.#como<VisaoGeral>() : null);
    hostinger = $derived(this.tela === 'geral' ? (this.valor as { hostinger: Retrato<Hostinger> | null } | undefined)?.hostinger ?? null : null);
    acesso = $derived(this.tela === 'acesso' ? this.#como<NoAcesso>()?.fontes?.find((f) => f.fonte === this.fonte) ?? null : null);
    servidor = $derived(this.tela === 'servidor' ? this.#como<Servidor>() : null);
    clientes = $derived(this.tela === 'clientes' ? this.#como<{ clientes?: ClienteNaLista[] }>()?.clientes ?? [] : []);
    cliente = $derived(this.tela === 'cliente' ? this.#como<Cliente>() : null);
    incidentes = $derived(this.tela === 'incidentes' && !this.alertas ? this.#como<{ incidentes?: Incidente[] }>()?.incidentes ?? [] : []);
    recebidos = $derived(this.alertas ? (this.valor as Alertas | undefined) ?? null : null);
    relatorio = $derived(this.tela === 'relatorios' ? this.#como<Relatorio>() : null);
    geradoEm = $derived(instante(this.retrato?.dados?.gerado_em));

    hora = $derived.by(() => {
        if (this.geradoEm) return `dados de ${horaComSegundos(this.geradoEm)}`;
        const lido = this.#lidos[this.caminho];
        return lido && this.alertas ? `atualizado às ${hora(lido.em)}` : '';
    });
    contexto = $derived.by(() => {
        if (this.trocando) return '';
        if (this.recebidos) return plural(this.recebidos.fora, 'alerta aberto', 'alertas abertos');
        if (this.geral) return this.geral.atencao?.length ? plural(this.geral.atencao.length, 'ponto de atenção', 'pontos de atenção') : 'tudo em ordem';
        if (this.acesso) return `${this.acesso.online ?? 0} de ${this.acesso.total ?? 0} aparelhos online no ${this.fonte}`;
        if (this.servidor) return (this.servidor.online ? 'online' : 'offline') + (this.servidor.vps?.hostname ? ` · ${this.servidor.vps.hostname}` : '');
        if (this.cliente) return `${this.cliente.dispositivos_online ?? 0} de ${this.cliente.dispositivos_total ?? 0} aparelhos online`;
        if (!this.retrato?.dados) return '';
        if (this.tela === 'clientes') return `${plural(this.clientes.length, 'cliente', 'clientes')} no monitor`;
        if (this.tela === 'incidentes') return plural(this.incidentes.length, 'incidente', 'incidentes') + (this.estado === 'aberto' ? ' em aberto' : ` em ${plural(this.dias, 'dia', 'dias')}`);
        return this.tela === 'relatorios' ? `últimos ${JANELAS.find((j) => j[0] === this.janela)![1]}` : '';
    });

    /** Servidor e cliente são telas filhas: o título é o nome, e o caminho de volta vem antes. */
    titulo = $derived(this.tela === 'servidor' ? this.servidor?.nome ?? 'Servidor' : this.tela === 'cliente' ? this.cliente?.nome ?? 'Cliente' : 'Monitor');
    migalhas = $derived.by<[string, Pedido][]>(() => (this.tela === 'servidor' ? [['Monitor', {}]] : this.tela === 'cliente' ? [['Monitor', {}], ['Clientes', { ver: 'clientes' }]] : []));
    acesa = $derived<Aba>(this.tela === 'servidor' ? 'geral' : this.tela === 'cliente' ? 'clientes' : this.aba);

    endereco = (p: Pedido = this.pedido) => { const q = consulta(p); return q ? `monitor?${q}` : 'monitor'; };
    /** Abre outra tela. O "voltar" do navegador volta. */
    ir(p: Pedido) {
        this.pedido = p;
        history.pushState(null, '', this.endereco());
    }
    /** Muda um filtro da tela de agora, e volta à primeira página. */
    filtrar(p: Pedido) {
        this.pedido = { ...this.pedido, pagina: undefined, ...p };
        // Letra por letra no "voltar" seria um castigo.
        history.replaceState(null, '', this.endereco());
    }
    lerEndereco() {
        this.pedido = doEndereco();
    }

    async carregar() {
        const [caminho, lista] = [this.caminho, this.#lista];
        if (!this.#lidos[caminho]) this.erro = '';
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        try {
            const valor = await pedir<object>('GET', `api/monitor/${caminho}`, undefined, em.signal);
            this.#lidos = { ...this.#lidos, [caminho]: { valor, em: quadro.agora } };
            if (lista) this.#anterior = { de: lista, valor };
            this.erro = '';
        } catch (e) {
            if (em.signal.aborted) return;
            this.erro = (e as Error).message;
        }
        this.carregando = false;
    }
    /** Relatório não se refaz sozinho: leva segundos, e quem lê perderia o lugar. */
    #sozinho = () => {
        if (ui.tela === 'monitor' && this.tela !== 'relatorios' && document.visibilityState === 'visible' && !this.carregando) this.carregar();
    };
    /** O AlfaMonitor acabou de mandar um alerta. */
    receber = () => this.#sozinho();
    /** Enquanto a tela está aberta. Aba escondida não consulta; ao voltar, atualiza se passou da hora. */
    acompanhar() {
        const relogio = setInterval(this.#sozinho, RITMO);
        const aoVoltar = () => {
            quadro.tique();
            if (quadro.agora - (this.#lidos[this.caminho]?.em ?? 0) >= RITMO / 1000) this.#sozinho();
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

export const monitor = new Monitor();
