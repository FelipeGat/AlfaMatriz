<script lang="ts">
    import { comArquivos, pedir } from '../api';
    import { colados, emLevas, preparar, TUDO } from '../arquivos';
    import Icone from '../Icone.svelte';
    import { frase } from '../recados.svelte';
    import { dataEHora, tamanho } from '../texto';
    import { ui } from '../ui.svelte';
    import { funil } from './estado.svelte';
    import type { Anexo } from './tipos';

    let { id, anexos, edita }: { id: number; anexos: Anexo[]; edita: boolean } = $props();
    let faltam = $state(0);
    let recusas = $state<string[]>([]);
    /** O que a pessoa pediu para remover, esperando ela confirmar. */
    let removendo = $state<number | null>(null);
    let secao: HTMLElement;

    async function enviar(arquivos: File[]) {
        if (!arquivos.length || faltam) return;
        const x = await preparar(arquivos);
        recusas = x.recusas;
        faltam = x.aceitos.length;
        try {
            // Vão em levas, porque o servidor tem limite por envio.
            for (const leva of emLevas(x.aceitos)) {
                await pedir('POST', `api/funil/${id}/anexos`, comArquivos({}, leva));
                faltam -= leva.length;
            }
        } catch (e) {
            recusas = [...recusas, frase(e)];
        }
        faltam = 0;
        funil.carregar();
    }
    function colar(e: ClipboardEvent) {
        // Com outra janela por cima, o que se cola é de lá.
        if (!edita || secao.closest('dialog')?.id !== ui.janelas.at(-1)) return;
        const arquivos = colados(e);
        if (!arquivos.length) return;
        e.preventDefault();
        enviar(arquivos);
    }
    async function remover(a: Anexo) {
        await funil.mandar('DELETE', `/anexos/${a.id}`);
        removendo = null;
    }
</script>

<svelte:window onpaste={colar} />
<section bind:this={secao}>
    <div class="flex items-center gap-2">
        <h3 class="text-[13px] font-semibold">Anexos</h3><span class="tabular text-[12px] text-ink-mute">{anexos.length || ''}</span>
        {#if edita}
            <label title="Imagem, PDF ou planilha. Print cola com Ctrl+V." class="ml-auto inline-flex h-7 max-md:h-11 cursor-pointer items-center gap-1.5 rounded-control bg-chip px-2.5 text-[12.5px] font-medium text-ink-dim transition hover:text-ink focus-within:ring-2 focus-within:ring-brand">
                <span class="h-3.5 w-3.5"><Icone nome="clipe" peso={1.7} /></span>Anexar
                <input type="file" multiple accept={TUDO} aria-label="Anexar arquivo" class="sr-only" onchange={(e) => { enviar([...e.currentTarget.files ?? []]); e.currentTarget.value = ''; }}></label>
        {/if}
    </div>
    {#if anexos.length}
        <ul class="mt-2 rounded-lg border border-line overflow-hidden divide-y divide-rule">
            {#each anexos as a (a.id)}
                <li class="flex items-center gap-2.5 px-2.5 py-1.5 min-h-[44px]">
                    <span class="h-8 w-8 shrink-0 flex items-center justify-center overflow-hidden rounded-badge bg-chip text-ink-mute">{#if a.imagem}<img src="api/funil/anexos/{a.id}" alt="" loading="lazy" class="h-full w-full object-cover">{:else}<span class="h-4 w-4"><Icone nome="documento" peso={1.5} /></span>{/if}</span>
                    <a href="api/funil/anexos/{a.id}" target={a.imagem ? '_blank' : null} rel="noopener" class="min-w-0 flex-1 max-md:py-1.5 hover:text-brand-text" title={a.nome}>
                        <span class="block truncate text-[13px] font-medium">{a.nome}</span>
                        <span class="block truncate text-[12px] text-ink-mute">{tamanho(a.tamanho)} · {a.autor ?? 'alguém'}, {dataEHora(a.em)}</span></a>
                    {#if edita}
                        {#if removendo === a.id}
                            <button type="button" onclick={() => (removendo = null)} class="shrink-0 h-7 max-md:h-11 px-2 text-[12.5px] text-ink-dim hover:text-ink">Voltar</button>
                            <button type="button" onclick={() => remover(a)} class="shrink-0 h-7 max-md:h-11 px-2.5 rounded-control border border-crit text-[12.5px] font-semibold text-crit hover:bg-crit-tint">Remover</button>
                        {:else}<button type="button" onclick={() => (removendo = a.id)} aria-label="Remover {a.nome}" title="Remover" class="shrink-0 h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute transition hover:bg-chip hover:text-crit"><span class="h-4 w-4"><Icone nome="lixo" peso={1.7} /></span></button>{/if}
                    {/if}
                </li>
            {/each}
        </ul>
    {:else if !faltam}<p class="mt-1 text-[13px] text-ink-faint">Nenhum arquivo.</p>{/if}
    {#if faltam}<p role="status" class="mt-1.5 text-[12.5px] text-ink-mute">Enviando {faltam === 1 ? '1 arquivo' : `${faltam} arquivos`}…</p>{/if}
    {#each recusas as r (r)}<p role="alert" class="mt-1.5 text-[12.5px] leading-[1.45] text-crit break-words">{r}</p>{/each}
</section>
