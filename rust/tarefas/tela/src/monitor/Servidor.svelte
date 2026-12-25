<script lang="ts">
    import { monitor } from './estado.svelte';
    import { carga, de, pct } from './formato';
    import GraficoDaHora from './GraficoDaHora.svelte';
    import Medidor from './Medidor.svelte';
    import Numeros from './Numeros.svelte';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';

    let s = $derived(monitor.servidor!);
</script>

<Numeros lista={[
    { rotulo: 'CPU agora', valor: pct(s.cpu_pct), detalhe: `média 24h ${pct(s.cpu_stat?.media_24h_pct)}` },
    { rotulo: 'Carga (1 · 5 · 15 min)', valor: carga(s.load) },
    { rotulo: 'Steal', valor: pct(s.steal_pct), detalhe: 'CPU tomada pelo provedor' },
    { rotulo: 'Memória agora', valor: pct(s.mem_pct), detalhe: de(s.mem_usada_bytes, s.mem_total_bytes) },
]} />

<Painel titulo="Última hora" sub="CPU e memória, por minuto"><GraficoDaHora pontos={s.serie_1h?.pontos ?? []} /></Painel>

<div class="grid gap-4 {s.vps ? 'lg:grid-cols-2' : ''}">
    <Painel titulo="Discos">
        <div class="flex flex-col gap-3.5">
            {#each s.discos ?? [] as d, i (i)}<Medidor rotulo={d.ponto ?? '—'} valor={d.pct} detalhe={de(d.usado_bytes, d.total_bytes)} />
            {:else}<p class="text-[12.5px] text-ink-mute">O monitor não mandou os discos deste servidor.</p>{/each}
        </div>
    </Painel>
    {#if s.vps}
        <Painel titulo="VPS na Hostinger" sub={s.vps.hostname}>
            <p class="mb-3.5 flex items-center gap-2 text-[13px] text-ink-dim">Estado <Situacao tom={s.vps.estado_tipo === 'ok' ? 'good' : 'crit'} texto={s.vps.estado ?? '—'} /></p>
            <Medidor rotulo="Banda do mês" valor={s.vps.banda_pct} detalhe={de(s.vps.banda_usada_bytes, s.vps.banda_cota_bytes)} />
        </Painel>
    {/if}
</div>

<Painel titulo="Processos" solto sub="os que mais gastam CPU">
    <Tabela nome="Processos" min={720} colunas={['Programa', 'Usuário', { n: 'PID' }, { n: 'CPU' }, { n: 'Memória' }]} tem={!!s.processos?.length}
            vazio={s.agente ? 'Nenhum processo listado.' : 'Este servidor não tem o agente do monitor, que é quem lista os processos.'}>
        {#each s.processos ?? [] as p, i (i)}
            <tr class="curta">
                <td class="max-w-[420px]"><p class="truncate font-mono text-[12px] text-ink" title={p.comando}>{p.comando ?? '—'}</p></td>
                <td>{p.usuario ?? '—'}</td>
                <td class="n">{p.pid ?? '—'}</td>
                <td class="n">{pct(p.cpu_pct)}</td>
                <td class="n">{pct(p.mem_pct)}</td>
            </tr>
        {/each}
    </Tabela>
</Painel>
