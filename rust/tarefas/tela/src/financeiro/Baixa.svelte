<script lang="ts" generics="T extends Lancado">
    import Janela from '../carteira/Janela.svelte';
    import { emCentavos, reais } from '../funil/formato';
    import { diaInteiro } from '../texto';
    import { limparRecados } from '../recados.svelte';
    import { emReais, somaDe, type Lista } from './lancamentos.svelte';
    import type { Lancado } from './tipos';

    /** O que se lê muda: numa o dinheiro entra, na outra sai. `alerta` recebe os que estão sendo pagos. */
    interface Palavras {
        confirmar: string; quanto: string; dia: string; conta: string; nota: string;
        nome: (r: T) => string; sobre: (r: T) => string;
        /** O que dizer quando o valor não é o combinado: `falta` negativo é a mais. */
        diferenca: (falta: number) => string;
        alerta?: (l: T[]) => string;
    }
    let { lista, itens, palavras }: { lista: Lista<T>; itens: T[]; palavras: Palavras } = $props();
    // Os avisos antigos ficariam em cima do botão.
    limparRecados();
    // As que estavam na tela quando a janela abriu: outra pessoa mexendo não troca o que se confirma.
    // svelte-ignore state_referenced_locally
    const estas = itens;
    const uma = estas.length === 1 ? estas[0]! : null;
    const soma = somaDe(estas);
    const semConta = estas.filter((r) => !r.conta);
    // svelte-ignore state_referenced_locally
    const p = palavras;
    const alerta = p.alerta?.(estas);
    // svelte-ignore state_referenced_locally
    let d = $state({ valor: uma ? emReais(uma.valor) : '', data: lista.hoje, conta: String(uma?.conta ?? (lista.ativas.length === 1 ? lista.ativas[0]!.id : '')) });
    const antes = JSON.stringify($state.snapshot(d));
    let indo = $state(false);
    let erro = $state('');
    let valor = $derived(emCentavos(d.valor));
    // A conta da receita pode ter sido desativada depois: continua valendo para ela.
    let contas = $derived(lista.dados!.contas.filter((c) => c.ativa || c.id === uma?.conta));
    let falta = $derived(uma && valor ? uma.valor - valor : 0);
    const fechar = () => (lista.baixando = null);
    async function salvar() {
        if (uma && !valor) return void (erro = 'Diga o valor.');
        indo = true;
        const conta = Number(d.conta) || null;
        const r = await lista.gravar(uma ? `/${uma.id}/baixar` : '/baixar', uma ? { valor, data: d.data, conta } : { ids: estas.map((r) => r.id), data: d.data, conta: semConta.length ? conta : null });
        indo = false;
        erro = r.erro;
        if (erro) return;
        lista.marcadas.clear();
        fechar();
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px]';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

<Janela titulo={uma ? 'Dar baixa' : `Dar baixa em ${estas.length} ${lista.modo.varios}`} mexido={JSON.stringify(d) !== antes} {indo} {erro} largura={500} verbo={[p.confirmar, 'Gravando…']} {fechar} {salvar}>
    {#if uma}
        <p class="text-[14.5px] font-semibold leading-[1.35] [overflow-wrap:anywhere]">{p.nome(uma)}</p>
        <p class="mt-0.5 text-[13px] leading-[1.45] text-ink-dim [overflow-wrap:anywhere]">{p.sobre(uma) ? `${p.sobre(uma)}, vencimento` : 'Vencimento'} {diaInteiro(uma.vencimento)}</p>
    {:else}
        <ul class="max-h-[240px] overflow-y-auto rounded-lg border border-line bg-subtle divide-y divide-[color:var(--rule)] text-[13px]">
            {#each estas as r (r.id)}<li class="flex items-start gap-3 px-3.5 py-2"><div class="min-w-0 flex-1"><p class="font-medium [overflow-wrap:anywhere]">{p.nome(r)}</p>{#if p.sobre(r)}<p class="text-[12.5px] text-ink-mute [overflow-wrap:anywhere]">{p.sobre(r)}</p>{/if}</div><span class="shrink-0 tabular font-medium">{reais(r.valor)}</span></li>{/each}
        </ul>
        <p class="mt-2.5 flex items-baseline justify-between text-[13px] text-ink-dim">Total <strong class="font-display tabular text-[17px] font-semibold text-ink">{reais(soma)}</strong></p>
    {/if}
    <div class="mt-4 grid sm:grid-cols-2 gap-x-3 gap-y-4">
        {#if uma}<div><label for="{uid}-valor" class={rotulo}>{p.quanto}</label><input id="{uid}-valor" type="text" inputmode="decimal" bind:value={d.valor} required autocomplete="off" aria-invalid={valor === undefined} {@attach (el) => el.select()} class="{campo} tabular"></div>{/if}
        <div><label for="{uid}-data" class={rotulo}>{p.dia}</label><input id="{uid}-data" type="date" bind:value={d.data} max={lista.hoje} required class={campo}></div>
        {#if uma || semConta.length}<div class={uma ? 'sm:col-span-2' : ''}><label for="{uid}-conta" class={rotulo}>{semConta.length === estas.length || uma ? p.conta : semConta.length === 1 ? 'Conta da que está sem' : `Conta das ${semConta.length} que estão sem`}</label><select id="{uid}-conta" bind:value={d.conta} required class={campo}><option value="">Escolha a conta</option>{#each contas as c (c.id)}<option value={String(c.id)}>{c.nome}</option>{/each}</select></div>{/if}
    </div>
    {#if valor === undefined}<p role="alert" class="mt-3 text-[12.5px] text-crit">Escreva o valor assim: 99 ou 99,90.</p>{/if}
    {#if falta}<p role="status" class="mt-3 text-[12.5px] leading-[1.45] text-warn">{p.diferenca(falta)}</p>{/if}
    {#if alerta}<p role="status" class="mt-3 text-[12.5px] leading-[1.45] text-warn">{alerta}</p>{/if}
    <p class="mt-3 text-[12.5px] leading-[1.45] text-ink-mute">{p.nota}</p>
</Janela>
