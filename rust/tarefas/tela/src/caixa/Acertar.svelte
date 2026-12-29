<script lang="ts">
    import Janela from '../carteira/Janela.svelte';
    import { limparRecados } from '../recados.svelte';
    import { diaInteiro } from '../texto';
    import { caixa, comSinal, falado, lerSaldo } from './estado.svelte';

    let { id }: { id: number } = $props();
    limparRecados();
    // svelte-ignore state_referenced_locally
    let d = $state({ conta: String(id), saldo: '', dia: caixa.hoje });
    const antes = JSON.stringify($state.snapshot(d));
    let indo = $state(false);
    let erro = $state('');
    let conta = $derived(caixa.conta(Number(d.conta)));
    // A desativada também se acerta, pela ficha dela.
    let contas = $derived(caixa.contas.filter((c) => c.ativa || c.id === Number(d.conta)));
    let saldo = $derived(lerSaldo(d.saldo));
    let aqui = $derived(d.dia ? caixa.noDia(Number(d.conta), d.dia) : null);
    /** O que vai acontecer, dito antes. */
    let aviso = $derived.by(() => {
        if (!aqui || !conta) return '';
        const quando = d.dia === caixa.hoje ? 'hoje' : `em ${diaInteiro(d.dia)}`;
        const tem = aqui.comecou ? `Aqui, o saldo ${quando} é ${falado(aqui.saldo)}.` : `Aqui não há nenhum lançamento até ${diaInteiro(d.dia)}.`;
        if (saldo === null || saldo === undefined) return tem;
        const falta = saldo - aqui.saldo;
        if (!falta) return conta.acertada ? `${tem} Já está igual: não há o que acertar.` : `${tem} Já está igual: só vou anotar que o saldo foi conferido.`;
        const depois = conta.saldo + falta;
        return `${tem} Vou lançar ${comSinal(falta)} como ${aqui.comecou ? 'acerto de saldo' : 'saldo inicial'}${d.dia === caixa.hoje && depois === saldo ? '.' : `, e o saldo de agora passa a ser ${falado(depois)}.`}`;
    });
    const fechar = () => (caixa.acertando = null);
    async function salvar() {
        if (saldo === null || saldo === undefined) return void (erro = 'Diga quanto o banco mostra. Escreva assim: 99 ou 99,90.');
        indo = true;
        const x = await caixa.gravar(`/contas/${d.conta}/acertar`, { saldo, dia: d.dia });
        indo = false;
        erro = x.erro;
        if (!erro) fechar();
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint text-ellipsis';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

<Janela titulo="Acertar saldo" mexido={JSON.stringify(d) !== antes} {indo} {erro} largura={480} verbo={['Acertar saldo', 'Gravando…']} {fechar} {salvar}>
    <p class="text-[13px] leading-[1.5] text-ink-dim">Diga quanto o banco mostra e em que dia. A diferença entra no extrato como acerto, sem contar como dinheiro que entrou ou saiu. Antes, dê baixa no que já foi pago até esse dia: baixa com data anterior muda o saldo de novo.</p>
    <div class="mt-4 grid sm:grid-cols-2 gap-x-3 gap-y-4">
        {#if contas.length > 1}<div class="min-w-0 sm:col-span-2"><label for="{uid}-conta" class={rotulo}>Conta</label><select id="{uid}-conta" bind:value={d.conta} class={campo}>{#each contas as c (c.id)}<option value={String(c.id)}>{c.nome}</option>{/each}</select></div>
        {:else}<p class="sm:col-span-2 text-[14.5px] font-semibold [overflow-wrap:anywhere]">{conta?.nome}</p>{/if}
        <div><label for="{uid}-saldo" class={rotulo}>Quanto o banco mostra, em reais</label><input id="{uid}-saldo" type="text" bind:value={d.saldo} required autocomplete="off" placeholder="1.250,00" aria-invalid={saldo === undefined} {@attach (el) => el.focus()} class="{campo} tabular"></div>
        <div><label for="{uid}-dia" class={rotulo}>No fim do dia</label><input id="{uid}-dia" type="date" bind:value={d.dia} required min="2010-01-01" max={caixa.hoje} class={campo}></div>
    </div>
    {#if saldo === undefined}<p role="alert" class="mt-3 text-[12.5px] text-crit">Escreva assim: 99 ou 99,90. No vermelho, com o sinal: -99,90.</p>
    {:else if aviso}<p role="status" class="mt-3 text-[12.5px] leading-[1.45] text-ink-dim">{aviso}</p>{/if}
</Janela>
