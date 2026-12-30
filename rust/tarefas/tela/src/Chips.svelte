<script lang="ts">
    import { filtros, naSituacao, type Situacao } from './filtros.svelte';
    import Icone, { type Desenho } from './Icone.svelte';
    import { quadro } from './quadro.svelte';
    import { ui } from './ui.svelte';

    // As contagens são do quadro inteiro, e não do recorte: fila que encolhe com o filtro mente.
    const CHIPS: { chave: Situacao; rotulo: string; icone: Desenho; cor: string; titulo: string }[] = [
        { chave: 'esperando_mim', rotulo: 'p/ você', icone: 'duvida', cor: 'pergunta', titulo: 'Perguntas esperando resposta sua' },
        { chave: 'travadas', rotulo: 'travadas', icone: 'cadeado', cor: 'bloqueio', titulo: 'Tarefas travadas esperando alguém' },
        { chave: 'prontas', rotulo: 'p/ subir', icone: 'subir', cor: 'good', titulo: 'Validadas no staging, esperando a tag subir' },
        { chave: 'aprovadas', rotulo: 'p/ concluir', icone: 'check', cor: 'good', titulo: 'Conferidas em produção, só falta concluir' },
        { chave: 'para_arquivar', rotulo: 'p/ arquivar', icone: 'arquivo', cor: 'ink-mute', titulo: 'Paradas há 30 dias, ou 15 se travadas ou esperando resposta' },
    ];
    let contagens = $derived.by(() => {
        const todas = [...quadro.tarefas.values()];
        return CHIPS.filter((c) => c.chave !== 'para_arquivar' || quadro.eu.triar).map((c) => ({ ...c, total: todas.filter(naSituacao[c.chave]).length, ligado: filtros.situacao === c.chave }))
            .filter((c) => c.total > 0 || c.ligado);
    });
    const classe = 'shrink-0 h-[26px] max-md:h-9 px-[9px] inline-flex items-center gap-1.5 rounded-tile border font-mono text-[11.5px] font-semibold caixa-frase tracking-caps whitespace-nowrap';
</script>

{#each contagens as c (c.chave)}
    <button type="button" onclick={() => (filtros.situacao = c.ligado ? '' : c.chave)} aria-pressed={c.ligado}
            title={c.ligado ? 'Mostrando só este recorte. Clique para ver o quadro inteiro' : c.titulo} class="{classe} transition"
            style="border-color: rgb(var(--{c.cor}) / {c.ligado ? 0.9 : 0.35}); background: rgb(var(--{c.cor}) / {c.ligado ? 0.24 : 0.1}); color: rgb(var(--{c.cor}))">
        <span class="h-3 w-3 shrink-0"><Icone nome={c.icone} peso={1.9} /></span>{c.total} {c.rotulo}
    </button>
{/each}
{#if quadro.hoje}
    <button type="button" class="{classe} transition hover:brightness-110" title="Concluídas hoje. Abre o Histórico" style="border-color: var(--good-line); background: var(--good-tint); color: rgb(var(--good))"
            onclick={() => { filtros.limpar(); filtros.desfecho = 'concluida'; ui.aba = 'historico'; }}>
        <span class="h-3 w-3 shrink-0"><Icone nome="certo" peso={1.9} /></span>{quadro.hoje} hoje
    </button>
{/if}
