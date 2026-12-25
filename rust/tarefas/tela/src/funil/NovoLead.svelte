<script lang="ts">
    import Icone from '../Icone.svelte';
    import Modal from '../Modal.svelte';
    import { quadro } from '../quadro.svelte';
    import { limparRecados } from '../recados.svelte';
    import { achatar } from '../texto';
    import { funil } from './estado.svelte';
    import { comoDocumento, comoTelefone, emCentavos } from './formato';

    limparRecados();
    let c = $state({ nome: '', interesse: 'saas', sistema: '', origem: '', revenda: '', valor: '', telefone: '', email: '', cpf_cnpj: '', proximo_passo: '', observacoes: '' });
    const antes = JSON.stringify($state.snapshot(c));
    let mexido = $derived(JSON.stringify(c) !== antes);
    let valor = $derived(emCentavos(c.valor));
    let sistemas = $derived([...quadro.sistemas.values()].filter((s) => s.ativo && s.natureza === 'produto'));
    let igual = $derived(c.nome.trim().length > 2 ? funil.dados!.leads.find((l) => achatar(l.nome.trim()) === achatar(c.nome.trim())) : undefined);
    let indo = $state(false);
    let descartar = $state(false);

    function fechar() {
        if (indo) return;
        if (mexido && !descartar) descartar = true;
        else funil.criando = false;
    }
    async function salvar(e: SubmitEvent) {
        e.preventDefault();
        if (indo || valor === undefined) return;
        indo = true;
        const deu = await funil.mandar('POST', '', { ...c, valor, sistema: (c.interesse === 'saas' && Number(c.sistema)) || null, revenda: Number(c.revenda) || null });
        indo = false;
        if (!deu) return;
        funil.criando = false;
        // Todo lead nasce no primeiro estágio: no celular, é ele que precisa aparecer.
        funil.noCelular = 'lead';
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-ink text-[13.5px] max-md:text-[16px]';
    const rotulo = 'block mb-[5px] text-[12px] font-medium text-ink-dim';
    const area = 'block w-full min-h-[62px] max-h-[220px] px-2.5 py-2 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] leading-[1.45] resize-none [field-sizing:content]';
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

{#snippet lista(chave: 'interesse' | 'sistema' | 'origem' | 'revenda', nome: string, vazio: string | null, opcoes: [string, string][])}
    <div><label for="{uid}-{chave}" class={rotulo}>{nome}</label>
        <select id="{uid}-{chave}" bind:value={c[chave]} class={campo}>{#if vazio}<option value="">{vazio}</option>{/if}{#each opcoes as [v, r] (v)}<option value={v}>{r}</option>{/each}</select></div>
{/snippet}

<Modal {fechar} fechaFora={!mexido} rotulo="Novo lead" largura={560}>
    <form onsubmit={salvar} oninput={() => (descartar = false)} class="flex min-h-0 flex-col">
        <header class="shrink-0 flex items-center gap-2 px-4 py-3 border-b border-line">
            <h2 class="min-w-0 flex-1 truncate font-display text-[15px] font-semibold">Novo lead</h2>
            <button type="button" onclick={fechar} aria-label="Fechar" class="shrink-0 h-8 w-8 max-md:h-11 max-md:w-11 rounded-control flex items-center justify-center text-ink-mute hover:bg-chip hover:text-ink"><span class="h-4 w-4"><Icone nome="fechar" /></span></button>
        </header>
        <div class="min-h-0 overflow-y-auto overscroll-contain px-4 py-4 grid sm:grid-cols-2 gap-x-3 gap-y-4">
            <div class="sm:col-span-2"><label for="{uid}-nome" class={rotulo}>Nome da empresa ou pessoa</label>
                <input id="{uid}-nome" type="text" bind:value={c.nome} required maxlength="255" autocomplete="off" {@attach (el) => el.focus()} class={campo}>
                {#if igual}<p role="status" class="mt-1.5 text-[12.5px] text-warn">Já existe um lead com este nome, em {funil.estagio(igual.estagio).rotulo}.</p>{/if}</div>
            {@render lista('interesse', 'Interesse', null, funil.dados!.interesses)}
            {#if c.interesse === 'saas'}{@render lista('sistema', 'Sistema', 'Ainda não sei', sistemas.map((s) => [String(s.id), s.nome]))}{/if}
            {@render lista('revenda', 'Revenda', 'Venda direta', funil.dados!.revendas.map((r) => [String(r.id), r.nome]))}
            {@render lista('origem', 'Como chegou', 'Não sei', funil.dados!.origens.map((o) => [o, o]))}
            <div><label for="{uid}-valor" class={rotulo}>Valor estimado, em reais</label>
                <input id="{uid}-valor" type="text" inputmode="decimal" bind:value={c.valor} autocomplete="off" aria-invalid={valor === undefined} class="{campo} tabular">
                {#if valor === undefined}<p role="alert" class="mt-1.5 text-[12.5px] text-crit">Escreva assim: 1.500 ou 1.500,50.</p>{/if}</div>
            <div><label for="{uid}-telefone" class={rotulo}>Telefone</label>
                <input id="{uid}-telefone" type="tel" bind:value={c.telefone} onblur={() => (c.telefone = comoTelefone(c.telefone))} maxlength="30" autocomplete="off" class={campo}></div>
            <div><label for="{uid}-email" class={rotulo}>E-mail</label>
                <input id="{uid}-email" type="email" bind:value={c.email} maxlength="255" autocomplete="off" class={campo}></div>
            <div><label for="{uid}-documento" class={rotulo}>CPF ou CNPJ</label>
                <input id="{uid}-documento" type="text" bind:value={c.cpf_cnpj} onblur={() => (c.cpf_cnpj = comoDocumento(c.cpf_cnpj))} maxlength="18" autocomplete="off" class={campo}></div>
            <div class="sm:col-span-2"><label for="{uid}-passo" class={rotulo}>Próximo passo</label>
                <textarea id="{uid}-passo" bind:value={c.proximo_passo} rows="2" maxlength="10000" placeholder="Ligar na quinta para marcar a apresentação" class={area}></textarea></div>
            <div class="sm:col-span-2"><label for="{uid}-observacoes" class={rotulo}>Observações</label>
                <textarea id="{uid}-observacoes" bind:value={c.observacoes} rows="2" maxlength="10000" class={area}></textarea></div>
        </div>
        <footer class="shrink-0 flex flex-wrap items-center justify-end gap-2.5 px-4 py-3 border-t border-line bg-head max-md:pb-[calc(12px+env(safe-area-inset-bottom))]">
            {#if descartar}<p role="alert" class="min-w-0 flex-1 text-[12.5px] text-ink-dim">Fechar perde o que você escreveu.</p>{/if}
            <button type="button" onclick={fechar} class="{botao} border {descartar ? 'border-crit text-crit hover:bg-crit-tint' : 'border-btn-line text-ink-dim hover:text-ink'}">{descartar ? 'Descartar' : 'Cancelar'}</button>
            <button type="submit" disabled={indo} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-60">{indo ? 'Cadastrando…' : 'Cadastrar'}</button>
        </footer>
    </form>
</Modal>
