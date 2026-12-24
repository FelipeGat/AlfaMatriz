<script lang="ts">
    import desenhos from 'virtual:icones';

    /** O nome é o do AlfaMatriz (`nav-icon`), porque quem o escolhe é o servidor. */
    let { nome, peso = 1.7 }: { nome: string; peso?: number } = $props();
</script>

<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width={peso} stroke-linecap="round"
     stroke-linejoin="round" class="h-full w-full" aria-hidden="true"><path d={desenhos[nome] ?? desenhos.tag} /></svg>
