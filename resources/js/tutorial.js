/**
 * O tutorial das novidades (T-715): escurece a tela, destaca uma coisa por vez e
 * avança com o clique da pessoa. A moldura é `layouts/tutorial`; os passos,
 * `tutorial-passos.js`.
 *
 * Novidade nova: troque os passos e o `User::TUTORIAL`, e todos veem de novo.
 */
import { PASSOS, achar, fecharChat, naTela } from './tutorial-passos';

const pausa = (ms) => new Promise((ok) => setTimeout(ok, ms));
const modaisAbertos = () => [...document.querySelectorAll('[data-modal]')].filter(naTela);

/** Fecha os modais e o chat, para o quadro aparecer inteiro. */
function arrumar() {
    modaisAbertos().forEach((modal) => window.dispatchEvent(new CustomEvent('close-modal', { detail: modal.dataset.modal })));
    // Em tela cheia faltam a busca e os filtros.
    document.querySelector('[aria-label="Sair da tela cheia"]')?.click();
    fecharChat();
}

/** O retângulo que cobre o alvo (ou todos, com `juntos`). */
function moldura({ alvo, juntos }) {
    const todos = [...document.querySelectorAll(alvo)].filter(naTela).map((el) => el.getBoundingClientRect());
    const rs = juntos ? todos : todos.slice(0, 1);

    return rs.length && {
        left: Math.min(...rs.map((r) => r.left)), top: Math.min(...rs.map((r) => r.top)),
        right: Math.max(...rs.map((r) => r.right)), bottom: Math.max(...rs.map((r) => r.bottom)),
    };
}

export const tutorial = ({ abrir, quadro, visto }) => ({
    aberto: false,
    /** O passo atual; antes do primeiro é a abertura e depois do último, o fim. */
    n: -1,
    total: PASSOS.length,
    indo: false,

    get passo() {
        return PASSOS[this.n];
    },

    init() {
        // Enquanto o tutorial está aberto, só ele recebe clique e tecla: um clique
        // perdido mudaria uma tarefa de verdade. Na captura, para chegar antes dos
        // atalhos do quadro e dos modais.
        ['pointerdown', 'mousedown', 'click', 'dragstart'].forEach((tipo) => window.addEventListener(tipo, (e) => this.filtrar(e), true));
        window.addEventListener('keydown', (e) => this.teclar(e), true);

        const endereco = new URL(location.href);
        if (endereco.searchParams.has('tutorial')) {
            endereco.searchParams.delete('tutorial');
            history.replaceState(null, '', endereco);
            this.$nextTick(() => this.comecar());
        } else if (abrir) {
            // Quem já está com uma tarefa aberta ou escrevendo veio fazer outra
            // coisa: o tutorial espera a próxima tela.
            setTimeout(() => {
                const ocupada = modaisAbertos().length || document.activeElement?.matches('input, textarea, select');
                if (! ocupada) this.abertura();
            }, 800);
        }
    },

    abertura() {
        this.n = -1;
        this.mostrar();
    },

    comecar() {
        this.marcarVisto();
        if (document.querySelector('[data-barra-de-filtros]')) this.ir(0);
        else location.href = quadro + '?tutorial=1';
    },

    avancar() {
        if (this.indo) return;
        if (! this.passo) return this.n < 0 ? this.comecar() : this.sair();

        const { clique, alvo } = this.passo;
        if (clique) {
            // Há quem só responda ao começo do clique: o cartão do quadro
            // (`foiClique`) e a lista de nomes do "@".
            const el = achar(alvo);
            el?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }));
            el?.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
            el?.click();
        }
        this.ir(this.n + 1);
    },

    async ir(n) {
        this.indo = true;
        // Depois de um clique a tela pode estar buscando o que abriu.
        let espera = this.passo?.clique ? 5000 : 300;
        for (; n < PASSOS.length; n++) {
            const { alvo, limpo, antes } = PASSOS[n];
            if (limpo) {
                arrumar();
                await pausa(250);
            }
            antes?.();
            const ate = Date.now() + espera;
            do await pausa(50); while (! achar(alvo) && Date.now() < ate);
            if (achar(alvo)) break;
            espera = 0;
        }
        // Saiu no meio da espera: o que o último clique abriu fecha também.
        if (! this.indo) return arrumar();
        this.indo = false;

        this.n = n;
        if (this.passo) achar(this.passo.alvo).scrollIntoView({ block: 'center', inline: 'nearest' });
        else arrumar();
        this.mostrar();
    },

    mostrar() {
        const fechado = ! this.aberto;
        this.aberto = true;
        // O Alpine só mostra o cartão no próximo `setTimeout`.
        setTimeout(() => this.$refs.avancar.focus({ preventScroll: true }), 50);
        if (fechado) this.acompanhar();
    },

    sair() {
        this.marcarVisto();
        if (this.passo) arrumar();
        this.indo = false;
        this.aberto = false;
    },

    marcarVisto() {
        if (! abrir) return;
        abrir = false;
        fetch(visto, {
            method: 'POST', keepalive: true,
            headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        });
    },

    /** Segue o alvo a cada quadro: modal que desliza, rolagem, tela que muda de tamanho. */
    acompanhar() {
        if (! this.aberto) return;
        requestAnimationFrame(() => this.acompanhar());

        const { destaque, cartao } = this.$refs;
        const [L, A, folga] = [innerWidth, innerHeight, 12];
        const [l, a] = [cartao.offsetWidth, cartao.offsetHeight];
        const alvo = this.passo && moldura(this.passo);
        const por = (el, estilo) => Object.entries(estilo).forEach(([nome, valor]) => { el.style[nome] = valor + 'px'; });

        if (! alvo) {
            por(destaque, { left: L / 2, top: A / 2, width: 0, height: 0 });
            por(cartao, { left: (L - l) / 2, top: (A - a) / 2 });
            return;
        }

        // Alvo maior que a tela é cortado nela, para o contorno aparecer inteiro.
        const r = {
            x: Math.max(4, alvo.left - 4), y: Math.max(4, alvo.top - 4),
            d: Math.min(L - 4, alvo.right + 4), b: Math.min(A - 4, alvo.bottom + 4),
        };
        por(destaque, { left: r.x, top: r.y, width: r.d - r.x, height: r.b - r.y });

        const dentro = (v, max) => Math.max(folga, Math.min(v, max - folga));
        const [x, y] = [dentro(r.x, L - l), dentro(r.y, A - a)];
        // Embaixo, em cima, à esquerda, à direita; sem lugar, por cima do pé do alvo.
        if (r.b + folga + a < A) por(cartao, { left: x, top: r.b + folga });
        else if (r.y - folga - a > 0) por(cartao, { left: x, top: r.y - folga - a });
        else if (r.x - folga - l > 0) por(cartao, { left: r.x - folga - l, top: y });
        else if (r.d + folga + l < L) por(cartao, { left: r.d + folga, top: y });
        else por(cartao, { left: x, top: A - a - folga });
    },

    filtrar(evento) {
        // O clique que o próprio tutorial faz (`avancar`, `arrumar`) passa.
        if (! this.aberto || ! evento.isTrusted || this.$refs.cartao.contains(evento.target)) return;
        evento.preventDefault();
        evento.stopImmediatePropagation();
        if (evento.type === 'click' && this.passo?.clique && achar(this.passo.alvo)?.contains(evento.target)) this.avancar();
    },

    teclar(evento) {
        if (! this.aberto) return;
        evento.stopImmediatePropagation();
        // Recarregar, copiar e os outros atalhos do navegador continuam valendo.
        if (evento.ctrlKey || evento.metaKey || /^F\d/.test(evento.key)) return;
        const noCartao = this.$refs.cartao.contains(document.activeElement);
        if (noCartao && ['Enter', ' '].includes(evento.key)) return;
        evento.preventDefault();
        if (evento.key === 'Escape') this.sair();
        if (evento.key === 'Enter') this.avancar();
        if (evento.key === 'Tab') {
            const botoes = [...this.$refs.cartao.querySelectorAll('button')].filter(naTela);
            const passo = evento.shiftKey ? -1 : 1;
            botoes.at((botoes.indexOf(document.activeElement) + passo) % botoes.length).focus();
        }
    },
});
