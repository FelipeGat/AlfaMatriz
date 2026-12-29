<script lang="ts">
    import Secao from '../carteira/Secao.svelte';
    import { quadro } from '../quadro.svelte';
    import { diaInteiro } from '../texto';
    import type { ComHistorico, Evento } from './tipos';

    /** "Quem mexeu", para quem vê a Auditoria. `criou`: "lançou esta receita". */
    let { f, busca, criou }: { f: ComHistorico; busca: string; criou: string } = $props();
    let verbos = $derived<Record<string, string>>({ criou, alterou: 'mudou', excluiu: 'removeu', baixou: 'baixou o arquivo' });
    const feito = (e: Evento) => (e.arquivo ? `${verbos.baixou} ${e.arquivo}` : verbos[e.acao] ?? e.acao);
</script>

{#if f.historico}
    <Secao titulo="Quem mexeu">
        {#if f.historico.length}
            <ol class="ml-[5px] flex flex-col gap-4 border-l border-line">
                {#each f.historico as e, i (i)}
                    <li class="relative pl-4"><span aria-hidden="true" class="absolute -left-[5px] top-[5px] h-[9px] w-[9px] rounded-full" style="background: rgb(var(--{e.acao === 'criou' ? 'good' : 'ink-mute'}))"></span>
                        <p class="text-[13px] leading-[1.45] [overflow-wrap:anywhere]"><span class="font-medium">{e.por}</span> {feito(e)} <span class="whitespace-nowrap text-[12.5px] text-ink-mute tabular">{diaInteiro(e.em)} às {e.em.slice(11, 16)}</span></p>
                        {#if e.acao === 'alterou' && e.mudou.length}
                            <dl class="mt-1 grid gap-x-3 gap-y-0.5 text-[12.5px]" style="grid-template-columns: minmax(96px, auto) 1fr">
                                {#each e.mudou as m, k (k)}<dt class="text-ink-mute">{m.campo}</dt><dd class="min-w-0 [overflow-wrap:anywhere]"><span class="text-ink-mute line-through">{m.de ?? 'vazio'}</span> <span aria-hidden="true" class="text-ink-faint">→</span> {m.para ?? 'vazio'}</dd>{/each}
                            </dl>
                        {/if}</li>
                {/each}
            </ol>
            {#if f.mais_historico}<a href="{quadro.casa}/auditoria?busca={encodeURIComponent(busca)}" class="mt-3 inline-block text-[13px] font-medium text-brand-text underline-offset-4 hover:underline">Ver tudo na Auditoria</a>{/if}
        {:else}<p class="text-[13px] text-ink-mute">Nada registrado ainda.</p>{/if}
    </Secao>
{/if}
