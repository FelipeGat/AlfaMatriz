<script lang="ts">
    import Icone, { type Desenho } from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import { quadro } from '../quadro.svelte';
    import Realce from '../Realce.svelte';
    import { acha, achatar, duracaoLonga, nomeCurto, plural } from '../texto';
    import { arrasto } from './arrasto.svelte';
    import Estagios from './Estagios.svelte';
    import { funil, PERDIDO } from './estado.svelte';
    import { reais } from './formato';
    import Tempo from './Tempo.svelte';
    import type { Lead } from './tipos';

    let { lead: l }: { lead: Lead } = $props();
    let sistema = $derived(quadro.sistema(l.sistema));
    let movendo = $derived(funil.menu === l.id);
    /** A busca também olha o que o card não mostra: aí ele diz onde achou. */
    let achado = $derived.by(() => {
        if (!funil.termo) return null;
        const alvo = funil.termo.toLowerCase();
        const tem = (t: string | null) => !!t?.toLowerCase().includes(alvo);
        return tem(l.observacoes) ? 'nas observações' : tem(l.email) || tem(l.telefone) ? 'no contato' : l.cpf_cnpj && acha(achatar(`${l.cpf_cnpj}\n${l.cpf_cnpj.replace(/\W/g, '')}`), achatar(funil.termo)) ? 'no CPF ou CNPJ' : tem(l.vendedor) ? 'no vendedor' : null;
    });
    let inicio = { x: 0, y: 0 };
    function clicar(e: MouseEvent) {
        // Selecionar texto e soltar um arrasto também acabam em clique.
        if (arrasto.acabouDeSoltar || (e.detail && Math.hypot(e.clientX - inicio.x, e.clientY - inicio.y) >= 4)) return;
        funil.abrir(l.id);
    }
</script>

{#snippet contagem(icone: Desenho, n: number, titulo: string)}
    <span class="shrink-0 flex items-center gap-1 tabular text-[11.5px] text-ink-mute" title={titulo}><span class="h-3 w-3"><Icone nome={icone} peso={1.8} /></span>{n}</span>
{/snippet}

<!-- svelte-ignore a11y_click_events_have_key_events, a11y_no_noninteractive_element_interactions -->
<article data-lead={l.id} onclick={clicar} onpointerdown={(e) => (inicio = { x: e.clientX, y: e.clientY })} data-acabou-de-mudar={funil.mudaram.has(l.id) ? '' : null}
         class="rounded-[5px] p-[10px] cursor-pointer border border-line bg-card-quadro shadow-card transition-colors hover:border-btn-line has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-brand">
    <div class="flex items-start gap-2">
        <h3 class="min-w-0 flex-1 text-[13.5px] font-medium leading-[1.35]"><button type="button" title={l.nome} class="line-clamp-2 text-left [overflow-wrap:anywhere] focus-visible:outline-none"><Realce texto={l.nome} termo={funil.termo} /></button></h3>
        <Tempo lead={l} />
    </div>
    <div class="mt-1.5 flex items-center gap-1.5 text-[12px] text-ink-dim">
        {#if sistema}<Marca {sistema} />{/if}
        <span class="min-w-0 truncate"><Realce texto={[sistema?.nome ?? funil.interesse(l.interesse), l.origem].filter(Boolean).join(' · ')} termo={funil.termo} /></span>
    </div>
    <div class="mt-2 flex items-baseline gap-2">
        {#if l.valor !== null}<strong class="shrink-0 max-w-full truncate font-display tabular text-[15px] font-semibold tracking-[-0.01em]">{reais(l.valor)}</strong>{:else}<span class="shrink-0 text-[12px] text-ink-faint">Sem valor</span>{/if}
        <span class="ml-auto min-w-0 truncate text-[12px] text-ink-mute" title={l.revenda_nome}><Realce texto={l.revenda_nome ?? 'Venda direta'} termo={funil.termo} /></span>
    </div>
    {#if l.estagio === PERDIDO}
        <p class="mt-2 rounded-tile px-2 py-1.5 text-[12px] font-medium text-crit bg-crit-tint">{funil.motivo(l.motivo_perda)}</p>
    {:else if l.proximo_passo}
        <p class="mt-2 flex items-start gap-1.5 rounded-tile bg-chip px-2 py-1.5 text-[12px] leading-[1.4]" title={l.proximo_passo}>
            <span class="mt-[3px] h-2.5 w-2.5 shrink-0 text-brand-text"><Icone nome="proxima" peso={2.6} /></span><span class="sr-only">Próximo passo:</span>
            <span class="min-w-0 line-clamp-2 [overflow-wrap:anywhere]"><Realce texto={l.proximo_passo} termo={funil.termo} /></span></p>
    {/if}
    {#if achado}<p data-achado class="mt-1.5 flex items-center gap-1.5 text-[12px] text-brand-text"><span class="h-3 w-3 shrink-0"><Icone nome="busca" peso={1.9} /></span>Achado {achado}</p>{/if}
    <div class="mt-2 flex min-h-[24px] items-center gap-2.5 border-t border-rule pt-2">
        {#if l.vendedor}<span class="min-w-0 truncate text-[11.5px] text-ink-mute" title="Vendedor: {l.vendedor}">{nomeCurto(l.vendedor)}</span>{/if}
        {#if l.comentarios}{@render contagem('balao', l.comentarios, `${plural(l.comentarios, 'comentário', 'comentários')}, o último há ${duracaoLonga(quadro.agora - (l.ultima_conversa ?? quadro.agora))}`)}{/if}
        {#if l.anexos}{@render contagem('clipe', l.anexos, plural(l.anexos, 'anexo', 'anexos'))}{/if}
        {#if quadro.eu.funil.editar}
            <button type="button" onclick={(e) => { e.stopPropagation(); funil.menu = movendo ? null : l.id; }} aria-expanded={movendo} aria-label="Mover {l.nome}"
                    class="ml-auto -mr-2 shrink-0 h-6 max-md:h-11 max-md:-my-1.5 px-2 inline-flex items-center gap-1 rounded-badge text-[12px] font-medium transition hover:bg-chip hover:text-ink {movendo ? 'bg-chip text-ink' : 'text-ink-dim'}">Mover<span class="h-2.5 w-2.5 {movendo ? 'rotate-180' : ''}"><Icone nome="seta" peso={2.2} /></span></button>
        {/if}
    </div>
    {#if movendo}<!-- svelte-ignore a11y_no_static_element_interactions --><div class="mt-2 border-t border-rule pt-2 cursor-default" onclick={(e) => e.stopPropagation()}><Estagios lead={l} /></div>{/if}
</article>
