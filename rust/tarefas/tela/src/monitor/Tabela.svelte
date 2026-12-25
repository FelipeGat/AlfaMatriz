<script lang="ts" module>
    /** No celular cada linha vira um cartão, com o nome da coluna ao lado do valor (`data-cartoes`, no `app.css`). */
    export function rotular(tabela: HTMLElement) {
        const nomes = () => [...tabela.querySelectorAll('thead th')].map((t) => t.textContent!.trim());
        const por = () => {
            const n = nomes();
            for (const tr of tabela.querySelectorAll<HTMLTableRowElement>('tbody tr')) {
                [...tr.cells].forEach((td, i) => { if (td.colSpan === 1 && td.dataset.rotulo !== n[i]) td.dataset.rotulo = n[i] ?? ''; });
            }
        };
        por();
        const olho = new MutationObserver(por);
        olho.observe(tabela, { childList: true, subtree: true });
        return () => olho.disconnect();
    }
</script>

<script lang="ts">
    import type { Snippet } from 'svelte';

    /** Coluna de número vai à direita: `{ n: 'Quedas' }`. */
    type Coluna = string | { n: string } | { nome: string; largura: string };
    let { colunas, min, vazio, tem, nome, children }: { colunas: Coluna[]; min: number; vazio: string; tem: boolean; nome: string; children: Snippet } = $props();
</script>

<div class="overflow-x-auto">
    <table data-cartoes data-tabela={nome} aria-label={nome} {@attach rotular} class="tabela-zebrada w-full border-collapse text-left" style="min-width: {min}px">
        <thead><tr>
            {#each colunas as c, i (i)}
                <th scope="col" class={typeof c === 'object' && 'n' in c ? 'n' : ''} style={typeof c === 'object' && 'largura' in c ? `width: ${c.largura}` : undefined}>{typeof c === 'string' ? c : 'n' in c ? c.n : c.nome}</th>
            {/each}
        </tr></thead>
        <tbody>
            {#if tem}{@render children()}{:else}<tr><td colspan={colunas.length}><p class="py-4 text-center text-[13px] text-ink-mute">{vazio}</p></td></tr>{/if}
        </tbody>
    </table>
</div>
