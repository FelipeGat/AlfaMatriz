<script lang="ts">
    import { comArquivos, pedir } from '../api';
    import { emLevas, preparar } from '../arquivos';
    import Secao from '../carteira/Secao.svelte';
    import Icone from '../Icone.svelte';
    import { frase } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { dataEHora, tamanho } from '../texto';
    import type { Lista } from './lancamentos.svelte';
    import type { Anexo } from './tipos';

    let { lista, id, anexos, eu }: { lista: Lista; id: number; anexos: Anexo[]; eu: { incluir: boolean; excluir: boolean; baixar: boolean } } = $props();
    let faltam = $state(0);
    let recusas = $state<string[]>([]);
    let removendo = $state<number | null>(null);

    async function enviar(arquivos: File[], tipo: Anexo['tipo']) {
        if (!arquivos.length || faltam) return;
        const x = await preparar(arquivos, [], { aceite: '.pdf' });
        recusas = x.recusas.map((r) => r.replace('não é de um tipo aceito', 'não é PDF'));
        faltam = x.aceitos.length;
        try {
            // Vão em levas, porque o servidor tem limite por envio.
            for (const leva of emLevas(x.aceitos)) {
                await pedir('POST', `api/${lista.modo.tela}/${id}/anexos`, comArquivos({ tipo }, leva));
                faltam -= leva.length;
            }
        } catch (e) {
            recusas = [...recusas, frase(e)];
        }
        faltam = 0;
        lista.carregar();
    }
    async function remover(a: Anexo) {
        await lista.mandar('DELETE', `anexos/${a.id}`);
        removendo = null;
    }
</script>

{#snippet miolo(a: Anexo)}<span class="block truncate text-[13px] font-medium" title={a.nome}>{a.nome}</span><span class="block truncate text-[12px] text-ink-mute">{tamanho(a.tamanho)}{a.em ? ` · ${dataEHora(a.em)}` : ''}</span>{/snippet}

<Secao titulo="Nota fiscal e boleto">
    {#if anexos.length}
        <ul class="mb-2 rounded-lg border border-line overflow-hidden divide-y divide-rule">
            {#each anexos as a (a.id)}
                <li class="flex items-center gap-2.5 px-2.5 py-1.5 min-h-[44px]">
                    <span class="h-8 w-8 shrink-0 flex items-center justify-center rounded-badge bg-chip text-ink-mute"><span class="h-4 w-4"><Icone nome="documento" peso={1.5} /></span></span>
                    {#if eu.baixar}<a href="api/{lista.modo.tela}/anexos/{a.id}" class="min-w-0 flex-1 max-md:py-1.5 hover:text-brand-text">{@render miolo(a)}</a>{:else}<div class="min-w-0 flex-1">{@render miolo(a)}</div>{/if}
                    <Selo>{a.tipo === 'nf' ? 'Nota fiscal' : 'Boleto'}</Selo>
                    {#if eu.excluir}
                        {#if removendo === a.id}
                            <button type="button" onclick={() => (removendo = null)} class="shrink-0 h-7 max-md:h-11 px-2 text-[12.5px] text-ink-dim hover:text-ink">Voltar</button>
                            <button type="button" onclick={() => remover(a)} class="shrink-0 h-7 max-md:h-11 px-2.5 rounded-control border border-crit text-[12.5px] font-semibold text-crit hover:bg-crit-tint">Remover</button>
                        {:else}<button type="button" onclick={() => (removendo = a.id)} aria-label="Remover {a.nome}" title="Remover" class="shrink-0 h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute transition hover:bg-chip hover:text-crit"><span class="h-4 w-4"><Icone nome="lixo" peso={1.7} /></span></button>{/if}
                    {/if}
                </li>
            {/each}
        </ul>
    {:else if !eu.incluir}<p class="text-[13px] text-ink-mute">Nenhum arquivo.</p>{/if}
    {#if eu.incluir}
        <div class="flex flex-wrap items-center gap-2">
            {#each [['nf', 'Anexar nota fiscal'], ['boleto', 'Anexar boleto']] as const as [tipo, nome] (tipo)}
                <label class="inline-flex h-8 max-md:h-11 cursor-pointer items-center gap-1.5 rounded-control bg-chip px-2.5 text-[12.5px] font-medium text-ink-dim transition hover:text-ink focus-within:ring-2 focus-within:ring-brand">
                    <span class="h-3.5 w-3.5"><Icone nome="clipe" peso={1.7} /></span>{nome}<input type="file" multiple accept=".pdf" class="sr-only" onchange={(e) => { enviar([...e.currentTarget.files ?? []], tipo); e.currentTarget.value = ''; }}></label>
            {/each}
            <span class="text-[12.5px] text-ink-mute">Só PDF, até 12 MB.</span>
        </div>
    {/if}
    {#if faltam}<p role="status" class="mt-1.5 text-[12.5px] text-ink-mute">Enviando {faltam === 1 ? '1 arquivo' : `${faltam} arquivos`}…</p>{/if}
    {#each recusas as r (r)}<p role="alert" class="mt-1.5 text-[12.5px] leading-[1.45] text-crit break-words">{r}</p>{/each}
</Secao>
