<script lang="ts">
    import Janela from '../carteira/Janela.svelte';
    import { limparRecados } from '../recados.svelte';
    import { caixa, lerSaldo, TIPOS_DE_CONTA } from './estado.svelte';

    limparRecados();
    let d = $state({ nome: '', tipo: 'corrente', banco: '', agencia: '', numero: '', saldo: '', dia: caixa.hoje });
    const antes = JSON.stringify($state.snapshot(d));
    let indo = $state(false);
    let erro = $state('');
    let saldo = $derived(lerSaldo(d.saldo));
    let doBanco = $derived(d.tipo !== 'caixa');
    const fechar = () => (caixa.criando = false);
    async function salvar() {
        if (saldo === undefined) return void (erro = 'O saldo não é um valor. Escreva assim: 99 ou 99,90.');
        indo = true;
        const banco = doBanco ? { banco: d.banco || null, agencia: d.agencia || null, numero: d.numero || null } : {};
        const x = await caixa.gravar('/contas', { nome: d.nome, tipo: d.tipo, ...banco, saldo, dia: d.dia || null });
        indo = false;
        erro = x.erro;
        if (erro) return;
        fechar();
        caixa.abrir(x.id!);
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint text-ellipsis';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

<Janela titulo="Nova conta" mexido={JSON.stringify(d) !== antes} {indo} {erro} largura={540} verbo={['Cadastrar conta', 'Gravando…']} {fechar} {salvar}>
    <div class="grid grid-cols-6 gap-x-3 gap-y-4">
        <div class="col-span-6 sm:col-span-4"><label for="{uid}-nome" class={rotulo}>Nome da conta</label><input id="{uid}-nome" type="text" bind:value={d.nome} required maxlength="255" autocomplete="off" placeholder="Banco principal" {@attach (el) => el.focus()} class={campo}></div>
        <div class="col-span-6 sm:col-span-2"><label for="{uid}-tipo" class={rotulo}>Tipo</label><select id="{uid}-tipo" bind:value={d.tipo} class={campo}>{#each TIPOS_DE_CONTA as [v, nome] (v)}<option value={v}>{nome}</option>{/each}</select></div>
        {#if doBanco}
            <div class="col-span-3 sm:col-span-2"><label for="{uid}-banco" class={rotulo}>Código do banco</label><input id="{uid}-banco" type="text" inputmode="numeric" bind:value={d.banco} maxlength="10" autocomplete="off" placeholder="001" class="{campo} tabular"></div>
            <div class="col-span-3 sm:col-span-2"><label for="{uid}-agencia" class={rotulo}>Agência</label><input id="{uid}-agencia" type="text" bind:value={d.agencia} maxlength="20" autocomplete="off" class="{campo} tabular"></div>
            <div class="col-span-6 sm:col-span-2"><label for="{uid}-numero" class={rotulo}>Número da conta</label><input id="{uid}-numero" type="text" bind:value={d.numero} maxlength="30" autocomplete="off" class="{campo} tabular"></div>
        {/if}
        <div class="col-span-6 sm:col-span-3"><label for="{uid}-saldo" class={rotulo}>Quanto há nela, em reais</label><input id="{uid}-saldo" type="text" bind:value={d.saldo} autocomplete="off" placeholder="0,00" aria-invalid={saldo === undefined} class="{campo} tabular"></div>
        <div class="col-span-6 sm:col-span-3"><label for="{uid}-dia" class={rotulo}>No fim do dia</label><input id="{uid}-dia" type="date" bind:value={d.dia} min="2010-01-01" max={caixa.hoje} class={campo}></div>
    </div>
    {#if saldo === undefined}<p role="alert" class="mt-3 text-[12.5px] text-crit">Escreva assim: 99 ou 99,90. No vermelho, com o sinal: -99,90.</p>{/if}
    <p class="mt-3 text-[12.5px] leading-[1.45] text-ink-mute">O saldo entra no extrato como saldo inicial. Daí em diante ele muda com o que for pago em Receitas e em Despesas.</p>
</Janela>
