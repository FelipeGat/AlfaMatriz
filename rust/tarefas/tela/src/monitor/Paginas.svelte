<script lang="ts">
    import Icone from '../Icone.svelte';
    import { monitor } from './estado.svelte';

    let { pagina, por, total, nome }: { pagina: number; por: number; total: number; nome: string } = $props();
    let paginas = $derived(Math.max(1, Math.ceil(total / por)));
    const botao = 'h-9 w-9 max-md:h-11 max-md:w-11 flex items-center justify-center rounded-control border border-btn-line text-ink-mute transition hover:border-brand hover:text-brand disabled:opacity-45 disabled:pointer-events-none';
</script>

{#if paginas > 1}
    <nav aria-label="Páginas: {nome}" class="flex items-center justify-end gap-2 text-[12.5px] text-ink-mute">
        <span class="tabular mr-1">{(pagina - 1) * por + 1}–{Math.min(total, pagina * por)} de {total}</span>
        <button type="button" onclick={() => monitor.filtrar({ pagina: String(pagina - 1) })} disabled={pagina <= 1} aria-label="Página anterior" class={botao}><span class="h-3.5 w-3.5"><Icone nome="anterior" /></span></button>
        <button type="button" onclick={() => monitor.filtrar({ pagina: String(pagina + 1) })} disabled={pagina >= paginas} aria-label="Próxima página" class={botao}><span class="h-3.5 w-3.5"><Icone nome="proxima" /></span></button>
    </nav>
{/if}
