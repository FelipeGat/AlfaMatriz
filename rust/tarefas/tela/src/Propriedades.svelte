<script lang="ts">
    import type { Ficha } from './ficha.svelte';
    import OpcoesDeSistema from './OpcoesDeSistema.svelte';
    import Propriedade from './Propriedade.svelte';
    import { quadro } from './quadro.svelte';
    import { temPortoes } from './regras';
    import { dataEHora, diaInteiro, duracaoLonga, PRIORIDADES, TIPOS } from './texto';

    let { ficha }: { ficha: Ficha } = $props();
    let t = $derived(ficha.t!);
    let d = $derived(ficha.d);
    let tria = $derived(ficha.edita && quadro.eu.triar);
    let poePrazo = $derived(ficha.edita && (quadro.eu.triar || t.responsavel === quadro.eu.id));
    let responsavel = $derived(quadro.nome(t.responsavel));
    let sistema = $derived(quadro.sistema(t.sistema));
    let examinador = $derived(t.etapa === 'em_revisao' && temPortoes(t.tipo) ? quadro.nome(t.apontado) : undefined);
    let quando = $derived(d?.defeito_quando?.slice(0, 16) ?? '');
    const BARRAS = { baixa: 1, media: 2, alta: 3, critica: 3, nao_definida: 0 } as const;
    let barras = $derived(BARRAS[t.prioridade]);
    let cor = $derived(PRIORIDADES[t.prioridade].cor ?? 'ink-mute');
    // Quem saiu do time continua na lista desta tarefa, senão o campo mostraria outra pessoa.
    let pessoas = $derived([...quadro.pessoas.values()].filter((p) => p.escolhivel || p.id === t.responsavel));
    let sistemas = $derived([...quadro.sistemas.values()].filter((s) => s.ativo || s.id === t.sistema));
    let ha = $derived(duracaoLonga(quadro.agora - t.entrou_em));

    const LISTA = 'absolute inset-0 h-full w-full cursor-pointer opacity-0';
    const LINHA = 'h-[30px] w-full min-w-0 truncate !border-0 !bg-transparent p-0 text-[13px] max-md:text-[16px] font-medium focus:!ring-0';
    const numero = (v: string) => (v ? Number(v) : null);

    /** Recusado, o campo volta ao que está gravado. */
    async function salvar(el: HTMLInputElement | HTMLSelectElement, campo: string, valor: unknown, gravado: string) {
        if (!await ficha.salvar({ [campo]: valor })) el.value = gravado;
    }
</script>

{#snippet dia(campo: 'prazo' | 'combinado_para', rotulo: string)}
    <!-- O ano incompleto ("0002") chega como mudança a cada tecla: só grava data de verdade. -->
    <input type="date" value={t[campo] ?? ''} aria-label={rotulo} onclick={(e) => e.currentTarget.showPicker?.()}
           onchange={(e) => { if (e.currentTarget.value > '2000') salvar(e.currentTarget, campo, e.currentTarget.value, t[campo] ?? ''); }}
           onblur={(e) => { if (!e.currentTarget.value && t[campo]) salvar(e.currentTarget, campo, null, t[campo]); }}
           onkeydown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); } }}
           class="absolute inset-0 h-full w-full cursor-pointer px-2 py-0 text-[13px] opacity-0 focus:opacity-100">
{/snippet}
{#snippet linha(campo: 'pedido_por' | 'defeito_quem' | 'conversa_t3', rotulo: string, exemplo: string)}
    {#if ficha.edita}
        <input type="text" value={d?.[campo] ?? ''} maxlength="255" aria-label={rotulo} placeholder={exemplo} title={d?.[campo]} disabled={!d}
               onkeydown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); } }}
               onchange={(e) => salvar(e.currentTarget, campo, e.currentTarget.value.trim() || null, d?.[campo] ?? '')} class={LINHA}>
    {:else}<span class="min-w-0 break-words">{d?.[campo] ?? '—'}</span>{/if}
{/snippet}

<div class="grid sm:grid-cols-2 gap-x-6">
    <Propriedade rotulo="Responsável" vazio={!responsavel} editavel={tria}>
        {#if responsavel}
            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-brand text-[10px] font-bold text-on-brand" aria-hidden="true">{responsavel[0]!.toUpperCase()}</span>
            <span class="truncate">{responsavel}</span>
        {:else}{tria ? 'Escolher' : 'A definir'}{/if}
        {#if tria}
            <select value={String(t.responsavel ?? '')} aria-label="Responsável" class={LISTA}
                    onchange={(e) => salvar(e.currentTarget, 'responsavel', numero(e.currentTarget.value), String(t.responsavel ?? ''))}>
                <option value="">Ninguém</option>
                {#each pessoas as p (p.id)}<option value={String(p.id)}>{p.nome}</option>{/each}
            </select>
        {/if}
    </Propriedade>
    {#if examinador}<Propriedade rotulo="Quem revisa"><span class="truncate">{examinador}</span></Propriedade>{/if}
    <Propriedade rotulo="Prioridade" vazio={!barras} editavel={tria}>
        {#if barras}
            <span class="flex h-3 items-end gap-0.5" aria-hidden="true">
                {#each [5, 8.5, 12] as altura, i (altura)}<span class="w-[3px] rounded-[1px]" style="height: {altura}px; background: {i < barras ? `rgb(var(--${cor}))` : 'var(--rule-strong)'}"></span>{/each}
            </span>{PRIORIDADES[t.prioridade].rotulo}
        {:else}{tria ? 'Definir' : 'A definir'}{/if}
        {#if tria}
            <select value={t.prioridade} aria-label="Prioridade" class={LISTA} onchange={(e) => salvar(e.currentTarget, 'prioridade', e.currentTarget.value, t.prioridade)}>
                {#each Object.entries(PRIORIDADES) as [chave, { rotulo }] (chave)}<option value={chave}>{rotulo}</option>{/each}
            </select>
        {/if}
    </Propriedade>
    <Propriedade rotulo="Sistema" vazio={!sistema} editavel={ficha.edita}>
        <span class="truncate">{sistema?.nome ?? (ficha.edita ? 'Escolher' : 'Nenhum')}</span>
        {#if ficha.edita}
            <select value={String(t.sistema ?? '')} aria-label="Sistema" class={LISTA}
                    onchange={(e) => salvar(e.currentTarget, 'sistema', numero(e.currentTarget.value), String(t.sistema ?? ''))}>
                <option value="">Nenhum</option>
                <OpcoesDeSistema {sistemas} />
            </select>
        {/if}
    </Propriedade>
    <Propriedade rotulo="Tipo" editavel={ficha.edita} dica="Operacional fecha direto, sem passar pelos portões.">
        {TIPOS[t.tipo]}
        {#if ficha.edita}
            <select value={t.tipo} aria-label="Tipo" class={LISTA} onchange={(e) => salvar(e.currentTarget, 'tipo', e.currentTarget.value, t.tipo)}>
                {#each Object.entries(TIPOS) as [chave, rotulo] (chave)}<option value={chave}>{rotulo}</option>{/each}
            </select>
        {/if}
    </Propriedade>
    {#if t.tipo === 'bug'}
        <Propriedade rotulo="Quem" editavel={ficha.edita} dica="Cliente, aluno ou academia que foi afetado">{@render linha('defeito_quem', 'Quem foi afetado', 'Cliente ou aluno')}</Propriedade>
        <Propriedade rotulo="Quando" editavel={ficha.edita}>
            <input type="datetime-local" value={quando} aria-label="Quando aconteceu" disabled={!d || !ficha.edita}
                   onkeydown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); } }}
                   onblur={(e) => { if (e.currentTarget.value !== quando) salvar(e.currentTarget, 'defeito_quando', e.currentTarget.value || null, quando); }}
                   class={LINHA}>
        </Propriedade>
    {:else}
        <Propriedade rotulo="Quem pediu" editavel={ficha.edita}>{@render linha('pedido_por', 'Quem pediu', 'Informar')}</Propriedade>
    {/if}
    {#if poePrazo || t.prazo}
        <Propriedade rotulo="Prazo" vazio={!t.prazo} editavel={poePrazo} dica="Com prazo, a tarefa aparece na Agenda.">
            {t.prazo ? diaInteiro(t.prazo) : 'Definir data'}{#if poePrazo}{@render dia('prazo', 'Prazo')}{/if}
        </Propriedade>
    {/if}
    <Propriedade rotulo="Com o cliente" vazio={!t.combinado_para} editavel={ficha.edita} dica="Prazo combinado com o cliente">
        {t.combinado_para ? diaInteiro(t.combinado_para) : t.tem_cliente || !ficha.edita ? 'Sem prazo' : 'Informar prazo'}
        {#if ficha.edita}{@render dia('combinado_para', 'Prazo combinado com o cliente')}{/if}
    </Propriedade>
    {#if d?.conversa_t3 !== undefined}
        <Propriedade rotulo="Link do T3" editavel={ficha.edita} dica="Só você vê. É para onde o botão Abrir no T3 leva.">{@render linha('conversa_t3', 'Link do T3 desta tarefa', 'Colar o link')}</Propriedade>
    {/if}
    <Propriedade rotulo={ficha.encerrada ? 'Encerrada em' : 'Nesta etapa'} dica="{quadro.etapa(t.etapa).rotulo} desde {dataEHora(t.entrou_em)}">
        <span class="font-normal text-ink-dim">{ficha.encerrada ? dataEHora(t.entrou_em) : ha === 'agora' ? 'Desde agora' : `Há ${ha}`}</span>
    </Propriedade>
    {#if t.versao}<Propriedade rotulo="Versão"><span class="truncate font-mono text-[12px]" title={t.versao}>{t.versao}</span></Propriedade>{/if}
</div>
{#if ficha.edita && !quadro.eu.triar}
    <p class="mt-2 text-[12px] leading-[1.45] text-ink-faint">{poePrazo ? 'Prioridade e responsável são definidos na triagem. O prazo é seu.' : 'Prioridade, responsável e prazo são definidos na triagem.'}</p>
{/if}
