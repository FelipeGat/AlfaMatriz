<script lang="ts">
    import { emReais } from '../financeiro/lancamentos.svelte';
    import { emCentavos, reais } from '../funil/formato';
    import Marca from '../Marca.svelte';
    import { quadro } from '../quadro.svelte';
    import { avisar } from '../recados.svelte';
    import Selo from '../Selo.svelte';
    import { plural } from '../texto';
    import { cobrancas } from './estado.svelte';
    import type { Cliente, Produto, Revenda } from './tipos';

    let { r, p }: { r: Revenda; p: Produto } = $props();
    const POUCOS = 12;
    let edita = $derived(quadro.eu.boletos.editar);
    let todos = $state(false);
    let gravando = $state<number | null>(null);
    let livres = $derived(p.clientes.filter((c) => !c.cobra).length);
    let vistos = $derived(todos || p.clientes.length <= POUCOS + 3 ? p.clientes : p.clientes.slice(0, POUCOS));

    async function mudarPreco(el: HTMLInputElement) {
        const n = emCentavos(el.value);
        const antes = p.preco === null ? '' : emReais(p.preco);
        if (n === p.preco || (n === null && p.preco === null)) return void (el.value = antes);
        if (n === null || n === undefined) {
            avisar('Escreva o preço assim: 79 ou 79,90.', true);
            return void (el.value = antes);
        }
        const digitado = el.value;
        const deu = await cobrancas.gravar(`${r.id}/precos/${p.sistema}`, { valor: n });
        if (el.value === digitado) el.value = deu ? emReais(n) : antes;
    }
    async function mudarCliente(c: Cliente, el: HTMLInputElement) {
        gravando = c.id;
        if (!await cobrancas.gravar(`${r.id}/clientes/${c.id}`, { sistema: p.sistema, cobra: el.checked })) el.checked = c.cobra;
        gravando = null;
    }
    const link = 'font-medium text-brand-text underline-offset-4 hover:underline max-md:min-h-11';
</script>

<section aria-label={p.nome} data-produto={p.sistema} class="px-4 py-3.5">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2.5">
        <div class="flex min-w-0 flex-1 basis-[200px] items-center gap-2.5"><Marca sistema={p} /><div class="min-w-0"><h3 class="text-[14px] font-semibold [overflow-wrap:anywhere]">{p.nome}</h3>
            <p class="text-[12.5px] text-ink-mute">{p.preco === null && !p.outro_preco ? `${plural(p.quantos, 'cliente', 'clientes')} fora da conta até ter preço` : plural(p.quantos, 'cliente cobrado', 'clientes cobrados')}{livres ? `, ${livres} ${livres === 1 ? 'desmarcado' : 'desmarcados'}` : ''}</p></div></div>
        {#if p.outro_preco}<p class="min-w-0 text-[12.5px] leading-[1.45] text-ink-dim [overflow-wrap:anywhere]">Usa o preço «{p.outro_preco}»{#if quadro.eu.produtos.ler}. <button type="button" onclick={() => cobrancas.verProduto(p.sistema)} class={link}>Ver em Produtos</button>{/if}</p>
        {:else if edita}<label class="flex items-center gap-2 text-[12.5px] text-ink-mute">{#if p.preco === null}<Selo cor="warn">Sem preço</Selo>{/if}R$ por cliente
            <input type="text" inputmode="decimal" autocomplete="off" value={p.preco === null ? '' : emReais(p.preco)} placeholder="79,90" aria-label="Preço por cliente de {p.nome}"
                   onkeydown={(e) => { if (e.key === 'Enter') e.currentTarget.blur(); }} onchange={(e) => mudarPreco(e.currentTarget)}
                   class="h-9 max-md:h-11 w-[104px] px-2.5 py-0 rounded-control bg-input border-line text-right tabular text-[13.5px] max-md:text-[16px] font-medium text-ink placeholder:text-ink-faint"></label>
        {:else if p.preco === null}<Selo cor="warn">Sem preço</Selo>
        {:else}<p class="tabular text-[13px] text-ink-dim">{reais(p.preco)} por cliente</p>{/if}
        <p class="min-w-[96px] shrink-0 text-right tabular text-[14.5px] font-semibold max-md:ml-auto">{p.valor ? reais(p.valor) : '—'}</p>
    </div>
    {#if p.fechado}<p class="mt-1.5 text-[12.5px] text-ink-mute">Já entrou na cobrança deste mês. O que mudar aqui vale para a próxima.</p>{/if}
    <ul class="mt-3 grid gap-x-6 sm:grid-cols-2 xl:grid-cols-3">
        {#each vistos as c (c.id)}
            <li class="flex min-w-0 items-center gap-1 text-[13px] {c.cobra ? '' : 'text-ink-mute'}">
                {#if edita}<label class="flex h-9 w-8 max-md:h-11 max-md:w-10 shrink-0 cursor-pointer items-center" title={c.cobra ? 'Está na conta' : 'Fica de fora da conta'}><input type="checkbox" checked={c.cobra} disabled={gravando !== null} onchange={(e) => mudarCliente(c, e.currentTarget)} aria-label="Cobrar {c.nome}" class="h-[18px] w-[18px] rounded-badge border-btn-line bg-input text-brand"></label>{/if}
                {#if quadro.eu.clientes.ler}<button type="button" onclick={() => cobrancas.verCliente(c.id)} title={c.nome} class="min-w-0 truncate py-1.5 text-left underline-offset-4 hover:text-brand-text hover:underline">{c.nome}</button>{:else}<span title={c.nome} class="min-w-0 truncate py-1.5">{c.nome}</span>{/if}
                {#if !c.cobra}<span class="ml-1 shrink-0"><Selo>Não cobrado</Selo></span>{/if}
            </li>
        {/each}
    </ul>
    {#if vistos.length < p.clientes.length || todos}<button type="button" onclick={() => (todos = !todos)} aria-expanded={todos} class="mt-1.5 text-[12.5px] {link}">{todos ? 'Mostrar menos' : `Ver os ${p.clientes.length} clientes`}</button>{/if}
</section>
