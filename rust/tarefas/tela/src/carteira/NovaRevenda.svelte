<script lang="ts">
    import { comoDocumento, comoTelefone } from '../funil/formato';
    import { limparRecados } from '../recados.svelte';
    import { achatar } from '../texto';
    import { peloCnpj } from './consultas';
    import { carteira } from './estado.svelte';
    import Janela from './Janela.svelte';

    limparRecados();
    let d = $state({ nome: '', cnpj: '', contato: '', email: '', telefone: '', desde: carteira.hoje });
    const antes = JSON.stringify($state.snapshot(d));
    let indo = $state(false);
    let erro = $state('');
    let igual = $derived(d.nome.trim().length > 2 && carteira.dados!.revendas.some((r) => achatar(r.nome.trim()) === achatar(d.nome.trim())));
    const fechar = () => (carteira.criando = null);
    async function salvar() {
        erro = '';
        indo = true;
        const id = await carteira.cadastrar('revendas', { ...d });
        indo = false;
        if (typeof id === 'string') return void (erro = id);
        fechar();
        carteira.abrirRevenda(id);
    }
    async function sairDoCnpj() {
        d.cnpj = comoDocumento(d.cnpj);
        const e = await peloCnpj(d.cnpj);
        if (!e) return;
        d.nome ||= e.fantasia ?? e.razao_social ?? '';
        d.telefone ||= e.telefone ? comoTelefone(e.telefone) : '';
        d.email ||= e.email ?? '';
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px]';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

<Janela titulo="Nova revenda" mexido={JSON.stringify(d) !== antes} {indo} {erro} {fechar} {salvar}>
    <div class="grid sm:grid-cols-2 gap-x-3 gap-y-4">
        <div class="sm:col-span-2"><label for="{uid}-nome" class={rotulo}>Nome da revenda</label><input id="{uid}-nome" type="text" bind:value={d.nome} required maxlength="255" autocomplete="off" {@attach (el) => el.focus()} class={campo}>
            {#if igual}<p role="status" class="mt-1.5 text-[12.5px] text-warn">Já existe uma revenda com este nome.</p>{/if}</div>
        <div><label for="{uid}-cnpj" class={rotulo}>CNPJ</label><input id="{uid}-cnpj" type="text" bind:value={d.cnpj} onblur={sairDoCnpj} maxlength="18" autocomplete="off" placeholder="Preenche o que faltar" class="{campo} placeholder:text-ink-faint"></div>
        <div><label for="{uid}-desde" class={rotulo}>Revenda desde</label><input id="{uid}-desde" type="date" bind:value={d.desde} class={campo}></div>
        <div class="sm:col-span-2"><label for="{uid}-contato" class={rotulo}>Quem atende</label><input id="{uid}-contato" type="text" bind:value={d.contato} maxlength="255" autocomplete="off" class={campo}></div>
        <div><label for="{uid}-email" class={rotulo}>E-mail</label><input id="{uid}-email" type="email" bind:value={d.email} maxlength="255" autocomplete="off" class={campo}></div>
        <div><label for="{uid}-telefone" class={rotulo}>Telefone</label><input id="{uid}-telefone" type="tel" bind:value={d.telefone} onblur={() => (d.telefone = comoTelefone(d.telefone))} maxlength="30" autocomplete="off" class={campo}></div>
    </div>
</Janela>
