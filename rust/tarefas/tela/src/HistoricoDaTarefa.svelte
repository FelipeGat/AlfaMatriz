<script lang="ts">
    import type { Ficha } from './ficha.svelte';
    import { quadro } from './quadro.svelte';
    import { data, dataEHora, diaEMes, diaInteiro, diaIso, hora } from './texto';
    import Titulo from './Titulo.svelte';

    let { ficha }: { ficha: Ficha } = $props();
    let tudo = $state(false);

    interface Fato { em: number; quem?: string; fez: string; sem: string; destaque?: string; nota?: string | null; mensagens?: number }

    /** Tudo o que aconteceu, da mais nova para a mais antiga. */
    let fatos = $derived.by((): Fato[] => {
        const { d, t } = ficha;
        if (!d || !t) return [];
        const aoAbrir = d.combinados.length ? d.combinados[0]!.de : t.combinado_para;
        const lista: Fato[] = [{
            em: t.criada_em, quem: quadro.nome(t.criada_por), fez: 'criou a tarefa', sem: 'Tarefa criada',
            nota: aoAbrir ? `Combinado com o cliente para ${diaInteiro(aoAbrir)}` : null,
        }];
        for (const c of d.combinados) {
            lista.push({
                em: c.em, quem: c.por,
                fez: c.para ? 'informou o prazo combinado com o cliente:' : 'tirou o prazo combinado com o cliente',
                sem: c.para ? 'Prazo combinado com o cliente:' : 'Sem prazo combinado com o cliente',
                destaque: c.para ? diaInteiro(c.para) : undefined,
            });
        }
        for (const e of d.eventos) {
            lista.push({
                em: e.em, quem: quadro.nome(e.por), fez: e.volta ? 'devolveu para' : 'mandou para', sem: e.volta ? 'Voltou para' : 'Foi para',
                destaque: e.etapa, nota: e.motivo,
            });
        }
        for (const x of d.testes) {
            lista.push({
                em: x.em, quem: quadro.nome(x.por), fez: x.aprovado ? 'aprovou o teste' : 'reprovou o teste',
                sem: x.aprovado ? 'Teste aprovado' : 'Teste reprovado', nota: x.notas,
            });
        }
        for (const c of d.comentarios) lista.push({ em: c.em, quem: quadro.nome(c.autor), fez: 'escreveu na conversa', sem: 'Mensagem na conversa', mensagens: 1 });
        const saida: Fato[] = [];
        for (const f of lista.sort((a, b) => a.em - b.em)) {
            const ultima = saida.at(-1);
            // Várias mensagens seguidas da mesma pessoa são um fato só.
            if (f.mensagens && ultima?.mensagens && ultima.quem === f.quem) {
                const n = ultima.mensagens + 1;
                saida[saida.length - 1] = { ...f, mensagens: n, fez: `escreveu ${n} vezes na conversa` };
            } else saida.push(f);
        }
        return saida.reverse();
    });
    let ano = $derived(diaIso(quadro.agora).slice(0, 4));
    const quando = (em: number) => (diaIso(em).startsWith(ano) ? `${diaEMes(diaIso(em))} ${hora(em)}` : data(em));
</script>

<section>
    <Titulo icone="relogio">Histórico</Titulo>
    <ol class="mt-2.5">
        {#each tudo ? fatos : fatos.slice(0, 6) as f, i (i)}
            <li class="relative grid grid-cols-[22px_minmax(0,1fr)_auto] gap-x-2.5 pb-[5px] text-[12.5px] leading-[22px] text-ink-mute">
                <span class="flex justify-center pt-[7px]" aria-hidden="true">
                    <span class="z-[1] h-2 w-2 rounded-full border-2" style={i ? 'border-color: rgb(var(--ink-faint)); background: rgb(var(--panel))' : 'border-color: rgb(var(--brand)); background: rgb(var(--brand))'}></span>
                    {#if i < fatos.length - 1}<span class="absolute bottom-[-9px] top-[13px] w-px bg-rule"></span>{/if}</span>
                <span class="min-w-0 break-words">
                    {#if f.quem}<span class="font-medium text-ink">{f.quem}</span> {f.fez}{:else}{f.sem}{/if}
                    {#if f.destaque}<span class="font-medium text-ink">{f.destaque}</span>{/if}
                    {#if f.nota}<span class="block leading-[1.45] text-ink-dim whitespace-pre-wrap">{f.nota}</span>{/if}</span>
                <time class="whitespace-nowrap text-[12px] text-ink-faint tabular" title={dataEHora(f.em)}>{quando(f.em)}</time>
            </li>
        {/each}
    </ol>
    {#if fatos.length > 6}
        <button type="button" onclick={() => (tudo = !tudo)} class="mt-1 pl-8 max-md:min-h-11 text-[12px] font-medium text-ink-dim transition hover:text-ink">{tudo ? 'Mostrar menos' : `Ver mais ${fatos.length - 6}`}</button>
    {/if}
</section>
