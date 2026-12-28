<script lang="ts">
    import Selo from '../Selo.svelte';
    import { inteiro, semCobranca } from './estado.svelte';
    import type { Produto } from './tipos';

    /** Ligado ou não, e o que falta para ele ser cobrado. */
    let { p, lado = false }: { p: Produto; lado?: boolean } = $props();
    let fora = $derived(p.sem_preco ? 0 : semCobranca(p));
</script>

<span class="flex {lado ? 'flex-wrap items-center gap-1.5' : 'flex-col items-start gap-1 max-md:items-end'}">
    <Selo cor={p.ativo ? 'good' : null}>{p.ativo ? 'Ativo' : 'Inativo'}</Selo>
    {#if p.natureza === 'produto' && p.sem_preco}<Selo cor="warn" dica="Sem preço, as revendas não são cobradas por ele">Sem preço de atacado</Selo>
    {:else if fora}<Selo cor="warn" dica="Nenhum preço cadastrado atende a quantidade que a revenda tem">{inteiro(fora)} sem cobrança</Selo>{/if}
</span>
