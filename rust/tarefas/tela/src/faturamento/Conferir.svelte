<script lang="ts">
    import { reais } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Modal from '../Modal.svelte';
    import { diaEMes, diaInteiro, plural } from '../texto';
    import { faturamento, fimDoMes, mesFalado } from './estado.svelte';

    let indo = $state(false);
    let erro = $state('');
    let quais = $derived(faturamento.escolhidas);
    let mes = $derived(faturamento.dados!.competencia);
    const nomes = (l: { nome: string }[]) => new Intl.ListFormat('pt-BR').format(l.map((r) => r.nome));
    /** O que a pessoa precisa saber antes, e que não está na lista. */
    let avisos = $derived.by(() => {
        const l: string[] = [];
        if (faturamento.momento === 'atual') l.push(`Cliente que entrar até ${diaEMes(fimDoMes(mes))} não entra nestas cobranças.`);
        if (faturamento.momento === 'futuro') l.push('Este mês ainda não começou. Cliente que entrar ou sair até lá não muda estas cobranças.');
        const vencidas = quais.filter((r) => r.vencimento < faturamento.hoje);
        if (vencidas.length) l.push(`${vencidas.length === quais.length ? 'Todas já nascem vencidas' : `Já nascem vencidas: ${nomes(vencidas)}`}. Ajuste o vencimento em Receitas.`);
        const boletos = quais.filter((r) => r.por_cliente && r.vencimento > faturamento.hoje);
        if (boletos.length) l.push(`O boleto de ${nomes(boletos)} sai sozinho depois, às 8h da manhã.`);
        return l;
    });
    const fechar = () => { if (!indo) faturamento.conferindo = false; };
    async function gerar() {
        if (indo) return;
        indo = true;
        erro = await faturamento.gerar(quais);
        indo = false;
        if (!erro) faturamento.conferindo = false;
    }
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

<Modal {fechar} rotulo="Conferir e gerar" largura={540}>
    <header class="shrink-0 flex items-center gap-2 px-4 py-3 border-b border-line">
        <h2 class="min-w-0 flex-1 truncate font-display text-[15px] font-semibold">Cobrar {mesFalado(mes)}</h2>
        <button type="button" onclick={fechar} aria-label="Fechar" class="shrink-0 h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink"><span class="h-4 w-4"><Icone nome="fechar" /></span></button>
    </header>
    <div data-conferencia class="min-h-0 overflow-y-auto overscroll-contain px-4 py-4 flex flex-col gap-3.5 [&>*]:shrink-0">
        {#if quais.length}
            {#if avisos.length}<ul class="flex flex-col gap-1.5 text-[13px] leading-[1.45] text-ink-dim">{#each avisos as a (a)}<li class="[overflow-wrap:anywhere]">{a}</li>{/each}</ul>{/if}
            <ul class="overflow-hidden rounded-lg border border-line bg-subtle divide-y divide-[color:var(--rule)] text-[13.5px]">
                {#each quais as r (r.id)}
                    <li class="flex items-start gap-3 px-3.5 py-2.5"><div class="min-w-0 flex-1"><p class="font-medium [overflow-wrap:anywhere]">{r.nome}</p><p class="mt-0.5 text-[12.5px] text-ink-mute">Vence em {diaInteiro(r.vencimento)}</p></div><span class="tabular font-medium">{reais(r.total)}</span></li>
                {/each}
            </ul>
        {:else}<p class="text-[13.5px] text-ink-dim">Não há mais nada a gerar: as cobranças destas revendas já saíram.</p>{/if}
    </div>
    {#if erro}<p role="alert" class="shrink-0 flex items-start gap-2.5 px-4 py-3 border-t border-line bg-crit-tint text-[13px] leading-[1.45]"><span class="mt-0.5 h-4 w-4 shrink-0 text-crit"><Icone nome="alerta" /></span><span class="min-w-0 [overflow-wrap:anywhere]">{erro}</span></p>{/if}
    <footer class="shrink-0 flex max-md:flex-wrap items-center justify-end gap-2.5 px-4 py-3 border-t border-line bg-head max-md:pb-[calc(12px+env(safe-area-inset-bottom))]">
        {#if quais.length}<p class="mr-auto min-w-0 text-[12.5px] text-ink-mute max-md:w-full max-md:flex max-md:items-baseline max-md:justify-between">Total <span class="md:block tabular font-display text-[16px] font-semibold text-ink">{reais(faturamento.aGerar)}</span></p>{/if}
        <button type="button" onclick={fechar} disabled={indo} class="{botao} max-md:flex-1 border border-btn-line text-ink-dim hover:text-ink">{quais.length ? 'Cancelar' : 'Fechar'}</button>
        {#if quais.length}<button type="button" onclick={gerar} disabled={indo} class="{botao} max-md:flex-1 bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{indo ? 'Gerando…' : `Gerar ${plural(quais.length, 'cobrança', 'cobranças')}`}</button>{/if}
    </footer>
</Modal>
