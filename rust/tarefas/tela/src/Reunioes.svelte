<script lang="ts">
    import { agenda, corDe, nomes, quando, type Item } from './compromissos.svelte';
    import type { Ficha } from './ficha.svelte';
    import ItemDaAgenda from './ItemDaAgenda.svelte';
    import { quadro } from './quadro.svelte';
    import { diaEMes } from './texto';
    import Titulo from './Titulo.svelte';

    /** Os compromissos ligados à tarefa. */
    let { ficha }: { ficha: Ficha } = $props();
    let reunioes = $derived(ficha.d?.reunioes ?? []);
    // As que vêm por último passaram: a próxima é a que interessa.
    let ordenadas = $derived([...reunioes.filter((c) => c.data_fim >= agenda.hoje), ...reunioes.filter((c) => c.data_fim < agenda.hoje).reverse()]);
    const item = (c: (typeof reunioes)[number]): Item => ({ chave: `c${c.id}`, dia: c.data, ordem: '', titulo: c.titulo, rotulo: c.data === c.data_fim ? quando(c) : `até ${diaEMes(c.data_fim)}`, meta: nomes(c.pessoas), cor: corDe(c), compromisso: c });
</script>

{#if reunioes.length && quadro.eu.agenda.ler}
    <section data-reunioes>
        <Titulo icone="calendario">Na agenda{#snippet ao_lado()}<span class="tabular text-[11px] text-ink-mute">{reunioes.length}</span>{/snippet}</Titulo>
        <div class="mt-2 flex flex-col gap-1.5">
            {#each ordenadas as c (c.id)}<div class={c.data_fim < agenda.hoje ? 'opacity-60' : ''}><ItemDaAgenda item={item(c)} emPe antes={c.data === agenda.hoje ? 'Hoje' : diaEMes(c.data)} /></div>{/each}
        </div>
    </section>
{/if}
