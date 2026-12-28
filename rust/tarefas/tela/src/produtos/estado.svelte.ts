import { SvelteSet } from 'svelte/reactivity';
import { pedir } from '../api';
import { carteira } from '../carteira/estado.svelte';
import { filtros } from '../filtros.svelte';
import { reais } from '../funil/formato';
import { quadro } from '../quadro.svelte';
import { avisar, fazer, frase } from '../recados.svelte';
import { diaIso, noPlural, plural } from '../texto';
import { guardar, ler, ui } from '../ui.svelte';
import type { Completo, Historico, Preco, Produto } from './tipos';

export const CATEGORIAS = { saas: 'SaaS', crm: 'CRM' } as const;
const numero = new Intl.NumberFormat('pt-BR');
const umaCasa = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });
export const inteiro = (n: number) => numero.format(n);
export const porcento = (parte: number, todo: number) => `${umaCasa.format(todo > 0 ? (parte / todo) * 100 : 0)}%`;

/** "academia ativa" vira "10 academias ativas". O que está entre parênteses é explicação, e não se repete. */
export function contar(n: number, unidade: string | null): string {
    const nome = (unidade ?? '').replace(/\s*\(.*\)\s*$/, '') || 'cliente';
    return `${inteiro(n)} ${n === 1 ? nome : noPlural(nome)}`;
}
/** Quanto custa, numa frase. */
export function frasePreco(p: Pick<Preco, 'base' | 'inclusas' | 'excedente' | 'limite'>): string {
    const ate = p.limite ? `, até ${inteiro(p.limite)}` : '';
    if (p.excedente === null) return `${reais(p.base)} por mês${ate}`;
    if (!p.base && !p.inclusas) return `${reais(p.excedente)} por unidade${ate}`;
    return `${reais(p.base)} por mês${p.inclusas ? ` com ${inteiro(p.inclusas)} ${p.inclusas === 1 ? 'incluída' : 'incluídas'}` : ''}, mais ${reais(p.excedente)} por unidade ${p.inclusas ? 'a mais' : ''}`.trim() + ate;
}
export const cancelou = (p: Produto) => (p.clientes + p.cancelados ? (p.cancelados / (p.clientes + p.cancelados)) * 100 : 0);
/** Acima disto a perda de clientes pede atenção. */
export const PERDE_MUITO = 10;
/** Clientes que usam e ninguém cobra, porque nenhum preço atende aquela quantidade. */
export const semCobranca = (p: Produto) => p.partes.filter((x) => x.preco === null).reduce((n, x) => n + x.clientes, 0);

export type Aba = 'produtos' | 'internos';
export type Pedido = Partial<Record<'aba' | 'ver' | 'so', string>>;
const RITMO = 5 * 60_000;
const doEndereco = (): Pedido => Object.fromEntries([...new URLSearchParams(location.search)].filter(([k, v]) => v && ['aba', 'ver', 'so'].includes(k)));

/** Produtos e sistemas internos. O endereço diz a aba e o que está aberto. */
class Produtos {
    pedido = $state.raw<Pedido>(ui.tela === 'produtos' ? doEndereco() : {});
    dados = $state.raw<Completo | null>(null);
    erro = $state('');
    carregando = $state(false);
    /** As linhas que acabaram de mudar, para a tela apontar. */
    mudaram = new SvelteSet<number>();
    criando = $state<'produto' | 'interno' | null>(null);
    // Chave própria: a da tela em PHP faria quem parou lá em cartões não abrir na lista, que é o padrão.
    cartoes = $state(ler('alfamatriz:produtos-visao') === 'cartoes');
    #em: AbortController | undefined;
    #lidoEm = 0;
    #velho = false;

    aberto = $derived(Math.trunc(Number(this.pedido.ver)) || null);
    atual = $derived(this.dados?.sistemas.find((s) => s.id === this.aberto));
    /** O link que só diz a ficha abre a lista em que ela está. */
    aba = $derived<Aba>(this.pedido.aba === 'internos' || (!this.pedido.aba && this.atual?.natureza === 'interno') ? 'internos' : 'produtos');
    hoje = $derived(diaIso(quadro.agora));

    /** O que rende mais vem primeiro: a primeira linha é o produto que sustenta a casa. */
    produtos = $derived((this.dados?.sistemas ?? []).filter((s) => s.natureza === 'produto').sort((a, b) => b.mensal - a.mensal || a.nome.localeCompare(b.nome, 'pt-BR')));
    internos = $derived((this.dados?.sistemas ?? []).filter((s) => s.natureza === 'interno'));
    pendentes = $derived(this.produtos.filter((p) => p.sem_preco));
    soPendentes = $derived(this.pedido.so === 'sem-preco' && this.pendentes.length > 0);
    lista = $derived(this.soPendentes ? this.pendentes : this.produtos);
    mensal = $derived(this.produtos.reduce((n, p) => n + p.mensal, 0));
    maior = $derived(Math.max(0, ...this.produtos.map((p) => p.mensal)));
    /** Só de produto ligado: o desligado não rende, e contá-lo baixaria a média sem nada ter mudado de preço. */
    licencas = $derived(this.produtos.filter((p) => p.ativo).reduce((n, p) => n + p.clientes, 0));

    contexto = $derived.by(() => {
        if (!this.dados) return '';
        if (this.aba === 'internos') return plural(this.internos.length, 'sistema interno', 'sistemas internos');
        const ativos = this.produtos.filter((p) => p.ativo).length;
        return `${plural(this.produtos.length, 'produto', 'produtos')} · ${plural(ativos, 'ativo', 'ativos')}`;
    });

    #escrever(p: Pedido) {
        this.pedido = p;
        const q = new URLSearchParams(Object.entries(p).filter((x): x is [string, string] => !!x[1])).toString();
        history.replaceState(null, '', q ? `produtos?${q}` : 'produtos');
    }
    trocarAba = (aba: Aba) => this.#escrever({ aba: aba === 'internos' ? aba : undefined });
    /** A ficha, com a lista em que ela está por baixo. */
    mostrar = (aba: Aba, id: number) => this.#escrever({ aba: aba === 'internos' ? aba : undefined, ver: String(id) });
    filtrarPendentes = () => this.#escrever({ ...this.pedido, so: this.soPendentes ? undefined : 'sem-preco' });
    abrir = (id: number | null) => this.#escrever({ ...this.pedido, aba: this.aba === 'internos' ? 'internos' : undefined, ver: id ? String(id) : undefined });
    /** Pelo menu: começa limpo, e o "voltar" do navegador volta. */
    ir(p: Pedido) {
        history.pushState(null, '', 'produtos');
        this.#escrever(p);
    }
    lerEndereco() {
        this.pedido = doEndereco();
    }
    trocarModo(cartoes: boolean) {
        this.cartoes = cartoes;
        guardar('alfamatriz:produtos-visao', cartoes ? 'cartoes' : 'lista');
    }

    verClientes(id: number) {
        carteira.ir({ aba: 'clientes', sistema: String(id) });
        ui.tela = 'revendas';
    }
    verTarefas(id: number) {
        filtros.limpar();
        ui.aba = 'quadro';
        ui.irPara('tarefas');
        filtros.sistema = String(id);
    }

    async carregar() {
        this.#em?.abort();
        const em = (this.#em = new AbortController());
        this.carregando = true;
        this.#velho = false;
        try {
            const d = await pedir<Completo>('GET', 'api/produtos', undefined, em.signal);
            const eram = new Map(this.dados?.sistemas.map((s) => [s.id, JSON.stringify(s)]));
            if (this.dados) for (const s of d.sistemas) if (eram.get(s.id) !== JSON.stringify(s)) {
                this.mudaram.add(s.id);
                setTimeout(() => this.mudaram.delete(s.id), 1800);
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
    receber(marca: string) {
        if (marca === this.dados?.marca) return;
        this.#velho = true;
        if (ui.tela === 'produtos' && document.visibilityState === 'visible') this.carregar();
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

    historico = (id: number, sinal: AbortSignal) => pedir<Historico>('GET', `api/produtos/${id}/historico`, undefined, sinal);
    /** Grava e mostra como ficou. Recusou também relê: pode ser que outra pessoa já tenha mexido. */
    async mandar(metodo: 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: object): Promise<boolean> {
        const deu = await fazer(metodo, `api/produtos/${caminho}`, corpo);
        await this.carregar();
        return deu;
    }
    /** O número do que nasceu, ou a frase da recusa: ela aparece na própria janela, sem tapar os botões. */
    async cadastrar(corpo: object, icone: File | null): Promise<number | string> {
        try {
            const { id, aviso } = await pedir<{ id: number; aviso: string }>('POST', 'api/produtos', corpo);
            avisar(aviso);
            // O cadastro já valeu: ícone recusado vira aviso, e não perda do que foi escrito.
            if (icone) await fazer('PUT', `api/produtos/${id}/icone`, icone);
            await this.carregar();
            return id;
        } catch (e) {
            return frase(e);
        }
    }
}

export const produtos = new Produtos();

/** O que o servidor aceita como ícone. Devolve a frase da recusa. */
export function recusaDoIcone(f: File): string | null {
    if (!['image/png', 'image/webp', 'image/jpeg'].includes(f.type)) return 'O ícone precisa ser uma imagem PNG, WebP ou JPG.';
    return f.size > 512 * 1024 ? 'O ícone precisa ter até 512 KB.' : null;
}
