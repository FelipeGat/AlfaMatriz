<script lang="ts" module>
    /** O que a pessoa começou a escrever em cada lead: fechar o painel sem querer não perde. */
    const rascunhos = new Map<number, string>();
</script>

<script lang="ts">
    import { untrack } from 'svelte';
    import { comLinks, diaFalado, hora } from '../texto';
    import { quadro } from '../quadro.svelte';
    import { funil } from './estado.svelte';
    import type { Comentario } from './tipos';

    let { id, comentarios, edita }: { id: number; comentarios: Comentario[]; edita: boolean } = $props();
    let texto = $state(untrack(() => rascunhos.get(id) ?? ''));
    let enviando = $state(false);
    $effect(() => void rascunhos.set(id, texto));
    async function enviar() {
        if (!texto.trim() || enviando) return;
        enviando = true;
        if (await funil.mandar('POST', `/${id}/comentarios`, { texto: texto.trim() })) texto = '';
        enviando = false;
    }
</script>

<section>
    <h3 class="text-[13px] font-semibold">Conversa <span class="ml-1 tabular text-[12px] font-normal text-ink-mute">{comentarios.length || ''}</span></h3>
    {#if edita}
        <form class="mt-2" onsubmit={(e) => { e.preventDefault(); enviar(); }}>
            <textarea bind:value={texto} rows="2" maxlength="2000" aria-label="Novo comentário" placeholder="Anote a ligação, a reunião, o combinado…" onkeydown={(e) => { if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); enviar(); } }}
                      class="block w-full min-h-[62px] max-h-[260px] rounded-control border-line bg-input px-2.5 py-2 text-[13.5px] max-md:text-[16px] leading-[1.5] resize-none [field-sizing:content]"></textarea>
            {#if texto.trim()}<div class="mt-2 flex justify-end"><button type="submit" disabled={enviando} class="h-[32px] max-md:h-11 px-3.5 rounded-control bg-brand text-on-brand text-[12.5px] font-semibold hover:bg-brand-bright disabled:opacity-60">{enviando ? 'Enviando…' : 'Comentar'}</button></div>{/if}
        </form>
    {/if}
    {#if comentarios.length}
        <ol class="mt-3 flex flex-col gap-3.5">
            {#each comentarios as c (c.id)}
                <li><p class="text-[12.5px]"><strong class="font-semibold">{c.autor ?? 'Alguém'}</strong> <span class="text-ink-mute">· {diaFalado(c.em, quadro.agora)} às {hora(c.em)}</span></p>
                    <p class="mt-0.5 text-[13.5px] leading-[1.55] text-ink-dim whitespace-pre-wrap [overflow-wrap:anywhere]">{#each comLinks(c.texto) as x, i (i)}{#if x.url}<a href={x.url} target="_blank" rel="noopener noreferrer" class="text-brand-text underline underline-offset-2">{x.texto}</a>{:else}{x.texto}{/if}{/each}</p></li>
            {/each}
        </ol>
    {:else if !edita}<p class="mt-1 text-[13px] text-ink-faint">Nenhum comentário.</p>{/if}
</section>
