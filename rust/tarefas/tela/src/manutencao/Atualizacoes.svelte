<script lang="ts">
    import Icone from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import Paginas from '../monitor/Paginas.svelte';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { data, diaInteiro, hora } from '../texto';
    import { trechos, type Marca as Estilo } from './changelog';
    import { manutencao, nomeDoSistema } from './estado.svelte';
    import Sistemas from './Sistemas.svelte';
    import Tarefa from './Tarefa.svelte';
    import type { Atualizacao } from './tipos';

    let a = $derived(manutencao.atualizacoes!);
    let abertas = $state<Record<number, boolean>>({});
    let todas = $state<Record<number, boolean>>({});
    const CABEM = 12;
    const ESTILOS: Record<Estilo, string> = { b: 'font-semibold text-ink', i: 'italic', u: 'underline underline-offset-2', s: 'line-through', code: 'rounded-[4px] bg-chip px-1 py-px font-mono text-[12px]' };

    /** O importado diz que não tem hora, em vez de mostrar a da importação como se fosse a do envio. */
    function deOnde(x: Atualizacao): string {
        if (x.hora) return `Enviado em ${diaInteiro(x.data)} às ${x.hora}${x.por ? ` por ${x.por}` : ''}`;
        if (x.importado) return `Importado${x.arquivo ? ` de ${x.arquivo}` : ''} · publicado em ${diaInteiro(x.data)}, sem horário guardado`;
        return `Publicado em ${diaInteiro(x.data)}${x.registrada_em ? ` · registrado em ${data(x.registrada_em)} às ${hora(x.registrada_em)}` : ''}`;
    }
</script>

{#if a.sistemas.length > 1}<Sistemas lista={a.sistemas} oQue="atualizações" />{/if}

{#if a.lista.length}
    <ul data-atualizacoes class="rounded-panel border border-line bg-subtle overflow-hidden">
        {#each a.lista as x (x.id)}
            {const aberta = $derived(!!abertas[x.id])}
            <li data-atualizacao={x.id} class="border-line [&:not(:first-child)]:border-t">
                <div class="flex items-start gap-3 px-4 py-3.5 max-md:flex-wrap">
                    <span class="mt-px"><Marca sistema={quadro.sistemas.get(x.sistema)} /></span>
                    <div class="min-w-0 flex-1">
                        <p class="text-[13.5px] leading-[1.4] font-medium text-ink [overflow-wrap:anywhere]">{x.titulo ?? nomeDoSistema(x.sistema)}</p>
                        <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[12.5px] text-ink-mute">
                            <span>{nomeDoSistema(x.sistema)}</span><span aria-hidden="true">·</span><span class="tabular">{diaInteiro(x.data)}{x.hora ? ` às ${x.hora}` : ''}</span>
                            {#if x.versao}<Selo cor="brand">{x.versao}</Selo>{/if}
                            {#if x.importado}<Selo dica="Publicado antes desta tela existir{x.arquivo ? `; importado do arquivo ${x.arquivo}` : ''}">importado</Selo>{/if}
                        </p>
                        {#if x.tarefas.length}
                            <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                {#each todas[x.id] ? x.tarefas : x.tarefas.slice(0, CABEM) as t (t.id)}<Tarefa {t} />{/each}
                                {#if x.tarefas.length > CABEM && !todas[x.id]}<button type="button" onclick={() => (todas[x.id] = true)} class="h-[22px] max-md:h-9 px-1.5 text-[12px] font-medium text-brand-text hover:underline">mais {x.tarefas.length - CABEM}</button>{/if}
                            </div>
                        {/if}
                    </div>
                    <button type="button" onclick={() => (abertas[x.id] = !aberta)} aria-expanded={aberta} aria-label="{aberta ? 'Fechar' : 'Ver'} o changelog do {nomeDoSistema(x.sistema)} de {diaInteiro(x.data)}"
                            class="shrink-0 h-[30px] max-md:h-11 max-md:w-full inline-flex items-center justify-center gap-1.5 rounded-control border border-btn-line px-2.5 text-[12px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand">
                        {aberta ? 'Fechar' : 'Ver changelog'}<span class="h-3 w-3 transition-transform motion-reduce:transition-none {aberta ? 'rotate-180' : ''}"><Icone nome="seta" /></span></button>
                </div>
                {#if aberta}
                    <div data-changelog class="border-t border-rule bg-canvas px-4 py-4 md:pl-[49px]">
                        <p class="text-[12px] text-ink-mute [overflow-wrap:anywhere]">{deOnde(x)}</p>
                        {#each x.partes as parte, i (i)}
                            <p class="mt-3 max-w-[74ch] text-[13px] leading-[1.6] text-ink-dim whitespace-pre-wrap [overflow-wrap:anywhere] {i ? 'border-t border-rule pt-3' : ''}">{#each trechos(parte) as t, n (n)}{#if t.marcas.length}<span class={t.marcas.map((m) => ESTILOS[m]).join(' ')}>{t.texto}</span>{:else}{t.texto}{/if}{/each}</p>
                        {/each}
                    </div>
                {/if}
            </li>
        {/each}
    </ul>
    <Paginas trocar={(p) => manutencao.filtrar(p)} pagina={a.pagina} por={a.por} total={a.total} nome="atualizações" />
{:else}
    <div class="rounded-panel border border-line bg-subtle px-5 py-10 text-center">
        <p class="text-[13.5px] font-medium">Nenhuma atualização registrada ainda.</p>
        <p class="mt-1 text-[12.5px] text-ink-mute">Cada changelog publicado passa a aparecer aqui, com a versão e as tarefas.</p>
    </div>
{/if}
