<script lang="ts">
    import { tick } from 'svelte';
    import type { Ficha } from './ficha.svelte';
    import { partesDoErro, tituloLegivel } from './texto';

    let { ficha }: { ficha: Ficha } = $props();
    let t = $derived(ficha.t!);
    let campo = $state<'titulo' | 'resumo' | null>(null);
    let texto = $state('');
    let caixa = $state<HTMLTextAreaElement>();
    let gravando = false;

    let partes = $derived(partesDoErro(t.resumo ?? ''));
    let convite = $derived(t.tipo === 'bug' ? 'Escreva aqui o que aconteceu…' : 'Escreva aqui o que precisa ser feito…');

    function ajustar() {
        if (!caixa) return;
        caixa.style.height = 'auto';
        caixa.style.height = `${caixa.scrollHeight + 2}px`;
    }
    async function editar(qual: 'titulo' | 'resumo') {
        // Quem está selecionando um trecho para copiar não quer editar.
        if (!ficha.edita || String(getSelection())) return;
        campo = qual;
        texto = t[qual] ?? '';
        await tick();
        ajustar();
        caixa?.focus();
        caixa?.setSelectionRange(texto.length, texto.length);
    }
    async function gravar() {
        if (!campo || gravando) return;
        const novo = texto.trim();
        if (novo === (t[campo] ?? '') || (campo === 'titulo' && !novo)) {
            campo = null;
            return;
        }
        gravando = true;
        // Recusado, o texto continua aberto: ninguém redigita.
        if (await ficha.salvar({ [campo]: novo || null })) campo = null;
        gravando = false;
    }
    function teclar(e: KeyboardEvent) {
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            campo = null;
        } else if (e.key === 'Enter' && !e.isComposing && (campo === 'titulo' || e.metaKey || e.ctrlKey)) {
            e.preventDefault();
            caixa?.blur();
        }
    }
    const abrir = (qual: 'titulo' | 'resumo') => ({
        role: ficha.edita ? 'button' : undefined,
        tabindex: ficha.edita ? 0 : undefined,
        title: ficha.edita ? 'Clique para editar' : undefined,
        onclick: (e: MouseEvent) => { if (!(e.target as Element).closest('a')) editar(qual); },
        onkeydown: (e: KeyboardEvent) => { if (e.key === 'Enter' && e.target === e.currentTarget) { e.preventDefault(); editar(qual); } },
    });
    const mao = $derived(ficha.edita ? 'cursor-text transition hover:bg-chip' : '');
    const FONTE = 'font-display text-[19px] sm:text-[21px] font-semibold leading-[1.28] tracking-[-0.01em]';
</script>

<div>
    {#if campo === 'titulo'}
        <textarea bind:this={caixa} bind:value={texto} rows="1" maxlength="255" aria-label="Título" oninput={ajustar} onkeydown={teclar} onblur={gravar}
                  class="-mx-2 block w-[calc(100%+1rem)] resize-none overflow-hidden rounded-control border-line bg-input px-2 py-0.5 {FONTE}"></textarea>
    {:else}
        <!-- svelte-ignore a11y_no_noninteractive_tabindex -->
        <h2 {...abrir('titulo')} data-titulo class="-mx-2 rounded-control px-2 py-0.5 break-words {FONTE} {mao}">{tituloLegivel(t.titulo)}</h2>
    {/if}
    {#if campo === 'resumo'}
        <textarea bind:this={caixa} bind:value={texto} rows="3" maxlength="500" aria-label={t.tipo === 'bug' ? 'O que aconteceu' : 'O que precisa ser feito'}
                  placeholder={t.tipo === 'bug' ? 'Descreva o que aconteceu, o que deveria ter acontecido e a mensagem de erro, se houve…' : convite}
                  oninput={ajustar} onkeydown={teclar} onblur={gravar}
                  class="-mx-2 mt-2 block w-[calc(100%+1rem)] resize-none overflow-hidden rounded-control border-line bg-input px-2 py-1 text-[14px] max-md:text-[16px] leading-[1.6]"></textarea>
    {:else if t.resumo || ficha.edita}
        <!-- svelte-ignore a11y_no_static_element_interactions -->
        <div {...abrir('resumo')} data-resumo class="-mx-2 mt-2 rounded-control px-2 py-1 text-[14px] leading-[1.6] text-ink-dim break-words {mao}">
            {#if !t.resumo}
                <p class="text-ink-faint">{convite}</p>
            {:else if partes}
                <p class="whitespace-pre-wrap">{partes.antes}</p>
                <div class="my-2.5 rounded-control border border-line bg-canvas px-[13px] py-[11px] font-mono text-[12px] leading-[1.55] text-ink">
                    <p class="text-crit">{partes.erro}</p>
                    {#if partes.comando}<p>{partes.comando}</p>{/if}
                </div>
                {#if partes.depois}<p class="text-[12.5px] text-ink-faint">{partes.depois}</p>{/if}
            {:else}
                <p class="whitespace-pre-wrap">{t.resumo}</p>
            {/if}
        </div>
    {/if}
    {#if ficha.d?.detalhes}<p class="mt-2 text-[13px] leading-[1.6] whitespace-pre-wrap break-words text-ink-dim">{ficha.d.detalhes}</p>{/if}
</div>
