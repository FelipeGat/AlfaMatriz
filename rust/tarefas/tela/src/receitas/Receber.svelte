<script lang="ts">
    import Janela from '../carteira/Janela.svelte';
    import { emCentavos, reais } from '../funil/formato';
    import { diaInteiro } from '../texto';
    import { limparRecados } from '../recados.svelte';
    import { boletoVivo, deQuem, receitas } from './estado.svelte';
    import type { Receita } from './tipos';

    let { lista }: { lista: Receita[] } = $props();
    // Os avisos antigos ficariam em cima do botão.
    limparRecados();
    // As que estavam na tela quando a janela abriu: outra pessoa mexendo não troca o que se confirma.
    // svelte-ignore state_referenced_locally
    const estas = lista;
    const uma = estas.length === 1 ? estas[0]! : null;
    const soma = estas.reduce((n, r) => n + r.valor, 0);
    const semConta = estas.filter((r) => !r.conta);
    const vivos = estas.filter(boletoVivo);
    const escrito = (c: number) => (c / 100).toFixed(2).replace('.', ',');
    let d = $state({ valor: uma ? escrito(uma.valor) : '', data: receitas.hoje, conta: String(uma?.conta ?? (receitas.ativas.length === 1 ? receitas.ativas[0]!.id : '')) });
    const antes = JSON.stringify($state.snapshot(d));
    let indo = $state(false);
    let erro = $state('');
    let valor = $derived(emCentavos(d.valor));
    // A conta da receita pode ter sido desativada depois: continua valendo para ela.
    let contas = $derived(receitas.dados!.contas.filter((c) => c.ativa || c.id === uma?.conta));
    let falta = $derived(uma && valor ? uma.valor - valor : 0);
    const fechar = () => (receitas.recebendo = null);
    async function salvar() {
        if (uma && !valor) return;
        indo = true;
        const conta = Number(d.conta) || null;
        const r = await receitas.gravar(uma ? `/${uma.id}/baixar` : '/baixar', uma ? { valor, data: d.data, conta } : { ids: estas.map((r) => r.id), data: d.data, conta: semConta.length ? conta : null });
        indo = false;
        erro = r.erro;
        if (erro) return;
        receitas.marcadas.clear();
        fechar();
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px]';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

<Janela titulo={uma ? 'Dar baixa' : `Dar baixa em ${estas.length} receitas`} mexido={JSON.stringify(d) !== antes} {indo} {erro} largura={500} verbo={['Confirmar recebimento', 'Gravando…']} {fechar} {salvar}>
    {#if uma}
        <p class="text-[14.5px] font-semibold leading-[1.35] [overflow-wrap:anywhere]">{deQuem(uma)}</p>
        <p class="mt-0.5 text-[13px] leading-[1.45] text-ink-dim [overflow-wrap:anywhere]">{uma.descricao}, vencimento {diaInteiro(uma.vencimento)}</p>
    {:else}
        <ul class="max-h-[240px] overflow-y-auto rounded-lg border border-line bg-subtle divide-y divide-[color:var(--rule)] text-[13px]">
            {#each estas as r (r.id)}<li class="flex items-start gap-3 px-3.5 py-2"><div class="min-w-0 flex-1"><p class="font-medium [overflow-wrap:anywhere]">{deQuem(r)}</p><p class="text-[12.5px] text-ink-mute [overflow-wrap:anywhere]">{r.descricao}</p></div><span class="shrink-0 tabular font-medium">{reais(r.valor)}</span></li>{/each}
        </ul>
        <p class="mt-2.5 flex items-baseline justify-between text-[13px] text-ink-dim">Total <strong class="font-display tabular text-[17px] font-semibold text-ink">{reais(soma)}</strong></p>
    {/if}
    <div class="mt-4 grid sm:grid-cols-2 gap-x-3 gap-y-4">
        {#if uma}<div><label for="{uid}-valor" class={rotulo}>Quanto entrou, em reais</label><input id="{uid}-valor" type="text" inputmode="decimal" bind:value={d.valor} required autocomplete="off" aria-invalid={valor === undefined} {@attach (el) => el.select()} class="{campo} tabular"></div>{/if}
        <div><label for="{uid}-data" class={rotulo}>Em que dia entrou</label><input id="{uid}-data" type="date" bind:value={d.data} max={receitas.hoje} required class={campo}></div>
        {#if uma || semConta.length}<div class={uma ? 'sm:col-span-2' : ''}><label for="{uid}-conta" class={rotulo}>{semConta.length === estas.length || uma ? 'Em que conta' : semConta.length === 1 ? 'Conta da que está sem' : `Conta das ${semConta.length} que estão sem`}</label><select id="{uid}-conta" bind:value={d.conta} required class={campo}><option value="">Escolha a conta</option>{#each contas as c (c.id)}<option value={String(c.id)}>{c.nome}</option>{/each}</select></div>{/if}
    </div>
    {#if valor === undefined}<p role="alert" class="mt-3 text-[12.5px] text-crit">Escreva o valor assim: 99 ou 99,90.</p>{/if}
    {#if falta}<p role="status" class="mt-3 text-[12.5px] leading-[1.45] text-warn">{falta > 0 ? `Faltam ${reais(falta)}. A receita fica como recebida, e a diferença não continua em aberto.` : `São ${reais(-falta)} a mais que o valor da receita.`}</p>{/if}
    {#if vivos.length}<p role="status" class="mt-3 text-[12.5px] leading-[1.45] text-warn">{uma ? 'Esta receita tem boleto a pagar.' : `${vivos.length} ${vivos.length === 1 ? 'tem' : 'têm'} boleto a pagar.`} Dar baixa aqui não cancela o boleto, e o sistema não avisa se ele também for pago. Cancele no Mercado Pago.</p>{/if}
    <p class="mt-3 text-[12.5px] leading-[1.45] text-ink-mute">O valor entra no Caixa nesse dia.</p>
</Janela>
