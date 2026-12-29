<script lang="ts">
    import { quandoVence } from '../financeiro/lancamentos.svelte';
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import { avisar } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { dataEHora, diaInteiro } from '../texto';
    import { boletoDe, cobrancas, motivoDe, vivo } from './estado.svelte';
    import type { Cobranca, Revenda } from './tipos';

    let { r }: { r: Revenda } = $props();
    let eu = $derived(quadro.eu.boletos);
    async function copiar(linha: string) {
        try {
            await navigator.clipboard.writeText(linha);
            avisar('Número do boleto copiado.');
        } catch { avisar('Não consegui copiar. Abra o boleto e copie de lá.', true); }
    }
    /** Ainda pode ser pago, mesmo com a cobrança já recebida à mão ou cancelada. */
    const solto = (c: Cobranca) => c.status !== 'pendente' && !!boletoDe(c)?.vivo;
    const atrasada = (c: Cobranca) => c.status === 'pendente' && c.vencimento < cobrancas.hoje;
    const botao = 'h-8 max-md:h-11 px-2.5 rounded-control border border-btn-line text-[12.5px] font-semibold whitespace-nowrap text-ink-dim transition inline-flex items-center justify-center gap-1.5 hover:border-brand hover:text-brand disabled:opacity-60';
</script>

<section aria-label="Cobranças" class="min-w-0 overflow-hidden rounded-panel border border-line bg-subtle">
    <h2 class="px-4 py-3 text-[14px] font-semibold">Cobranças</h2>
    <div class="border-t border-line">
        <Tabela nome="Cobranças de {r.nome}" min={860} fixa tem={r.cobrancas.length > 0} vazio="Nenhuma cobrança ainda. A primeira sai no fechamento do mês."
                colunas={[{ nome: 'Cobrança', largura: '20%' }, { nome: 'Vencimento', largura: '14%' }, { n: 'Valor', largura: '13%' }, { nome: 'Boleto', largura: '25%' }, { nome: 'O que fazer', largura: '28%' }]}>
            {#each r.cobrancas as c (c.id)}
                {const b = $derived(boletoDe(c))}
                <tr data-cobranca={c.id}>
                    <td class="[overflow-wrap:anywhere]">{#if quadro.eu.receitas.ler}<button type="button" onclick={() => cobrancas.verReceita(c.id)} class="nome text-left underline-offset-4 hover:text-brand-text hover:underline">{c.descricao}</button>{:else}<span class="nome">{c.descricao}</span>{/if}</td>
                    <td class="tabular">{diaInteiro(c.vencimento)}{#if c.status === 'pendente'}<p class="sub {atrasada(c) ? '!text-crit' : ''}">{atrasada(c) ? 'venceu ' : ''}{quandoVence(c.vencimento, cobrancas.hoje)}</p>{/if}</td>
                    <td class="n font-medium {c.status === 'cancelado' ? 'text-ink-mute line-through' : ''}">{reais(c.status === 'pago' ? c.valor_pago ?? c.valor : c.valor)}</td>
                    <td class="[overflow-wrap:anywhere]">
                        {#if c.status === 'pago'}<Selo cor="good">Paga</Selo><p class="sub whitespace-normal">{c.pago_em ? `em ${diaInteiro(c.pago_em)}` : ''}{b ? '' : ', sem boleto'}</p>
                        {:else if c.status === 'cancelado'}<Selo>Cancelada</Selo>
                        {:else if b}<Selo cor={b.cor}>{b.nome}</Selo><p class="sub whitespace-normal">{[motivoDe(c), c.boleto?.conferido_em && `conferido em ${dataEHora(c.boleto.conferido_em)}`].filter(Boolean).join(' · ')}</p>
                        {:else}<Selo cor={r.por_cliente ? 'warn' : null}>Sem boleto</Selo>{/if}
                        {#if solto(c)}<p class="mt-1 text-[12px] leading-[1.4] text-warn whitespace-normal">O boleto ainda pode ser pago.</p>{/if}
                        {#if c.erro && c.status === 'pendente'}<p class="mt-1 text-[12px] leading-[1.4] text-crit whitespace-normal">{c.erro}</p>{/if}
                    </td>
                    <td>
                        {#if c.impedimento && r.por_cliente}<p class="text-[12.5px] leading-[1.4] text-ink-dim whitespace-normal [overflow-wrap:anywhere]">{c.impedimento}</p>{/if}
                        <div class="flex flex-wrap gap-1.5 max-md:justify-end">
                            {#if c.emitir && eu.emitir}<button type="button" onclick={() => (cobrancas.emitindo = c.id)} class={botao}>{c.boleto ? 'Emitir outro boleto' : 'Emitir boleto'}</button>{/if}
                            {#if vivo(c)}
                                {#if c.boleto?.url}<a href={c.boleto.url} target="_blank" rel="noreferrer" class={botao}>Abrir<span class="h-3.5 w-3.5"><Icone nome="abrir-fora" /></span></a>{/if}
                                {#if c.boleto?.linha}<button type="button" onclick={() => copiar(c.boleto!.linha!)} class={botao}>Copiar número</button>{/if}
                            {/if}
                            {#if c.boleto && (solto(c) || (c.status === 'pendente' && !(c.emitir && eu.emitir))) && eu.editar}<button type="button" onclick={() => cobrancas.conferir(c.id)} disabled={cobrancas.conferindo !== null} title="Perguntar ao Mercado Pago agora se foi pago" class={botao}>{cobrancas.conferindo === c.id ? 'Conferindo…' : 'Conferir'}</button>{/if}
                        </div>
                    </td>
                </tr>
            {/each}
        </Tabela>
    </div>
</section>
