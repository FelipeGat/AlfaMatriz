<script lang="ts">
    import Secao from '../carteira/Secao.svelte';
    import { quadro } from '../quadro.svelte';
    import { frase } from '../recados.svelte';
    import { diaInteiro } from '../texto';
    import { produtos } from './estado.svelte';
    import type { Evento, Historico, Produto } from './tipos';

    let { p }: { p: Produto } = $props();
    let h = $state.raw<Historico | null>(null);
    let erro = $state('');
    // Relê quando o cadastro muda, por mim ou por outra pessoa.
    $effect(() => {
        void produtos.dados;
        const em = new AbortController();
        produtos.historico(p.id, em.signal).then((v) => { h = v; erro = ''; }, (e) => { if (!em.signal.aborted) erro = frase(e); });
        return () => em.abort();
    });
    const VERBOS: Record<string, string> = { criou: 'cadastrou', alterou: 'mudou', excluiu: 'removeu' };
    const feito = (e: Evento) => `${VERBOS[e.acao] ?? e.acao} ${e.preco ? `o preço ${e.preco}` : e.acao === 'criou' ? 'este sistema' : 'o cadastro'}`;
    const cor = (acao: string) => ({ criou: 'good', excluiu: 'crit' })[acao] ?? 'ink-mute';
</script>

<Secao titulo="Quem mexeu">
    {#if h?.eventos.length}
        <ol class="ml-[5px] flex flex-col gap-4 border-l border-line">
            {#each h.eventos as e, i (i)}
                <li class="relative pl-4">
                    <span aria-hidden="true" class="absolute -left-[5px] top-[5px] h-[9px] w-[9px] rounded-full" style="background: rgb(var(--{cor(e.acao)}))"></span>
                    <p class="text-[13px] leading-[1.45] [overflow-wrap:anywhere]"><span class="font-medium">{e.por}</span> {feito(e)} <span class="whitespace-nowrap text-[12.5px] text-ink-mute tabular">{diaInteiro(e.em)} às {e.em.slice(11, 16)}</span></p>
                    {#if e.mudou.length}
                        <dl class="mt-1 grid gap-x-3 gap-y-0.5 text-[12.5px]" style="grid-template-columns: minmax(96px, auto) 1fr">
                            {#each e.mudou as m, k (k)}
                                <dt class="text-ink-mute">{m.campo}</dt>
                                <dd class="min-w-0 [overflow-wrap:anywhere]">{#if e.acao === 'alterou'}<span class="text-ink-mute line-through">{m.de ?? 'vazio'}</span> <span aria-hidden="true" class="text-ink-faint">→</span> {m.para ?? 'vazio'}{:else}{m.para ?? m.de}{/if}</dd>
                            {/each}
                        </dl>
                    {/if}
                </li>
            {/each}
        </ol>
        {#if h.mais}<a href="{quadro.casa}/auditoria?busca={encodeURIComponent(p.nome)}" class="mt-3 inline-block text-[13px] font-medium text-brand-text hover:underline">Ver tudo na Auditoria</a>{/if}
    {:else}<p class="text-[13px] text-ink-mute">{erro ? `Não consegui ler: ${erro}` : h ? 'Nada registrado sobre este cadastro ainda.' : 'Carregando…'}</p>{/if}
</Secao>
