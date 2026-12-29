<script lang="ts">
    import { onMount, untrack } from 'svelte';
    import Numeros, { type Numero } from '../monitor/Numeros.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import Cartoes from './Cartoes.svelte';
    import { ANDANDO, nomeDaCasa, porQue, projetos } from './estado.svelte';
    import Painel from './Painel.svelte';
    import Tabela from './Tabela.svelte';

    onMount(() => projetos.acompanhar());
    // Quem conclui uma tarefa mexe no ritmo. Com folga: várias seguidas viram uma consulta só.
    let primeira = true;
    $effect(() => {
        void quadro.noticias;
        if (primeira) return void (primeira = false);
        const espera = setTimeout(() => untrack(() => projetos.receber()), 1200);
        return () => clearTimeout(espera);
    });
    // Pela largura que sobra, e não pela da janela: o menu aberto também aperta a tabela.
    let largura = $state(0);

    let numeros = $derived.by((): Numero[] => {
        const soma = (f: (l: (typeof projetos.linhas)[number]) => number) => projetos.linhas.reduce((n, l) => n + f(l), 0);
        const [, ...conferir] = ANDANDO;
        const esperando = soma((l) => conferir.reduce((n, c) => n + l.casas[c].length, 0));
        const emperradas = projetos.linhas.flatMap((l) => l.emperradas);
        const semana = (i: number) => soma((l) => l.h?.semanas[i] ?? 0);
        const { dados } = projetos;
        return [
            { rotulo: nomeDaCasa('em_desenvolvimento'), valor: soma((l) => l.casas.em_desenvolvimento.length), detalhe: `${soma((l) => l.casas.fila.length)} na fila` },
            { rotulo: 'Prontas, em conferência', valor: esperando, detalhe: 'revisão, staging e produção' },
            { rotulo: 'Emperradas', valor: emperradas.length, tom: emperradas.length ? 'warn' : undefined,
                detalhe: !emperradas.length ? 'nada travado nem parado' : projetos.soEmperradas ? 'mostrando só estes projetos' : `${porQue({ emperradas } as (typeof projetos.linhas)[number])} · ver onde`,
                filtro: emperradas.length ? { ligado: projetos.soEmperradas, alternar: projetos.filtrarEmperradas } : undefined },
            { rotulo: 'Concluídas em 7 dias', valor: dados ? semana(7) : '…', detalhe: dados ? `${semana(6)} nos 7 dias anteriores` : null },
        ];
    });
    let grupos = $derived([
        { nome: '', lista: projetos.lista.filter((l) => l.andando) },
        { nome: 'Sem nada em andamento', lista: projetos.lista.filter((l) => !l.andando) },
    ]);
</script>

<!-- A folga do fim deixa a última linha sair de baixo do "Conversas". -->
<div bind:clientWidth={largura} data-corpo-dos-projetos aria-busy={projetos.carregando} class="pb-14 flex-1 min-h-0 overflow-y-auto overscroll-contain flex flex-col gap-3 -mx-4 px-4 max-md:-mx-3 max-md:px-3 [&>*]:shrink-0">
    {#if !projetos.linhas.length}
        <div class="flex flex-col items-center justify-center gap-2 rounded-panel border border-line bg-subtle px-6 py-16 text-center">
            <p class="text-[15px] font-medium">Nenhum projeto ainda</p>
            <p class="max-w-[420px] text-[13px] leading-[1.5] text-ink-mute">Os produtos e sistemas internos ativos aparecem aqui sozinhos.</p>
        </div>
    {:else}
        <Numeros lista={numeros} />
        {#if !quadro.ligado}<p role="status" class="text-[12.5px] text-warn">Sem conexão. Religando…</p>{/if}
        {#if projetos.erro}<p role="alert" class="flex flex-wrap items-center gap-x-3 text-[12.5px] text-warn">Não consegui trazer as concluídas e as atualizações: {projetos.erro}<button type="button" onclick={() => projetos.carregar()} disabled={projetos.carregando} class="max-md:min-h-11 font-semibold text-brand-text underline-offset-4 hover:underline disabled:opacity-60">Tentar de novo</button></p>{/if}
        {#if projetos.soEmperradas}<p class="text-[12.5px] text-ink-dim">Só os projetos com tarefa emperrada. <button type="button" onclick={projetos.filtrarEmperradas} class="max-md:min-h-11 font-semibold text-brand-text underline-offset-4 hover:underline">Ver todos</button></p>{/if}
        {#if largura && largura < 1072}
            {#each grupos as g (g.nome)}
                {#if g.lista.length}
                    {#if g.nome}<h2 class="mt-2 text-[13px] font-semibold text-ink-dim">{g.nome}</h2>{/if}
                    <Cartoes lista={g.lista} />
                {/if}
            {/each}
        {:else}<Tabela {grupos} />{/if}
        <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[12.5px] leading-[1.45] text-ink-mute">
            <span>Emperrada é a tarefa travada, com prazo vencido, esperando resposta ou há mais de 14 dias na mesma etapa.</span>
            {#if projetos.semSistema}<button type="button" onclick={() => projetos.verNoQuadro('sem')} class="max-md:min-h-11 text-left font-medium text-brand-text underline-offset-4 hover:underline">{plural(projetos.semSistema, 'tarefa', 'tarefas')} sem sistema: ver no quadro</button>{/if}
        </p>
    {/if}
</div>
{#if projetos.aberto}{#key projetos.aberto}<Painel id={projetos.aberto} />{/key}{/if}
