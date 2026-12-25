import { agenda, terminaAMeiaNoite, ultimoDia, viraANoite, type Horario } from './compromissos.svelte';
import { comoHora, dias, diasEntre, minutos, somarDias } from './dias';
import { quadro } from './quadro.svelte';
import { limparRecados } from './recados.svelte';
import type { Compromisso } from './tipos';

/** Pelo meio muda de lugar; pela borda de baixo, de tamanho; pela borda direita, de quantos dias dura. */
export type Gesto = 'mover' | 'horas' | 'dias';

const PASSO = 15;
const DIA = 1440;
/** Menos que isto é um clique com a mão tremida. */
const TREMOR = 5;
/** Perto assim da beira, a grade rola sozinha. */
const BEIRA = 36;

const encaixar = (min: number) => Math.round(min / PASSO) * PASSO;
const entre = (n: number, de: number, ate: number) => Math.min(ate, Math.max(de, n));


/** Como o compromisso fica depois de puxado tantos dias e tantos minutos. */
export function puxar(c: Compromisso, gesto: Gesto, andou: number, min: number): Compromisso {
    const noite = viraANoite(c);
    const ultimo = ultimoDia(c);
    const inicio = minutos(c.hora);
    const fim = terminaAMeiaNoite(c) ? DIA : minutos(c.hora_fim);
    const parado = Math.abs(min) < PASSO / 2;

    if (gesto === 'mover') {
        const data = somarDias(c.data, andou);
        const total = diasEntre(c.data, ultimo) * DIA + fim - inicio;
        const varios = !noite && ultimo !== c.data;
        // Uma ausência de três noites muda de dia; a hora dela, só pela janela.
        if (parado || (noite && total > DIA)) return { ...c, data, data_fim: somarDias(c.data_fim, andou) };
        // Quem se repete todo dia não pode passar da meia-noite: viraria outra coisa.
        const novo = entre(encaixar(inicio + min), 0, varios ? Math.floor((DIA - 1 - (fim - inicio)) / PASSO) * PASSO : DIA - PASSO);
        if (varios) return { ...c, data, hora: comoHora(novo), data_fim: somarDias(c.data_fim, andou), hora_fim: comoHora(novo + fim - inicio) };
        return { ...c, data, hora: comoHora(novo), data_fim: somarDias(data, Math.floor((novo + total) / DIA)), hora_fim: comoHora((novo + total) % DIA) };
    }
    const ate = gesto === 'dias' ? somarDias(ultimo, Math.max(andou, -diasEntre(c.data, ultimo))) : ultimo;
    if (ate === ultimo && (gesto === 'dias' || parado)) return c;
    let novo = fim;
    if (gesto === 'horas') {
        novo = encaixar(fim + min);
        novo = noite ? entre(novo, PASSO, Math.min(inicio, DIA - PASSO)) : entre(novo, Math.min(inicio + PASSO, DIA), DIA);
    }
    if (novo === DIA && ate !== c.data) novo = DIA - 1;
    const total = diasEntre(c.data, ate) * DIA + novo - inicio;
    // Quem foi marcado pela duração continua assim enquanto ela couber num dia.
    const duracao_modo = c.duracao_modo && total <= DIA && total % PASSO === 0;
    return {
        ...c, data_fim: novo === DIA ? somarDias(ate, 1) : ate, hora_fim: comoHora(novo % DIA),
        duracao_modo, duracao_horas: duracao_modo ? total / 60 : null,
    };
}

const mesmoHorario = (a: Horario, b: Horario) => a.data === b.data && a.hora === b.hora && a.data_fim === b.data_fim && a.hora_fim === b.hora_fim;

/** O compromisso que está na mão, em qualquer das visões. */
class Puxao {
    c = $state.raw<Compromisso | null>(null);
    gesto = $state<Gesto>('mover');
    copiar = $state(false);
    #puxado = $state.raw<Compromisso | null>(null);

    /** Como ele fica se soltar agora. */
    previa = $derived(this.c && this.#puxado);
    copia = $derived(this.copiar && this.gesto === 'mover' && quadro.eu.agenda.incluir);
    /** Os dias que a prévia ocupa. */
    dias = $derived(new Set(this.previa ? dias(this.previa.data, ultimoDia(this.previa)) : []));

    /**
     * Começa pelo botão do mouse. `casas` são as células de dia dentro de `alvo`; com `horas`, a altura
     * delas é o dia inteiro. No toque não há arrasto: ali o dedo rola a página, e a janela faz o mesmo.
     */
    pegar(e: PointerEvent, c: Compromisso, dia: string, alvo: HTMLElement, casas: string, opcoes: { horas?: boolean; topo?: () => number } = {}) {
        if (e.pointerType !== 'mouse' || e.button !== 0 || e.ctrlKey || this.c || !agenda.mexe(c)) return;
        const gesto = ((e.target as Element).closest<HTMLElement>('[data-puxa]')?.dataset.puxa ?? 'mover') as Gesto;
        const [x0, y0] = [e.clientX, e.clientY];
        let [x, y] = [x0, y0];
        let quadroDeRolar = 0;
        let desistiu = false;

        // A célula mais perto do ponteiro: sair um pouco da grade não perde o que está na mão.
        const onde = () => {
            let perto = { dia, min: 0, longe: Infinity };
            for (const el of alvo.querySelectorAll<HTMLElement>(casas)) {
                const r = el.getBoundingClientRect();
                const longe = Math.hypot(Math.max(r.left - x, 0, x - r.right), Math.max(r.top - y, 0, y - r.bottom));
                if (longe < perto.longe) perto = { dia: (el.dataset.horas ?? el.dataset.dia)!, min: opcoes.horas ? ((y - r.top) / r.height) * DIA : 0, longe };
            }
            return perto;
        };
        const partida = onde();
        const seguir = () => {
            const agora = onde();
            this.#puxado = puxar(c, gesto, diasEntre(dia, agora.dia), agora.min - partida.min);
        };
        const rolar = () => {
            const r = alvo.getBoundingClientRect();
            const forca = (perto: number) => Math.ceil(entre(BEIRA - perto, 0, BEIRA) / 3);
            const topo = r.top + (opcoes.topo?.() ?? 0);
            const [dx, dy] = [forca(r.right - x) - forca(x - r.left), forca(r.bottom - y) - forca(y - topo)];
            const antes = [alvo.scrollLeft, alvo.scrollTop];
            if (gesto !== 'dias') alvo.scrollTop += dy;
            if (gesto !== 'horas') alvo.scrollLeft += dx;
            if (alvo.scrollLeft !== antes[0] || alvo.scrollTop !== antes[1]) seguir();
            quadroDeRolar = requestAnimationFrame(rolar);
        };
        const teclas = (ev: KeyboardEvent | PointerEvent) => (this.copiar = ev.altKey || ev.ctrlKey);
        const mover = (ev: PointerEvent) => {
            [x, y] = [ev.clientX, ev.clientY];
            if (desistiu) return;
            if (!this.c) {
                if (Math.hypot(x - x0, y - y0) < TREMOR) return;
                [this.c, this.gesto] = [c, gesto];
                document.documentElement.dataset.puxando = gesto;
                limparRecados();
                if (opcoes.horas) rolar();
            }
            teclas(ev);
            seguir();
        };
        const largar = () => {
            cancelAnimationFrame(quadroDeRolar);
            delete document.documentElement.dataset.puxando;
            [this.c, this.#puxado, this.copiar] = [null, null, false];
        };
        const acabar = () => {
            fim.abort();
            // O clique que o navegador manda ao soltar abriria a janela, ou marcaria um compromisso ali.
            const engolir = (ev: MouseEvent) => { ev.stopPropagation(); ev.preventDefault(); };
            if (this.c || desistiu) {
                addEventListener('click', engolir, { capture: true, once: true });
                setTimeout(() => removeEventListener('click', engolir, { capture: true }));
            }
        };
        const soltar = (ev: PointerEvent) => {
            if (this.c) teclas(ev);
            const [novo, copia] = [this.previa, this.copia];
            acabar();
            largar();
            if (novo && !desistiu && !mesmoHorario(novo, c)) agenda.gravarPuxado(c, novo, copia);
        };
        const tecla = (ev: KeyboardEvent) => {
            if (!this.c) return;
            if (ev.key === 'Escape') {
                // Só larga o que está na mão: o painel aberto atrás continua aberto.
                ev.stopPropagation();
                ev.preventDefault();
                desistiu = true;
                largar();
            } else {
                // No Windows, o Alt sozinho levaria o foco para o menu do navegador.
                if (ev.key === 'Alt') ev.preventDefault();
                teclas(ev);
            }
        };
        const fim = new AbortController();
        const { signal } = fim;
        addEventListener('pointermove', mover, { signal });
        addEventListener('pointerup', soltar, { signal });
        addEventListener('pointercancel', () => { fim.abort(); largar(); }, { signal });
        addEventListener('blur', () => { fim.abort(); largar(); }, { signal });
        addEventListener('keydown', tecla, { signal, capture: true });
        addEventListener('keyup', tecla, { signal, capture: true });
    }
}
export const puxao = new Puxao();
