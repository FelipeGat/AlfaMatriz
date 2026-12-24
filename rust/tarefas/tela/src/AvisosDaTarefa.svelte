<script lang="ts">
    import Icone, { type Desenho } from './Icone.svelte';
    import type { Ficha } from './ficha.svelte';
    import { quadro } from './quadro.svelte';
    import { data, dataEHora, duracao } from './texto';
    import { ui } from './ui.svelte';

    let { ficha }: { ficha: Ficha } = $props();
    let t = $derived(ficha.t!);
    let d = $derived(ficha.d);
    let paraMim = $derived(t.pergunta?.para === quadro.eu.id);
    let ha = $derived(t.bloqueio ? duracao(quadro.agora - t.bloqueio.em) : '');
    let imagens = $derived(d?.anexos.filter((a) => d!.retorno_anexos.includes(a.id)) ?? []);
    const botao = 'shrink-0 h-7 max-md:h-11 px-2.5 rounded-tile border text-[11.5px] font-semibold transition hover:bg-chip';
</script>

{#snippet cabeca(icone: Desenho, cor: string)}
    <span class="h-3.5 w-3.5 shrink-0" style="color: rgb(var(--{cor}))"><Icone nome={icone} /></span>
{/snippet}
{#snippet codigo(id: number)}
    <button type="button" onclick={() => ui.abrir(id)} class="font-mono text-ink hover:text-brand underline-offset-2 hover:underline">#{id}</button>
{/snippet}

{#if t.arquivada}
    <section class="px-[11px] py-[9px] rounded-[5px] border border-line border-l-2 bg-chip" style="border-left-color: rgb(var(--ink-mute))">
        <div class="flex items-center gap-2.5">
            {@render cabeca('arquivo', 'ink-mute')}
            <p class="flex-1 min-w-0 text-[12.5px]">Arquivada · <span class="font-medium">{t.arquivada.rotulo}</span>
                <span class="text-ink-mute">{t.arquivada.por ? `por ${quadro.nome(t.arquivada.por) ?? 'alguém'} ` : ''}em {data(t.arquivada.em)}</span></p>
            {#if ficha.edita && quadro.eu.triar}
                <button type="button" onclick={() => ficha.fazer('POST', `api/tarefas/${t.id}/desarquivar`)} title="Volta para {quadro.etapa(t.etapa).rotulo}" class="{botao} border-btn-line text-ink-dim hover:text-ink">Desarquivar</button>
            {/if}
        </div>
        {#if t.arquivada.nota}<p class="mt-1.5 text-[12.5px] leading-[1.45] whitespace-pre-wrap break-words">{t.arquivada.nota}</p>{/if}
        <p class="mt-1.5 text-[11.5px] leading-[1.45] text-ink-mute">Fora do quadro, em {quadro.etapa(t.etapa).rotulo}.
            {#if quadro.nome(t.criada_por)}Um comentário de {quadro.nome(t.criada_por)} a traz de volta.{/if}</p>
    </section>
{/if}
{#if t.pergunta}
    <section class="px-[11px] py-[9px] rounded-[5px] border border-l-2" style="background: var(--pergunta-tint); border-color: var(--pergunta-line); border-left-color: rgb(var(--pergunta))">
        <div class="flex items-center gap-2.5">
            {@render cabeca('duvida', 'pergunta')}
            <p class="flex-1 min-w-0 text-[12.5px] font-medium">Aguardando resposta de {paraMim ? 'você' : quadro.nome(t.pergunta.para) ?? 'alguém'}</p>
            <span class="shrink-0 tabular text-[11px] whitespace-nowrap text-pergunta">{t.pergunta.rodada}ª rodada</span>
            {#if paraMim}<button type="button" onclick={() => (ui.parte = 'conversa')} class="{botao} border-pergunta-line text-pergunta">Responder</button>{/if}
        </div>
        {#if t.pergunta.texto}<p class="mt-1.5 text-[12.5px] leading-[1.45] whitespace-pre-wrap break-words">{t.pergunta.texto}</p>{/if}
        {#if t.pergunta.rodada >= 3}
            <p class="mt-1.5 text-[11.5px] leading-[1.45] text-ink-dim">Três idas e voltas sem resolver costuma querer dizer que o PR está grande demais ou que a tarefa foi mal especificada. Considere devolver para correção.</p>
        {/if}
    </section>
{/if}
{#if t.retorno}
    <section class="px-[11px] py-[9px] rounded-[5px] border border-l-2" style="background: var(--retorno-tint); border-color: var(--retorno-line); border-left-color: rgb(var(--retorno))">
        <div class="flex items-center gap-2.5">{@render cabeca('voltou', 'retorno')}<p class="flex-1 min-w-0 text-[12.5px] font-semibold" style="color: rgb(var(--retorno))">{t.retorno.rotulo}</p></div>
        {#if t.retorno.motivo}<p class="mt-1.5 text-[12.5px] leading-[1.45] whitespace-pre-wrap break-words">{t.retorno.motivo}</p>{/if}
        {#if imagens.length}
            <div class="mt-2 grid grid-cols-4 gap-1.5">
                {#each imagens as a (a.id)}
                    <a href="api/anexos/{a.id}" target="_blank" rel="noopener" title={a.nome} class="block aspect-[4/3] rounded-[5px] border border-line bg-surface overflow-hidden transition hover:border-brand">
                        <img src="api/anexos/{a.id}?min=1" alt={a.nome} loading="lazy" class="h-full w-full object-cover"></a>
                {/each}
            </div>
        {/if}
    </section>
{/if}
{#if t.bloqueio}
    <section class="px-[11px] py-[9px] rounded-[5px] border border-l-2" style="background: var(--bloqueio-tint); border-color: var(--bloqueio-line); border-left-color: rgb(var(--bloqueio))">
        <div class="flex items-center gap-2.5">
            {@render cabeca('cadeado', 'bloqueio')}
            <p class="flex-1 min-w-0 text-[12.5px] font-semibold" title={dataEHora(t.bloqueio.em)} style="color: rgb(var(--bloqueio))">{ha === 'agora' ? 'Bloqueada agora' : `Bloqueada há ${ha}`}</p>
            {#if ficha.edita}<button type="button" onclick={() => ficha.fazer('POST', `api/tarefas/${t.id}/bloquear`, {})} class={botao} style="border-color: var(--bloqueio-line); color: rgb(var(--bloqueio))">Destravar</button>{/if}
        </div>
        {#if t.bloqueio.motivo}<p class="mt-1.5 text-[12.5px] leading-[1.45] whitespace-pre-wrap break-words">{t.bloqueio.motivo}</p>{/if}
    </section>
{/if}
{#if d?.duplicada_de}
    <p class="px-[11px] py-[9px] rounded-[5px] border border-line text-[12px] leading-[1.45] text-ink-dim">Cancelada como duplicada de {@render codigo(d.duplicada_de.id)} · {d.duplicada_de.titulo}</p>
{/if}
{#if d?.duplicadas.length}
    <p class="px-[11px] py-[9px] rounded-[5px] border border-line text-[12px] leading-[1.45] text-ink-dim">Pedida de novo em
        {#each d.duplicadas as x, i (x.id)}{i ? ', ' : ''}{@render codigo(x.id)}{/each}, {d.duplicadas.length === 1 ? 'cancelada' : 'canceladas'} como duplicada desta.</p>
{/if}
