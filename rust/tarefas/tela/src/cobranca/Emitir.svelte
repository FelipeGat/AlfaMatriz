<script lang="ts">
    import Janela from '../carteira/Janela.svelte';
    import { somarDias } from '../dias';
    import { reais } from '../funil/formato';
    import { avisar, limparRecados } from '../recados.svelte';
    import { diaInteiro } from '../texto';
    import { cobrancas } from './estado.svelte';
    import type { Cobranca, Revenda } from './tipos';

    let { r, c }: { r: Revenda; c: Cobranca } = $props();
    limparRecados();
    // O que se confirma é o que estava na tela ao abrir, mesmo que a lista mude por trás.
    // svelte-ignore state_referenced_locally
    const [cobranca, outroDia, eraBoleto] = [c, c.emitir === 'com_outro_dia', !!c.boleto];
    const padrao = somarDias(cobrancas.hoje, 7);
    let dia = $state(padrao);
    let indo = $state(false);
    let erro = $state('');
    const fechar = () => (cobrancas.emitindo = null);
    async function salvar() {
        indo = true;
        const x = await cobrancas.emitir(cobranca.id, outroDia ? dia : cobranca.vencimento, cobranca.valor);
        indo = false;
        erro = x.erro;
        if (!erro) { fechar(); avisar(x.aviso); }
    }
    const uid = $props.id();
</script>

<Janela titulo={eraBoleto ? 'Emitir outro boleto' : 'Emitir boleto'} mexido={dia !== padrao} {indo} {erro} largura={460} verbo={['Emitir boleto', 'Emitindo…']} {fechar} {salvar}>
    <p class="font-display tabular text-[26px] font-semibold leading-none tracking-[-0.02em] [overflow-wrap:anywhere]">{reais(cobranca.valor)}</p>
    <p class="mt-2 text-[13.5px] leading-[1.45] text-ink-dim [overflow-wrap:anywhere]">{cobranca.descricao}, em nome de <strong class="font-semibold text-ink">{r.nome}</strong></p>
    {#if outroDia}
        <div class="mt-4 max-w-[220px]"><label for="{uid}-dia" class="mb-[5px] block text-[12px] font-medium text-ink-dim">Novo vencimento</label>
            <input id="{uid}-dia" type="date" bind:value={dia} required min={somarDias(cobrancas.hoje, 1)} max={somarDias(cobrancas.hoje, 28)} class="block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px]"></div>
        <p class="mt-3 text-[12.5px] leading-[1.45] text-ink-mute">O vencimento era {diaInteiro(cobranca.vencimento)}. A cobrança passa a vencer no dia novo, pelo mesmo valor.{eraBoleto ? ' Antes de emitir, confiro no Mercado Pago se o boleto antigo não foi pago.' : ''}</p>
    {:else}<p class="mt-3 text-[13px] text-ink-dim">Vence em {diaInteiro(cobranca.vencimento)}.</p>{/if}
    <p class="mt-2 text-[12.5px] leading-[1.45] text-ink-mute">O boleto sai no Mercado Pago na hora. Depois, abra ou copie o número aqui para mandar à revenda.</p>
</Janela>
