import { pedir } from './api';
import { quadro } from './quadro.svelte';
import type { NaLista, Previa, T3, Tarefa } from './tipos';

/** As conversas da pessoa, para o botão do canto e o som. */
class Conversas {
    lista = $state.raw<NaLista[]>([]);
    /** A última mensagem de cada tarefa que a pessoa pode ler. */
    previas = $state.raw<Record<number, Previa>>({});
    /** As conversas do T3; nulo para quem não as vê. */
    t3 = $state.raw<T3 | null>(null);
    novas = $derived(new Map(this.lista.map((c) => [c.tarefa, c.novas])));
    som = $state(true);
    /** A conversa na tela agora: ela não toca, porque a pessoa já está vendo. */
    aberta: number | null = null;
    total = $derived(this.lista.reduce((n, c) => n + c.novas, 0));
    #vistas: Map<number, number> | null = null;
    #audio: AudioContext | undefined;
    #tocou = 0;

    async bater() {
        if (quadro.demo) return;
        try {
            const { conversas, previas, t3, som } = await pedir<{ conversas: NaLista[]; previas: Record<number, Previa>; t3?: T3; som: boolean }>('GET', 'api/conversas');
            this.som = som;
            // A primeira leitura só aprende o que já existe: não é aviso.
            const chegou = this.#vistas && conversas.some((c) => c.tarefa !== this.aberta && c.novas > (this.#vistas!.get(c.tarefa) ?? 0));
            this.#vistas = new Map(conversas.map((c) => [c.tarefa, c.novas]));
            this.lista = conversas;
            this.previas = previas;
            this.t3 = t3 ?? null;
            if (chegou && som) this.tocar();
        } catch {
            // Sem rede, fica o que já estava; a próxima batida tenta de novo.
        }
    }

    /** O botão do T3 desta tarefa: volta à conversa dela ou abre uma nova já com o pedido escrito, que só anda quando a pessoa enviar. */
    noT3(t: Tarefa, link = this.t3?.links[t.id]): { href: string; texto: string; dica: string } | null {
        if (!this.t3) return null;
        if (link) return { href: link, texto: 'Abrir no T3', dica: 'Voltar à conversa desta tarefa no T3' };
        if (t.arquivada || t.etapa === 'concluida' || t.etapa === 'cancelada') return null;
        const pedido = new URLSearchParams({
            prompt: this.t3.ensaio
                ? `TESTE do botão no staging: não faça nada nesta conversa. (Tarefa T-${t.id} do quadro de staging.)`
                : `Dá andamento na tarefa T-${t.id} do quadro. Antes de começar, ligue esta conversa à tarefa: grave o link dela com editar_tarefa, campo conversa_t3.`,
        });
        const repo = t.sistema && this.t3.repositorios[t.sistema];
        if (repo) pedido.set('repo', repo);
        return { href: `https://app.t3.codes/new?${pedido}`, texto: 'Começar no T3', dica: 'Abre uma conversa nova no T3 com o pedido já escrito. Você confere e envia.' };
    }

    async trocarSom() {
        this.som = !this.som;
        await pedir('POST', 'api/som', { ligado: this.som }).catch(() => (this.som = !this.som));
    }

    /** O navegador só deixa tocar depois que a pessoa mexeu na página. */
    acordar() {
        try {
            this.#audio ??= new AudioContext();
            if (this.#audio.state === 'suspended') this.#audio.resume();
        } catch { /* Sem áudio, o número no botão continua avisando. */ }
    }

    /** A mesma mensagem avisa no sino e na conversa: vale um toque só. */
    tocar() {
        const a = this.#audio;
        if (a?.state !== 'running' || Date.now() - this.#tocou < 3000) return;
        this.#tocou = Date.now();
        for (const [nota, quando] of [[523, 0], [659, 0.14]] as const) {
            const som = a.createOscillator();
            const volume = a.createGain();
            const t = a.currentTime + quando;
            som.frequency.value = nota;
            // Entrada lenta e cauda longa: o timbre macio que o time escolheu.
            volume.gain.setValueAtTime(0.0001, t);
            volume.gain.exponentialRampToValueAtTime(0.2, t + 0.03);
            volume.gain.exponentialRampToValueAtTime(0.0001, t + 0.45);
            som.connect(volume).connect(a.destination);
            som.start(t);
            som.stop(t + 0.46);
        }
    }
}

/** O que ficou escrito e não foi enviado, por tarefa: fechar a janela não apaga. */
export const rascunhos = new Map<number, string>();

export const conversas = new Conversas();
