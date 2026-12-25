<script lang="ts">
    import Icone from './Icone.svelte';
    import Marca from './Marca.svelte';
    import { tomDaPessoa, type Valor } from './recortes.svelte';
    import { iniciais, PRIORIDADES } from './texto';
    /** O que identifica um valor antes de ler: o rosto, a cor da prioridade, a marca do sistema. */
    let { v, tamanho = 22 }: { v: Valor; tamanho?: number } = $props();
    let tom = $derived(v.pessoa ? tomDaPessoa(v.pessoa.id) : '');
    let cor = $derived(v.prioridade && (v.prioridade === 'baixa' ? 'good' : PRIORIDADES[v.prioridade].cor));
</script>

{#if v.pessoa}
    <span class="shrink-0 rounded-full flex items-center justify-center font-semibold" aria-hidden="true"
          style="width: {tamanho}px; height: {tamanho}px; font-size: {Math.round(tamanho * 0.4)}px; background: color-mix(in srgb, rgb(var(--{tom})) 24%, rgb(var(--panel))); color: color-mix(in srgb, rgb(var(--{tom})) 72%, rgb(var(--ink)))">{iniciais(v.pessoa.nome)}</span>
{:else if v.pessoa === null}
    <span class="shrink-0 rounded-full border border-dashed border-ink-mute flex items-center justify-center text-ink-mute" aria-hidden="true" style="width: {tamanho}px; height: {tamanho}px; background: rgb(var(--panel))"><span class="h-1/2 w-1/2"><Icone nome="user-plus" peso={1.7} /></span></span>
{:else if v.sistema !== undefined}
    <Marca sistema={v.sistema ?? undefined} />
{:else if v.prioridade}
    <span class="shrink-0 flex items-center justify-center" aria-hidden="true" style="width: {tamanho}px; height: {tamanho}px"><span class="h-3 w-3 rounded-[3px] {v.prioridade === 'nao_definida' ? 'border border-dashed' : ''}" style={v.prioridade === 'nao_definida' ? `border-color: rgb(var(--${cor}))` : `background: rgb(var(--${cor}))`}></span></span>
{:else if v.icone}
    <span class="shrink-0 flex items-center justify-center text-ink-mute" aria-hidden="true" style="width: {tamanho}px; height: {tamanho}px"><span class="h-4 w-4"><Icone nome={v.icone} peso={1.6} /></span></span>
{/if}
