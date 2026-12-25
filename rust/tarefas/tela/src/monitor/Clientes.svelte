<script lang="ts">
    import Realce from '../Realce.svelte';
    import { achatar } from '../texto';
    import Busca from './Busca.svelte';
    import { monitor } from './estado.svelte';
    import { gravidade, idDoCliente, inteiro, tom } from './formato';
    import Ir from './Ir.svelte';
    import Paginas from './Paginas.svelte';
    import Painel from './Painel.svelte';
    import Situacao from './Situacao.svelte';
    import Tabela from './Tabela.svelte';

    const POR = 50;
    // Quem está pior vem primeiro: é por ele que se abre esta tela.
    const PIOR: Record<string, number> = { crit: 0, warn: 1, ok: 2 };
    let achados = $derived(monitor.clientes.filter((c) => achatar(c.nome ?? '').includes(achatar(monitor.busca)))
        .sort((a, b) => (PIOR[a.sev ?? ''] ?? 3) - (PIOR[b.sev ?? ''] ?? 3) || (achatar(a.nome ?? '') < achatar(b.nome ?? '') ? -1 : 1)));
    let pagina = $derived(Math.min(monitor.pagina, Math.max(1, Math.ceil(achados.length / POR))));
</script>

<Busca dica="Buscar cliente" />

<Painel titulo="Clientes" solto sub={monitor.busca ? `${achados.length} de ${monitor.clientes.length}` : String(monitor.clientes.length)}>
    <Tabela nome="Clientes" min={900} colunas={['Cliente', 'Situação', { n: 'Aparelhos online' }, { n: 'Acessos hoje' }, { n: 'Negados hoje' }, { n: 'Servidores' }, { n: 'Monitores' }]} tem={achados.length > 0}
            vazio={monitor.busca ? `Nenhum cliente com “${monitor.busca}”.` : 'O monitor não acompanha nenhum cliente.'}>
        {#each achados.slice((pagina - 1) * POR, pagina * POR) as c, i (idDoCliente(c) ?? i)}
            {const id = $derived(idDoCliente(c))}
            <tr class="meio">
                <td>
                    {#if id}<Ir para={{ cliente: id }} classe="nome hover:text-brand-text"><Realce texto={c.nome ?? '—'} termo={monitor.busca} /></Ir>{:else}<p class="nome">{c.nome ?? '—'}</p>{/if}
                    <p class="sub">{[c.fontes?.join(' · '), c.horario].filter(Boolean).join(' · ')}</p>
                </td>
                <td><Situacao tom={tom(c.sev)} texto={gravidade(c.sev)} /></td>
                <td class="n">{c.dispositivos_online ?? 0} / {c.dispositivos_total ?? 0}</td>
                <td class="n">{inteiro(c.acessos_hoje)}</td>
                <td class="n">{inteiro(c.negados_hoje)}</td>
                <td class="n">{c.servidores ?? 0}</td>
                <td class="n">{c.monitores ?? 0}</td>
            </tr>
        {/each}
    </Tabela>
</Painel>
<Paginas trocar={(p) => monitor.filtrar(p)} {pagina} por={POR} total={achados.length} nome="clientes" />
