<script lang="ts">
    import { comArquivos, pedir } from './api';
    import { frase } from './recados.svelte';
    import { colados, emLevas, preparar, TUDO } from './arquivos';
    import type { Ficha } from './ficha.svelte';
    import Icone from './Icone.svelte';
    import { movimento } from './movimento.svelte';
    import { quadro } from './quadro.svelte';
    import { tamanho } from './texto';
    import Titulo from './Titulo.svelte';
    import { ui } from './ui.svelte';

    let { ficha }: { ficha: Ficha } = $props();
    let anexos = $derived(ficha.d?.anexos ?? []);
    let faltam = $state(0);
    let recusas = $state<string[]>([]);
    let campo: HTMLInputElement;

    export const escolher = () => campo.click();

    async function enviar(arquivos: File[]) {
        if (!arquivos.length || faltam) return;
        const x = await preparar(arquivos);
        recusas = x.recusas;
        faltam = x.aceitos.length;
        try {
            // Vão em levas, porque o servidor tem limite por envio. A pessoa escolhe quantos quiser.
            for (const leva of emLevas(x.aceitos)) {
                await pedir('POST', `api/tarefas/${ficha.id}/anexos`, comArquivos({}, leva));
                faltam -= leva.length;
            }
        } catch (e) {
            recusas = [...recusas, frase(e)];
        }
        faltam = 0;
        ficha.ler();
    }
    function colar(e: ClipboardEvent) {
        // Na conversa e no painel de devolução, o que se cola é de lá.
        if (ui.parte !== 'tarefa' || movimento.pendente?.id === ficha.id || ui.nova || !ficha.edita) return;
        const arquivos = colados(e);
        if (!arquivos.length) return;
        e.preventDefault();
        enviar(arquivos);
    }
</script>

<svelte:window onpaste={colar} />
<input bind:this={campo} type="file" multiple accept={TUDO} tabindex="-1" aria-label="Anexar arquivo" class="hidden"
       onchange={(e) => { enviar([...e.currentTarget.files ?? []]); e.currentTarget.value = ''; }}>

{#if anexos.length || faltam || recusas.length}
    <section>
        <Titulo icone="clipe">Anexos{#snippet ao_lado()}<span class="tabular text-[11px] text-ink-mute">{anexos.length || ''}</span>{/snippet}</Titulo>
        {#if anexos.length}
            <div class="mt-2.5 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                {#each anexos as a (a.id)}
                    <div class="group relative overflow-hidden rounded-control border border-line transition hover:border-brand">
                        <a href="api/anexos/{a.id}" target={a.imagem ? '_blank' : null} rel="noopener" class="block"
                           title="{a.nome} · {tamanho(a.tamanho)} · {quadro.nome(a.autor) ?? 'alguém'}">
                            <span class="flex h-[88px] items-center justify-center bg-chip text-ink-mute">
                                {#if a.imagem}<img src="api/anexos/{a.id}?min=1" alt="" loading="lazy" class="h-full w-full object-cover object-top">
                                {:else}<span class="h-[26px] w-[26px]"><Icone nome="documento" peso={1.3} /></span>{/if}</span>
                            <span class="block truncate px-2 py-1.5 text-[11.5px] text-ink-mute">{a.nome}</span></a>
                        {#if a.autor === quadro.eu.id && ficha.edita}
                            <button type="button" onclick={() => ficha.fazer('DELETE', `api/anexos/${a.id}`)} title="Remover anexo" aria-label="Remover {a.nome}"
                                    class="absolute right-1 top-1 flex h-6 w-6 max-md:h-9 max-md:w-9 items-center justify-center rounded-badge text-white md:opacity-0 transition focus:opacity-100 group-hover:opacity-100"
                                    style="background: rgb(0 0 0 / 0.55)"><span class="h-3 w-3"><Icone nome="lixo" peso={1.9} /></span></button>
                        {/if}
                    </div>
                {/each}
            </div>
        {/if}
        {#if faltam}<p role="status" class="mt-1.5 text-[12px] text-ink-mute">Enviando {faltam === 1 ? '1 arquivo' : `${faltam} arquivos`}…</p>{/if}
        {#each recusas as r (r)}<p role="alert" class="mt-1.5 text-[12px] leading-[1.45] text-crit break-words">{r}</p>{/each}
    </section>
{/if}
