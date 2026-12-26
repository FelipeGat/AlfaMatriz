<script lang="ts">
    /** Quanto mudou do mês passado para cá. Sem mês passado não há com o que comparar. */
    let { agora, antes }: { agora: number; antes: number } = $props();
    let pct = $derived(antes > 0 ? Math.round(((agora - antes) / antes) * 1000) / 10 : null);
    const falado = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });
</script>

{#if pct !== null && pct !== 0}<span style="color: rgb(var(--{pct > 0 ? 'good' : 'crit'}))" title="Em relação ao mês passado">{pct > 0 ? '+' : '−'}{falado.format(Math.abs(pct))}%</span>{:else if pct === 0}igual ao mês passado{/if}
