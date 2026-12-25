<script lang="ts">
    import { tick } from 'svelte';
    import { comLinks } from '../texto';
    /** Um texto que se lê como texto e, clicado, vira campo. Grava ao sair; recusado, continua aberto. */
    let { valor, salvar, rotulo, convite = '', maximo, linha = false, edita, classe }: {
        valor: string | null; salvar: (v: string | null) => Promise<boolean>; rotulo: string; convite?: string; maximo: number;
        /** De uma linha só, e nunca vazio. */
        linha?: boolean;
        edita: boolean; classe: string;
    } = $props();
    let aberto = $state(false);
    let texto = $state('');
    let caixa = $state<HTMLTextAreaElement>();
    let gravando = false;

    function ajustar() {
        if (!caixa) return;
        caixa.style.height = 'auto';
        caixa.style.height = `${caixa.scrollHeight + 2}px`;
    }
    async function abrir(e: Event) {
        // Quem está selecionando um trecho, ou seguindo um link, não quer editar.
        if (!edita || String(getSelection()) || (e.target as Element).closest('a')) return;
        texto = valor ?? '';
        aberto = true;
        await tick();
        ajustar();
        caixa?.focus();
        caixa?.setSelectionRange(texto.length, texto.length);
    }
    async function gravar() {
        if (!aberto || gravando) return;
        const novo = texto.trim();
        if (novo === (valor ?? '') || (linha && !novo)) return void (aberto = false);
        gravando = true;
        if (await salvar(novo || null)) aberto = false;
        gravando = false;
    }
    function teclar(e: KeyboardEvent) {
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            aberto = false;
        } else if (e.key === 'Enter' && !e.isComposing && (linha || e.metaKey || e.ctrlKey)) {
            e.preventDefault();
            caixa?.blur();
        }
    }
</script>

{#if aberto}
    <textarea bind:this={caixa} bind:value={texto} rows={linha ? 1 : 2} maxlength={maximo} aria-label={rotulo} oninput={ajustar} onkeydown={teclar} onblur={gravar}
              class="-mx-[9px] block w-[calc(100%+18px)] resize-none overflow-hidden rounded-control border-line bg-input px-2 py-1 {classe}"></textarea>
{:else}
    <!-- svelte-ignore a11y_no_noninteractive_tabindex, a11y_no_static_element_interactions -->
    <div role={edita ? 'button' : undefined} tabindex={edita ? 0 : undefined} aria-label={edita ? `${rotulo}: ${valor ?? 'vazio'}. Editar` : undefined} title={edita ? 'Clique para editar' : undefined} onclick={abrir}
         onkeydown={(e) => { if (e.key === 'Enter' && e.target === e.currentTarget) { e.preventDefault(); abrir(e); } }}
         class="-mx-[9px] rounded-control border border-transparent px-2 py-1 whitespace-pre-wrap [overflow-wrap:anywhere] {classe} {valor ? '' : '!text-ink-faint'} {edita ? 'cursor-text transition hover:bg-chip' : ''}"
         >{#each valor ? comLinks(valor) : [{ texto: edita ? convite : '—', url: null }] as x, i (i)}{#if x.url}<a href={x.url} target="_blank" rel="noopener noreferrer" class="text-brand-text underline underline-offset-2">{x.texto}</a>{:else}{x.texto}{/if}{/each}</div>
{/if}
