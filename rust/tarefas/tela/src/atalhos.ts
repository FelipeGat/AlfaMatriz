import { tick } from 'svelte';
import { movimento } from './movimento.svelte';
import { quadro } from './quadro.svelte';
import { destinos } from './regras';
import type { Etapa } from './tipos';
import { ui } from './ui.svelte';

/** Os cards que estão na tela, na ordem em que aparecem. */
const cards = (etapa: Etapa) => [...document.querySelectorAll<HTMLElement>(`[data-quadro] section[data-status="${etapa}"] article[data-tarefa]`)];

async function selecionar(el: HTMLElement | undefined) {
    if (!el) return;
    ui.selecionado = Number(el.dataset.tarefa);
    await tick();
    el.scrollIntoView({ block: 'nearest', inline: 'nearest' });
}
const escolhida = () => (ui.selecionado === null
    ? undefined
    : ui.aba === 'arquivadas' ? quadro.arquivadas?.find((t) => t.id === ui.selecionado) : quadro.tarefas.get(ui.selecionado));

function subirOuDescer(passo: number) {
    const lista = cards(escolhida()?.etapa ?? quadro.etapas[0]!.chave);
    const atual = lista.findIndex((c) => Number(c.dataset.tarefa) === ui.selecionado);
    selecionar(lista[Math.max(0, Math.min(lista.length - 1, atual + passo))]);
}
async function trocarDeColuna(passo: number) {
    const etapas = quadro.etapas.map((e) => e.chave);
    const de = etapas.indexOf(escolhida()?.etapa ?? etapas[0]!);
    for (let i = de + passo; i >= 0 && i < etapas.length; i += passo) {
        const lista = cards(etapas[i]!);
        if (lista.length) {
            ui.etapaNoCelular = etapas[i]!;
            await tick();
            return selecionar(lista[0]);
        }
    }
}
function moverUmaEtapa(passo: number) {
    const t = escolhida();
    if (!t) return;
    const etapas = quadro.etapas.map((e) => e.chave);
    const para = etapas[etapas.indexOf(t.etapa) + passo];
    if (para && destinos(t).includes(para)) movimento.pedir(t, para);
}

/** Só com o quadro à vista e nenhuma janela aberta. Devolve se a tecla era de um atalho. */
export function atalho(e: KeyboardEvent): boolean {
    const t = escolhida();
    const { editar, incluir } = quadro.eu;
    const acoes: Record<string, false | (() => unknown)> = {
        '?': () => (ui.ajuda = 'atalhos'),
        ArrowUp: () => subirOuDescer(-1),
        ArrowDown: () => subirOuDescer(1),
        ArrowLeft: () => (e.shiftKey && editar ? moverUmaEtapa(-1) : trocarDeColuna(-1)),
        ArrowRight: () => (e.shiftKey && editar ? moverUmaEtapa(1) : trocarDeColuna(1)),
        Enter: !!t && (() => ui.abrir(t.id)),
        n: incluir && (() => (ui.nova = {})),
        c: incluir && (() => document.querySelector<HTMLElement>('[data-criacao-rapida]')?.focus()),
        m: editar && !!t && !t.arquivada && (() => (ui.menu = ui.menu === t.id ? null : t.id)),
        b: editar && !!t && !t.arquivada && (() => (t.bloqueio ? movimento.destravar(t.id) : movimento.pedir(t, 'bloqueio'))),
    };
    const acao = acoes[e.key] ?? acoes[e.key.toLowerCase()];
    if (!acao) return false;
    acao();
    return true;
}
