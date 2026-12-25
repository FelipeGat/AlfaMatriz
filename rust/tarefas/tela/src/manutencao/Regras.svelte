<script lang="ts">
    import { inteiro } from '../monitor/formato';
    import Painel from '../monitor/Painel.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import OpcoesDeSistema from '../OpcoesDeSistema.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { manutencao, nomeDoSistema } from './estado.svelte';
    import type { Regra } from './tipos';

    let { regras, calibra, vigiar, acao }: { regras: Regra[]; calibra: boolean; vigiar: (r: Regra) => void; acao: string } = $props();
    let padrao = $state('');
    let sistema = $state('');
    let indo = $state(false);
    let sistemas = $derived(manutencao.erros!.sistemas.flatMap((s) => quadro.sistemas.get(s.id) ?? []));

    async function ignorar(e: SubmitEvent) {
        e.preventDefault();
        indo = true;
        // Recusada, a expressão fica no campo para a pessoa corrigir.
        if (await manutencao.mandar('POST', 'ignorados', { padrao, sistema: sistema ? Number(sistema) : null })) padrao = '';
        indo = false;
    }
    const campo = 'h-9 max-md:h-11 rounded-control border-line bg-input py-0 text-[13px] max-md:text-[16px]';
</script>

<Painel titulo="O que o vigia ignora" solto sub="continua contado, mas não abre tarefa nem avisa">
    {#if calibra}
        <form onsubmit={ignorar} class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
            <input type="text" bind:value={padrao} maxlength="500" required aria-label="Texto ou /regex/ a ignorar" placeholder="Texto ou /regex/ a ignorar"
                   class="{campo} min-w-0 flex-1 max-w-[460px] max-md:max-w-none max-md:basis-full px-2.5 font-mono !text-[12.5px] max-md:!text-[16px] placeholder:font-sans placeholder:text-ink-mute">
            <select bind:value={sistema} aria-label="Em qual sistema" class="{campo} max-md:flex-1 text-ink-dim"><option value="">Em todos os sistemas</option><OpcoesDeSistema {sistemas} /></select>
            <button type="submit" disabled={indo} class="h-9 max-md:h-11 px-3.5 rounded-control bg-brand text-on-brand text-[12.5px] font-semibold transition hover:bg-brand-bright disabled:opacity-60">Ignorar</button>
        </form>
    {/if}
    <Tabela nome="O que o vigia ignora" min={860} fixa tem={regras.length > 0} vazio="O vigia não ignora nada."
            colunas={['Texto ou expressão', { nome: 'Tipo', largura: '90px' }, { nome: 'Sistema', largura: '170px' }, { n: 'Erros calados', largura: '140px' }, ...(calibra ? [{ nome: '', largura: '145px' }] : [])]}>
        {#each regras as r (r.id)}
            <tr class="meio" data-regra={r.id}>
                <td><p class="truncate max-md:whitespace-normal [overflow-wrap:anywhere] font-mono text-[12px] text-ink" title={r.padrao}>{r.padrao}</p></td>
                <td><Selo>{r.regex ? 'regex' : 'texto'}</Selo></td>
                <td>{nomeDoSistema(r.sistema) ?? 'Todos'}</td>
                <td class="n">{inteiro(r.calados)}</td>
                {#if calibra}<td class="n"><button type="button" onclick={() => vigiar(r)} class={acao}>Voltar a vigiar</button></td>{/if}
            </tr>
        {/each}
    </Tabela>
</Painel>
