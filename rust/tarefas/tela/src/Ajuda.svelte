<script lang="ts">
    import Icone, { type Desenho } from './Icone.svelte';
    import Modal from './Modal.svelte';
    import { quadro } from './quadro.svelte';
    import { ui } from './ui.svelte';

    const fechar = () => (ui.ajuda = null);
    let atalhos = $derived([
        ['↑ ↓', 'Anda pelos cards da coluna'],
        ['← →', 'Troca de coluna'],
        ...(quadro.eu.editar ? [['⇧ ← →', 'Move a tarefa de etapa'], ['B', 'Bloqueia ou destrava'], ['M', 'Abre o menu de mover']] : []),
        ['Enter', 'Abre a tarefa'],
        ...(quadro.eu.incluir ? [['C', 'Criação rápida'], ['N', 'Nova tarefa (formulário)']] : []),
        ['/', 'Busca'],
        ['Esc', 'Fecha o que estiver aberto'],
        ['?', 'Mostra esta lista'],
    ] as [string, string][]);
    const NOTAS: Record<string, string> = {
        aberta: 'fila de triagem',
        backlog: 'priorizado, sem ninguém tocando',
        em_desenvolvimento: 'a bancada de quem executa',
        concluida: 'no ar e conferido; a versão diz desde quando',
    };
    const MARCAS: [Desenho, string, string][] = [
        ['voltou', 'warn', 'Reprovar num portão devolve a tarefa para Em andamento, com o motivo. A tarja no card diz de onde ela voltou.'],
        ['cadeado', 'warn', 'Bloqueada é marca, não coluna: a tarefa fica na etapa em que está e sai da conta do limite.'],
        ['duvida', 'brand-text', 'Perguntar passa a bola sem mover o card. Na 3ª rodada o quadro acende o alerta de conversa empacada.'],
        ['seta', 'ink-mute', 'A tarefa operacional não tem PR nem staging: de Em andamento ela vai direto para Concluída.'],
        ['fechar', 'ink-mute', 'Cancelar encerra de qualquer etapa, sempre com o motivo. As encerradas vivem na aba Histórico.'],
    ];
</script>

<Modal {fechar} rotulo={ui.ajuda === 'fluxo' ? 'Como a esteira funciona' : 'Atalhos do quadro'} largura={440}>
    <div class="overflow-y-auto p-4">
        <div class="flex items-center gap-2">
            <h2 class="flex-1 font-display text-[14.5px] font-semibold">{ui.ajuda === 'fluxo' ? 'Como a esteira funciona' : 'Atalhos do quadro'}</h2>
            <button type="button" onclick={fechar} aria-label="Fechar" class="h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink"><span class="h-4 w-4"><Icone nome="fechar" /></span></button>
        </div>
        {#if ui.ajuda === 'fluxo'}
            <ol class="mt-3">
                {#each quadro.todas.filter((e) => e.chave !== 'cancelada') as e, i (e.chave)}
                    {#if i}<li class="ml-[3px] h-2.5 border-l border-line" aria-hidden="true"></li>{/if}
                    <li class="flex items-baseline gap-2"><span class="h-[7px] w-[7px] shrink-0 rounded-full" style="background: rgb(var(--{e.cor}))"></span>
                        <span class="shrink-0 text-[12.5px] font-semibold">{e.rotulo}</span><span class="min-w-0 text-[12px] text-ink-mute">{NOTAS[e.chave] ?? e.portao}</span></li>
                {/each}
            </ol>
            <ul class="mt-3 pt-3 border-t border-line space-y-2">
                {#each MARCAS as [icone, cor, frase] (icone)}
                    <li class="flex items-start gap-2.5 text-[12.5px] leading-[1.45] text-ink-dim"><span class="mt-0.5 h-3.5 w-3.5 shrink-0" style="color: rgb(var(--{cor}))"><Icone nome={icone} /></span>{frase}</li>
                {/each}
            </ul>
        {:else}
            <dl class="mt-3 space-y-1.5">
                {#each atalhos as [tecla, oQue] (tecla)}<div class="flex items-center gap-3"><dt class="shrink-0 w-[72px] font-mono text-[12px] text-ink-dim">{tecla}</dt><dd class="text-[12.5px] text-ink-dim">{oQue}</dd></div>{/each}
            </dl>
        {/if}
    </div>
</Modal>
