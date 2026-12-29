<script lang="ts">
    import { primeiroNome } from '../texto';
    import type { Linha } from './estado.svelte';
    let { l }: { l: Linha } = $props();
    const CABEM = 3;
</script>

{#if l.gente.length}<span title={l.gente.join(', ')} class="[overflow-wrap:anywhere]">{l.gente.slice(0, CABEM).map(primeiroNome).join(', ')}{l.gente.length > CABEM ? ` e\u00a0mais\u00a0${l.gente.length - CABEM}` : ''}</span>
{:else if l.andando}Ninguém com a tarefa
{:else if l.s.natureza === 'interno'}Sistema interno{/if}
