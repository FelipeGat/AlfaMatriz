import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { quadro } from '../quadro.svelte';
import { avisar, fazer, frase } from '../recados.svelte';
import type { Recorte, Valor } from '../recortes.svelte';
import { achatar, diaInteiro, diaIso, plural } from '../texto';
import { ui } from '../ui.svelte';
import type { Cliente, Completo, Ficha, Licenca, Revenda, Uso } from './tipos';

export const LICENCAS: Record<Licenca, { rotulo: string; varias: string; cor: string | null; dica: string }> = {
    suspensa: { rotulo: 'Suspensa', varias: 'Suspensas', cor: 'crit', dica: 'O cliente está sem acesso ao sistema' },
    vencida: { rotulo: 'Vencida', varias: 'Vencidas', cor: 'crit', dica: 'A licença já passou do último dia' },
    vencendo: { rotulo: 'Vencendo', varias: 'Vencendo', cor: 'warn', dica: 'Termina nos próximos 15 dias' },
    pendente: { rotulo: 'Aguarda liberação', varias: 'Aguardam liberação', cor: 'amber', dica: 'O pedido chegou e a licença ainda não foi liberada' },
    ativa: { rotulo: 'Ativa', varias: 'Em dia', cor: 'good', dica: 'Licença em vigor' },
    sem_licenca: { rotulo: 'Sem licença', varias: 'Sem licença', cor: null, dica: 'Usa o sistema, sem licença registrada' },
};
/** As que pedem alguma coisa de alguém. */
export const ATENCAO: Licenca[] = ['pendente', 'vencendo', 'vencida', 'suspensa'];
/** O que deixou de usar não conta; o que espera a liberação conta, mesmo ainda sem uso. */
/** Quem espera e quem foi suspenso vêm como "não usa" do outro sistema, mas é aqui que se libera e se reativa. */
export const emUso = (c: Cliente) => c.sistemas.filter((u) => u.ativo || u.licenca === 'pendente' || (u.licenca === 'suspensa' && !u.saiu));
export const pedeAtencao = (c: Cliente) => emUso(c).some((u) => ATENCAO.includes(u.licenca));
export const pagamentoDe = (c: Cliente) => (c.pagamento === 'atrasado' ? { rotulo: `Atrasado há ${plural(c.dias_de_atraso, 'dia', 'dias')}`, cor: 'crit' } : c.pagamento === 'em_dia' ? { rotulo: 'Em dia', cor: 'good' } : { rotulo: 'Sem cobrança', cor: null });

const ORDENS = { mensal: 'Maior receita', clientes: 'Mais clientes', nome: 'Nome' } as const;
export type Ordem = keyof typeof ORDENS;
export const NOMES_DAS_ORDENS = Object.entries(ORDENS) as [Ordem, string][];

/** `cliente` e `ver` são o cliente e a revenda abertos; `revenda` é o filtro. */
export type Pedido = Partial<Record<'aba' | 'busca' | 'licenca' | 'revenda' | 'sistema' | 'status' | 'cobranca' | 'pagamento' | 'ordem' | 'pagina' | 'cliente' | 'ver', string>>;
/** O servidor avisa quando algo muda. Isto é a rede para quando a ligação cai sem dizer. */
const RITMO = 5 * 60_000;
export const POR_PAGINA = 50;

function doEndereco(): Pedido {
    const { q, nova, ...p } = Object.fromEntries([...new URLSearchParams(location.search)].filter(([, v]) => v)) as Pedido & { q?: string; nova?: string };
    // Os links antigos da lista de revendas procuravam por `q`.
    return q && !p.busca ? { ...p, busca: q } : p;
}

/** Revendas e clientes. O endereço diz a aba, os filtros e o que está aberto: o F5 e o link copiado abrem igual. */
class Carteira {
    pedido = $state.raw<Pedido>(ui.tela === 'revendas' ? doEndereco() : {});
    dados = $state.raw<Completo | null>(null);
    erro = $state('');
    carregando = $state(false);
    /** As linhas que acabaram de mudar, para a tela apontar: "c12" é cliente, "r3" é revenda. */
    mudaram = new SvelteSet<string>();
    criando = $state<'cliente' | 'revenda' | null>(null);
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;

    aba = $derived.by((): 'revendas' | 'clientes' => {
        const { eu } = quadro;
        if (!eu.revendas.ler) return 'clientes';
        return eu.clientes.ler && (this.pedido.aba === 'clientes' || (!this.pedido.aba && !!this.pedido.cliente)) ? 'clientes' : 'revendas';
    });
    clienteAberto = $derived(Math.trunc(Number(this.pedido.cliente)) || null);
    revendaAberta = $derived(Math.trunc(Number(this.pedido.ver)) || null);
    cliente = $derived(this.dados?.clientes.find((c) => c.id === this.clienteAberto));
    revenda = $derived(this.dados?.revendas.find((r) => r.id === this.revendaAberta));
    termo = $derived((this.pedido.busca ?? '').trim());
    hoje = $derived(diaIso(quadro.agora));

    produto = (id: number) => this.dados?.produtos.find((p) => p.id === id);
    /** "Vence em 5 dias" ajuda mais que a palavra "Vencendo". */
    situacao(u: Uso): string {
        const dias = u.fim ? Math.round((Date.parse(u.fim) - Date.parse(this.hoje)) / 86400000) : 0;
        if (u.licenca === 'vencendo') return dias === 0 ? 'Vence hoje' : `Vence em ${plural(dias, 'dia', 'dias')}`;
        if (u.licenca === 'vencida') return `Vencida há ${plural(-dias, 'dia', 'dias')}`;
        return LICENCAS[u.licenca].rotulo;
    }
    prazo = (u: Uso) => [u.plano, u.fim && u.licenca !== 'pendente' ? `até ${diaInteiro(u.fim)}` : ''].filter(Boolean).join(' · ');

    // ---- clientes ---------------------------------------------------------------------------

    #textos = $derived(new Map((this.dados?.clientes ?? []).map((c) => [c.id, achatar([
        c.nome, c.razao_social, c.fantasia, c.documento, c.documento?.replace(/\W/g, ''), c.cidade, c.uf, c.email, c.telefone, c.revenda_nome,
        ...emUso(c).map((u) => quadro.sistema(u.sistema)?.nome),
    ].filter(Boolean).join('\n'))])));
    #palavras = $derived.by(() => {
        // Quem cola o CNPJ com pontos procura o mesmo que quem digita só os números.
        const solto = this.termo.replace(/[.\-/]/g, '');
        return achatar(/^\d+$/.test(solto) ? solto : this.termo).split(/\s+/).filter(Boolean);
    });
    /** O que os filtros escolhem, sem a situação da licença: é sobre isto que os botões dela contam. */
    #recorte = $derived.by(() => {
        const { revenda, sistema, status, cobranca, pagamento } = this.pedido;
        return (this.dados?.clientes ?? []).filter((c) => this.#palavras.every((p) => this.#textos.get(c.id)!.includes(p))
            && (!revenda || (c.revenda_nome ? String(c.revenda) : 'sem') === revenda) && (!sistema || emUso(c).some((u) => String(u.sistema) === sistema))
            && (!status || c.ativo === (status === 'ativo')) && (!cobranca || c.contrato === (cobranca === 'contrato')) && (!pagamento || c.pagamento === pagamento));
    });
    /** Com um sistema escolhido, só a licença dele interessa. */
    #tem = (c: Cliente, l: string) => emUso(c).some((u) => (!this.pedido.sistema || String(u.sistema) === this.pedido.sistema) && (l === 'atencao' ? ATENCAO.includes(u.licenca) : u.licenca === l));
    quantosCom = (l: Licenca) => this.#recorte.filter((c) => this.#tem(c, l)).length;
    clientes = $derived(this.pedido.licenca ? this.#recorte.filter((c) => this.#tem(c, this.pedido.licenca!)) : this.#recorte);

    #recorteDe(chave: 'revenda' | 'sistema' | 'status' | 'cobranca' | 'pagamento' | 'licenca', rotulo: string, valores: Omit<Valor, 'n'>[], de: (c: Cliente, v: string) => boolean): Recorte {
        const escolhido = this.pedido[chave];
        const todos = this.dados?.clientes ?? [];
        return {
            chave, rotulo, escolhidos: escolhido ? [escolhido] : [],
            valores: valores.map((v): Valor => ({ ...v, n: todos.filter((c) => de(c, v.valor)).length })).filter((v) => v.n || v.valor === escolhido),
            alternar: (v) => this.filtrar({ [chave]: this.pedido[chave] === v ? undefined : v }),
        };
    }
    daRevenda = $derived.by(() => {
        const nomes = new Map((this.dados?.clientes ?? []).filter((c) => c.revenda_nome).map((c) => [String(c.revenda), c.revenda_nome!]));
        const r = this.#recorteDe('revenda', 'Revenda', [...[...nomes].map(([valor, rotulo]) => ({ valor, rotulo })), { valor: 'sem', rotulo: 'Sem revenda' }], (c, v) => (c.revenda_nome ? String(c.revenda) : 'sem') === v);
        r.valores.sort((a, b) => b.n! - a.n!);
        return r;
    });
    doSistema = $derived.by(() => {
        const r = this.#recorteDe('sistema', 'Sistema', [...quadro.sistemas.values()].map((s) => ({ valor: String(s.id), rotulo: s.nome, sistema: s })), (c, v) => emUso(c).some((u) => String(u.sistema) === v));
        r.valores.sort((a, b) => b.n! - a.n!);
        return r;
    });
    outros = $derived([
        this.#recorteDe('status', 'Cadastro', [{ valor: 'ativo', rotulo: 'Ativos' }, { valor: 'inativo', rotulo: 'Inativos' }], (c, v) => c.ativo === (v === 'ativo')),
        this.#recorteDe('cobranca', 'Como paga', [{ valor: 'contrato', rotulo: 'Contrato mensal' }, { valor: 'avulso', rotulo: 'Avulso' }], (c, v) => c.contrato === (v === 'contrato')),
        this.#recorteDe('pagamento', 'Pagamento', [{ valor: 'atrasado', rotulo: 'Atrasado' }, { valor: 'em_dia', rotulo: 'Em dia' }, { valor: 'sem_cobranca', rotulo: 'Sem cobrança' }], (c, v) => c.pagamento === v),
        this.#recorteDe('licenca', 'Licença', [{ valor: 'ativa', rotulo: 'Em dia' }, { valor: 'sem_licenca', rotulo: 'Sem licença' }], (c, v) => emUso(c).some((u) => u.licenca === v)),
    ].filter((r) => r.valores.length));

    // ---- revendas ---------------------------------------------------------------------------

    ordem = $derived(this.pedido.ordem && this.pedido.ordem in ORDENS ? (this.pedido.ordem as Ordem) : 'mensal');
    revendas = $derived.by(() => {
        const { status } = this.pedido;
        const { ordem } = this;
        return (this.dados?.revendas ?? [])
            .filter((r) => (!status || r.ativo === (status === 'ativo')) && this.#palavras.every((p) => achatar([r.nome, r.cnpj, r.cnpj?.replace(/\W/g, ''), r.contato, r.email, r.telefone].filter(Boolean).join('\n')).includes(p)))
            .sort((a, b) => (ordem === 'nome' ? 0 : b[ordem] - a[ordem]) || a.nome.localeCompare(b.nome, 'pt-BR'));
    });

    /** Quantos filtros valem na aba aberta. */
    quantos = $derived([this.termo, this.pedido.status, ...(this.aba === 'clientes' ? [this.pedido.revenda, this.pedido.sistema, this.pedido.cobranca, this.pedido.pagamento, this.pedido.licenca] : [])].filter(Boolean).length);
    pagina = $derived(Math.min(Math.max(1, Math.trunc(Number(this.pedido.pagina)) || 1), Math.max(1, Math.ceil((this.aba === 'clientes' ? this.clientes : this.revendas).length / POR_PAGINA))));
    contexto = $derived.by(() => {
        if (!this.dados) return '';
        const [vistos, todos, nome] = this.aba === 'clientes' ? [this.clientes.length, this.dados.clientes.length, ['cliente', 'clientes']] as const : [this.revendas.length, this.dados.revendas.length, ['revenda', 'revendas']] as const;
        return `${this.quantos ? `${vistos} de ` : ''}${plural(todos, nome[0], nome[1])}`;
    });

    #escrever(p: Pedido) {
        this.pedido = p;
        const q = new URLSearchParams(Object.entries(p).filter((x): x is [string, string] => !!x[1])).toString();
        history.replaceState(null, '', q ? `revendas?${q}` : 'revendas');
    }
    /** Filtro novo começa da primeira página. */
    filtrar = (p: Pedido) => this.#escrever({ ...this.pedido, pagina: undefined, ...p });
    limpar = () => this.#escrever({ aba: this.pedido.aba, ordem: this.pedido.ordem, cliente: this.pedido.cliente, ver: this.pedido.ver });
    trocarAba = (aba: 'revendas' | 'clientes', p: Pedido = {}) => this.#escrever({ aba: aba === 'clientes' ? aba : undefined, ...p });
    abrirCliente = (id: number | null) => this.#escrever({ ...this.pedido, aba: this.aba === 'clientes' ? 'clientes' : undefined, cliente: id ? String(id) : undefined });
    abrirRevenda = (id: number | null) => this.#escrever({ ...this.pedido, ver: id ? String(id) : undefined });
    /** Pelo menu: começa limpo, e o "voltar" do navegador volta. */
    ir(p: Pedido) {
        history.pushState(null, '', 'revendas');
        this.#escrever(p);
    }
    lerEndereco() {
        this.pedido = doEndereco();
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        this.#velho = false;
        try {
            const d = await pedir<Completo>('GET', 'api/carteira', undefined, em.signal);
            if (this.dados && this.dados.marca !== d.marca) {
                this.#comparar('c', this.dados.clientes, d.clientes);
                this.#comparar('r', this.dados.revendas, d.revendas);
            }
            this.dados = d;
            this.#lidoEm = quadro.agora;
            this.erro = '';
        } catch (e) {
            if (em.signal.aborted) return;
            this.erro = frase(e);
        }
        this.carregando = false;
    }
    #comparar(tipo: string, antes: (Cliente | Revenda)[], agora: (Cliente | Revenda)[]) {
        const eram = new Map(antes.map((x) => [x.id, JSON.stringify(x)]));
        for (const x of agora) if (eram.get(x.id) !== JSON.stringify(x)) {
            const chave = tipo + x.id;
            this.mudaram.add(chave);
            setTimeout(() => this.mudaram.delete(chave), 1800);
        }
    }
    receber(marca: string) {
        if (marca === this.dados?.marca) return;
        this.#velho = true;
        if (ui.tela === 'revendas' && document.visibilityState === 'visible') this.carregar();
    }
    /** Enquanto a tela está aberta. Aba escondida não consulta; ao voltar, atualiza se mudou algo. */
    acompanhar() {
        this.carregar();
        const sozinho = () => { if (document.visibilityState === 'visible' && !this.carregando) this.carregar(); };
        const relogio = setInterval(sozinho, RITMO);
        const aoVoltar = () => {
            quadro.tique();
            if (this.#velho || quadro.agora - this.#lidoEm >= RITMO / 1000) sozinho();
        };
        document.addEventListener('visibilitychange', aoVoltar);
        return () => {
            clearInterval(relogio);
            document.removeEventListener('visibilitychange', aoVoltar);
            this.#em?.abort();
            this.carregando = false;
            this.criando = null;
        };
    }

    ficha = (id: number, sinal: AbortSignal) => pedir<Ficha>('GET', `api/clientes/${id}`, undefined, sinal);
    /** Grava e mostra como ficou. Recusou também relê: pode ser que outra pessoa já tenha mexido. */
    async mandar(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, `api/${caminho}`, corpo);
        await this.carregar();
        return deu;
    }
    /** Cadastra e devolve o número do cadastro novo. */
    /** O número do que nasceu, ou a frase da recusa: ela aparece na própria janela, sem tapar os botões. */
    async cadastrar(caminho: 'clientes' | 'revendas', corpo: object): Promise<number | string> {
        try {
            const { id, aviso } = await pedir<{ id: number; aviso: string }>('POST', `api/${caminho}`, corpo);
            avisar(aviso);
            await this.carregar();
            return id;
        } catch (e) {
            return frase(e);
        }
    }
}

export const carteira = new Carteira();
