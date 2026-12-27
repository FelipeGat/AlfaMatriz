<script lang="ts">
    import IconeDoSistema from './IconeDoSistema.svelte';
    import { focar, moldura } from './moldura.svelte';
    import { quadro } from './quadro.svelte';
    import { conversas } from './salas.svelte';
    import { duracao } from './texto';
    import type { AvisoDoSino } from './tipos';

    let sino = $derived(moldura.sino);
    let rodape = $derived(quadro.menu?.rodape);
    const quando = (em: number) => (quadro.agora - em < 60 ? 'agora' : `há ${duracao(quadro.agora - em)}`);
    const endereco = (a: AvisoDoSino) => (a.caminho ? quadro.casa + a.caminho : a.dia ? `agenda?em=${a.dia}` : a.tarefa ? `./?tarefa=${a.tarefa}` : a.espera ? './?esperando=1' : './');

    function clicar(e: MouseEvent, a: AvisoDoSino) {
        // Com Ctrl ou ⌘ a pessoa quer outra aba: o navegador cuida.
        if (a.caminho || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        moldura.resolver(a);
    }
    const miudo = 'font-mono text-[11px] caixa-frase tracking-caps text-ink-faint hover:text-brand transition';
    const quadrado = 'shrink-0 h-6 w-6 max-md:h-11 max-md:w-11 flex items-center justify-center text-ink-faint hover:text-ink transition';
</script>

<button type="button" tabindex="-1" aria-hidden="true" onclick={() => (moldura.painel = false)} class="fixed inset-0 z-[46] cursor-default"></button>
<section {@attach focar} tabindex="-1" aria-label="Notificações"
         class="fixed bottom-3 z-50 w-[352px] max-w-[calc(100vw-24px)] left-3 lg:left-[calc(theme(spacing.sidebar)+12px)] rail:lg:left-[calc(theme(spacing.rail)+12px)] max-md:bottom-[calc(84px+env(safe-area-inset-bottom))]
                rounded-panel border border-line bg-panel shadow-xl overflow-hidden outline-none flex flex-col">
    <header class="min-h-[38px] shrink-0 flex items-center gap-2 px-4 border-b border-line bg-head">
        <h2 class="font-display text-[13.5px] font-semibold text-ink">Notificações</h2>
        <div class="ml-auto flex items-center gap-2">
            {#if sino.nao_lidos}<button type="button" onclick={() => moldura.lidos()} class="{miudo} max-md:min-h-11">Marcar lidas</button>{/if}
            <button type="button" onclick={() => conversas.trocarSom()} aria-pressed={conversas.som} aria-label="Som dos avisos" title={conversas.som ? 'Desligar o som dos avisos' : 'Ligar o som dos avisos'} class="{quadrado} rounded-badge">
                <span class="h-3.5 w-3.5"><IconeDoSistema nome={conversas.som ? 'speaker-wave' : 'speaker-x-mark'} /></span></button>
        </div>
    </header>
    <ul class="min-h-0 flex-1 max-h-[min(420px,60vh)] overflow-y-auto overscroll-contain">
        {#each sino.avisos as a (a.id)}
            <li data-aviso={a.id} class="flex items-start pr-4 border-b border-rule last:border-b-0 border-l-2 transition hover:bg-chip {a.lido ? 'border-l-transparent' : 'bg-chip'}" style={a.lido ? undefined : `border-left-color: rgb(var(--${a.tom}))`}>
                <a href={endereco(a)} onclick={(e) => clicar(e, a)} class="min-w-0 flex-1 flex items-start gap-2.5 pl-4 pr-2.5 py-2.5">
                    <span class="shrink-0 mt-px h-6 w-6 rounded-tile flex items-center justify-center" style="background: rgb(var(--{a.tom}) / var(--tint-alpha)); color: rgb(var(--{a.tom}))"><span class="h-[13px] w-[13px]"><IconeDoSistema nome={a.icone} peso={1.8} /></span></span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-[12.5px] leading-snug text-ink" title={a.titulo}>{a.titulo}</span>
                        <span class="block truncate font-mono text-[11px] caixa-frase tracking-caps text-ink-faint">{a.meta ? `${a.meta} · ` : ''}{a.em ? quando(a.em) : ''}</span>
                    </span>
                </a>
                {#if !a.lido}<button type="button" onclick={() => moldura.lido(a.id)} title="Marcar como lida" aria-label="Marcar como lida: {a.titulo}" class="{quadrado} mt-[11px] max-md:mt-0 rounded-tile hover:bg-panel"><span class="h-[13px] w-[13px]"><IconeDoSistema nome="check" peso={1.8} /></span></button>{/if}
            </li>
        {:else}<li class="px-4 py-6 text-center text-[12.5px] text-ink-faint">Nada de novo por aqui.</li>{/each}
    </ul>
    {#if rodape}
        <footer class="min-h-[38px] shrink-0 flex items-center px-4 border-t border-line bg-head">
            <a href={quadro.casa + rodape.caminho} class="{miudo} max-md:py-3.5">{rodape.rotulo}{rodape.conta && sino.nao_lidos ? ` · ${sino.nao_lidos}` : ''}</a>
        </footer>
    {/if}
</section>
