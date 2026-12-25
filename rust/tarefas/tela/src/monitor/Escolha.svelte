<script lang="ts" generics="T extends string">
    /** O mesmo botão em pílula da Agenda. */
    let { nome, opcoes, valor, escolher }: { nome: string; opcoes: readonly (readonly [T, string])[]; valor: T; escolher: (v: T) => void } = $props();
</script>

<div role="group" aria-label={nome} class="max-w-full shrink-0 flex rounded-control border border-line bg-input p-[3px] gap-[2px] overflow-x-auto">
    {#each opcoes as [v, rotulo] (v)}
        <button type="button" aria-pressed={valor === v} onclick={() => escolher(v)}
                class="h-[28px] max-md:h-10 shrink-0 px-3 rounded-[5px] text-[12.5px] font-medium whitespace-nowrap transition {valor === v ? 'bg-nav-active text-brand-text' : 'text-ink-dim hover:bg-chip hover:text-ink'}">{rotulo}</button>
    {/each}
</div>
