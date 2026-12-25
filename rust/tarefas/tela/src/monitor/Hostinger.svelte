<script lang="ts">
    import { dataEHora, plural } from '../texto';
    import { instante } from './formato';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';
    import type { Hostinger, Num, Retrato } from './tipos';

    let { retrato }: { retrato: Retrato<Hostinger> } = $props();
    let d = $derived(retrato.dados);
    const dias = (v: Num) => (typeof v === 'number' ? Math.trunc(v) : null);
    // O que vence primeiro vem primeiro.
    let itens = $derived([
        ...(d?.assinaturas ?? []).map((a) => ({ ...a, tipo: 'VPS / plano', dias: dias(a.dias) })),
        ...(d?.dominios ?? []).map((a) => ({ ...a, tipo: 'Domínio', dias: dias(a.dias) })),
    ].sort((a, b) => (a.dias ?? Infinity) - (b.dias ?? Infinity) || 0));
    let problema = $derived(d?.erro_integracao || d?.erro_vencimentos || (retrato.velho || !d ? retrato.erro ?? 'sem dados' : ''));
    const prazo = (n: number | null) => (n === null ? '—' : n < 0 ? `venceu há ${-n} d` : n === 0 ? 'vence hoje' : `em ${plural(n, 'dia', 'dias')}`);
</script>

<Painel titulo="Hostinger" solto sub={plural(itens.length, 'assinatura', 'assinaturas e domínios')}>
    {#snippet ao_lado()}{#if problema}<span class="text-[12px] text-warn">{problema}</span>{/if}{/snippet}
    <Tabela nome="Hostinger" min={760} colunas={['Nome', 'Tipo', 'Plano', 'Vence', 'Renovação automática']} tem={itens.length > 0}
            vazio={d?.configurada === false ? 'A integração com a Hostinger não está configurada no monitor.' : 'Nenhuma assinatura.'}>
        {#each itens as a, i (i)}
            {const vence = $derived(instante(a.vence_em))}
            <tr class="meio">
                <td><p class="nome">{a.nome ?? '—'}</p></td>
                <td>{a.tipo}</td>
                <td>{a.plano ?? '—'}</td>
                <td class="whitespace-nowrap"><span><Situacao ponto={false} tom={a.dias === null ? null : a.dias <= 7 ? 'crit' : a.dias <= 30 ? 'warn' : 'good'} texto={prazo(a.dias)} /> <span class="tabular ml-1 text-ink-mute">{vence ? dataEHora(vence) : ''}</span></span></td>
                <!-- Sem renovação automática, "vence amanhã" quer dizer "sai do ar amanhã". -->
                <td><Situacao ponto={false} tom={a.renovacao_automatica ? 'good' : a.dias !== null && a.dias <= 30 ? 'crit' : null} texto={a.renovacao_automatica ? 'Ligada' : 'Desligada'} /></td>
            </tr>
        {/each}
    </Tabela>
</Painel>
