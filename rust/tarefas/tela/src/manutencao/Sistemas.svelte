<script lang="ts">
    import Marca from '../Marca.svelte';
    import { quadro } from '../quadro.svelte';
    import { manutencao, nomeDoSistema } from './estado.svelte';
    import type { NoSistema } from './tipos';

    let { lista, oQue }: { lista: NoSistema[]; oQue: string } = $props();
    let todos = $derived(lista.reduce((n, s) => n + s.quantos, 0));
    const botao = 'shrink-0 h-9 max-md:h-11 inline-flex items-center gap-2 rounded-control border pl-2 pr-2.5 text-[12.5px] font-medium whitespace-nowrap transition';
    const cor = (escolhido: boolean) => (escolhido ? 'border-brand bg-nav-active text-brand-text' : 'border-line bg-input text-ink-dim hover:border-brand hover:text-ink');
</script>

<!-- O número ao lado diz onde olhar antes de clicar. No celular, uma fileira que anda para o lado. -->
<div role="group" aria-label="Sistema" class="flex flex-wrap gap-1.5 max-md:flex-nowrap max-md:overflow-x-auto max-md:[scrollbar-width:none]">
    <button type="button" aria-pressed={!manutencao.sistema} onclick={() => manutencao.filtrar({ sistema: '' })} class="{botao} {cor(!manutencao.sistema)} !pl-3">Todos <span class="tabular text-[12px] opacity-75">{todos}</span></button>
    {#each lista as s (s.id)}
        {const escolhido = $derived(manutencao.sistema === s.id)}
        <button type="button" aria-pressed={escolhido} aria-label="{nomeDoSistema(s.id)}: {s.quantos} {oQue}" onclick={() => manutencao.filtrar({ sistema: escolhido ? '' : String(s.id) })} class="{botao} {cor(escolhido)}">
            <Marca sistema={quadro.sistemas.get(s.id)} />{nomeDoSistema(s.id)} <span class="tabular text-[12px] opacity-75">{s.quantos}</span></button>
    {/each}
</div>
