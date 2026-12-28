<script lang="ts">
    import Marca from '../Marca.svelte';
    import Tabela from '../monitor/Tabela.svelte';
    import { quadro } from '../quadro.svelte';
    import { plural } from '../texto';
    import { inteiro, produtos } from './estado.svelte';
    import Situacao from './Situacao.svelte';

    let tarefas = $derived(produtos.internos.reduce((n, p) => n + p.tarefas, 0));
</script>

<section aria-label="Sistemas internos" class="min-w-0 rounded-panel border border-line bg-subtle overflow-hidden">
    <Tabela nome="Sistemas internos" min={820} fixa colunas={[{ nome: 'Sistema', largura: '34%' }, { nome: 'Responsável', largura: '24%' }, { nome: 'Versão', largura: '16%' }, { n: 'Tarefas em aberto', largura: '13%' }, { nome: 'Situação', largura: '13%' }]} tem={produtos.internos.length > 0} vazio="Nenhum sistema interno.">
        {#each produtos.internos as p (p.id)}
            <tr class="cursor-pointer {p.ativo ? '' : 'apagada'}" data-produto={p.id} data-acabou-de-mudar={produtos.mudaram.has(p.id) || undefined}
                onclick={(e) => { if (!(e.target as Element).closest('a, button') && !String(getSelection())) produtos.abrir(p.id); }}>
                <td><div class="flex min-w-0 items-center gap-2.5"><Marca sistema={p} /><button type="button" onclick={() => produtos.abrir(p.id)} class="nome min-w-0 text-left [overflow-wrap:anywhere] hover:text-brand-text">{p.nome}</button></div></td>
                <td>{#if p.responsavel}<span class="[overflow-wrap:anywhere]">{p.responsavel}</span>{:else}<span class="text-ink-mute">Ninguém</span>{/if}</td>
                <td>{#if p.versao}<span class="tabular [overflow-wrap:anywhere]">{p.versao}</span>{:else}<span class="text-ink-mute">—</span>{/if}</td>
                <td class="n">{#if p.tarefas && quadro.eu.ler}<button type="button" onclick={() => produtos.verTarefas(p.id)} aria-label="Ver as tarefas de {p.nome}" title="Ver as tarefas deste sistema" class="font-semibold text-brand-text underline-offset-4 hover:underline max-md:-my-3 max-md:inline-block max-md:py-3">{inteiro(p.tarefas)}</button>{:else}{inteiro(p.tarefas)}{/if}</td>
                <td><Situacao {p} /></td>
            </tr>
        {/each}
        <tr class="total"><td>Total · {plural(produtos.internos.length, 'sistema', 'sistemas')}</td><td class="max-md:!hidden"></td><td class="max-md:!hidden"></td><td class="n" data-rotulo="Tarefas em aberto">{inteiro(tarefas)}</td><td class="max-md:!hidden"></td></tr>
    </Tabela>
</section>
