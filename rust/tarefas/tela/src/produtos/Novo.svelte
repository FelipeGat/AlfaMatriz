<script lang="ts">
    import { slide } from 'svelte/transition';
    import Janela from '../carteira/Janela.svelte';
    import Icone from '../Icone.svelte';
    import Escolha from '../monitor/Escolha.svelte';
    import { limparRecados } from '../recados.svelte';
    import { achatar } from '../texto';
    import EscolherIcone from './EscolherIcone.svelte';
    import { CATEGORIAS, produtos } from './estado.svelte';

    let { natureza }: { natureza: 'produto' | 'interno' } = $props();
    limparRecados();
    // svelte-ignore state_referenced_locally
    let d = $state({ natureza, nome: '', categoria: 'saas', unidade: '', responsavel: '', versao: '', desde: '', slug: '', base_url: '', url_acesso: '', chave: '' });
    const antes = JSON.stringify($state.snapshot(d));
    let icone = $state.raw<File | null>(null);
    let retrato = $derived(icone && URL.createObjectURL(icone));
    $effect(() => { const url = retrato; return () => { if (url) URL.revokeObjectURL(url); }; });
    let indo = $state(false);
    let erro = $state('');
    let mais = $state(false);
    let produto = $derived(d.natureza === 'produto');
    let igual = $derived(d.nome.trim().length > 2 && produtos.dados!.sistemas.some((s) => achatar(s.nome) === achatar(d.nome.trim())));
    const fechar = () => (produtos.criando = null);
    async function salvar() {
        erro = '';
        indo = true;
        const { categoria, unidade, ...resto } = $state.snapshot(d);
        const id = await produtos.cadastrar(produto ? { ...resto, categoria, unidade } : resto, icone);
        indo = false;
        if (typeof id === 'string') return void (erro = id);
        fechar();
        produtos.mostrar(produto ? 'produtos' : 'internos', id);
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
    const nota = 'mt-1.5 text-[12.5px] leading-[1.45] text-ink-mute';
</script>

<Janela titulo={produto ? 'Novo produto' : 'Novo sistema interno'} mexido={JSON.stringify(d) !== antes || !!icone} {indo} {erro} {fechar} {salvar}>
    <div class="grid sm:grid-cols-2 gap-x-3 gap-y-4">
        <div class="sm:col-span-2">
            <div class="flex"><Escolha nome="O que é" opcoes={[['produto', 'Produto'], ['interno', 'Sistema interno']]} valor={d.natureza} escolher={(v) => (d.natureza = v)} /></div>
            <p class={nota}>{produto ? 'O que a Alfa vende. Entra no faturamento das revendas.' : 'O que a Alfa usa para trabalhar e não vende. Existe para as tarefas apontarem para ele.'}</p>
        </div>
        <div class="sm:col-span-2"><label for="{uid}-nome" class={rotulo}>Nome</label><input id="{uid}-nome" type="text" bind:value={d.nome} required maxlength="255" autocomplete="off" {@attach (el) => el.focus()} class={campo}>
            {#if igual}<p role="status" class="{nota} !text-warn">Já existe um cadastro com este nome.</p>{/if}</div>
        {#if produto}
            <div><label for="{uid}-categoria" class={rotulo}>Categoria</label><select id="{uid}-categoria" bind:value={d.categoria} class={campo}>{#each Object.entries(CATEGORIAS) as [v, r] (v)}<option value={v}>{r}</option>{/each}</select></div>
            <div><label for="{uid}-unidade" class={rotulo}>O que se conta para cobrar</label><input id="{uid}-unidade" type="text" bind:value={d.unidade} required maxlength="255" autocomplete="off" placeholder="academia ativa, funcionário" class={campo}></div>
        {/if}
        <div><label for="{uid}-responsavel" class={rotulo}>Responsável</label><input id="{uid}-responsavel" type="text" bind:value={d.responsavel} maxlength="255" autocomplete="off" class={campo}></div>
        <div><label for="{uid}-versao" class={rotulo}>Versão</label><input id="{uid}-versao" type="text" bind:value={d.versao} maxlength="255" autocomplete="off" class={campo}></div>
        <div class="sm:col-span-2">
            <p class={rotulo}>Ícone</p>
            <div class="flex flex-wrap items-center gap-3">
                {#if retrato}<img src={retrato} alt="O ícone escolhido" class="h-10 w-10 rounded-full bg-chip object-contain">{/if}
                <EscolherIcone escolher={(f) => (icone = f)}>{icone ? 'Trocar' : 'Escolher imagem'}</EscolherIcone>
                {#if icone}<button type="button" onclick={() => (icone = null)} class="h-[34px] max-md:h-11 px-2 text-[12.5px] font-medium text-ink-mute hover:text-ink">Tirar</button>{:else}<span class="text-[12.5px] text-ink-mute">PNG, WebP ou JPG, até 512 KB</span>{/if}
            </div>
        </div>
        <section class="sm:col-span-2">
            <button type="button" onclick={() => (mais = !mais)} aria-expanded={mais} class="flex min-h-[28px] max-md:min-h-11 items-center gap-2 text-[13.5px] font-semibold hover:text-brand-text"><span class="h-3 w-3 text-ink-mute transition-transform {mais ? 'rotate-180' : ''}"><Icone nome="seta" peso={2.2} /></span>Endereços, chave e identificador</button>
            {#if mais}
                <div transition:slide={{ duration: 160 }} class="mt-3 grid sm:grid-cols-2 gap-x-3 gap-y-4">
                    <div class="sm:col-span-2"><label for="{uid}-base" class={rotulo}>Endereço da API</label><input id="{uid}-base" type="url" bind:value={d.base_url} maxlength="255" autocomplete="off" placeholder="https://api.produto.com.br" class={campo}></div>
                    <div class="sm:col-span-2"><label for="{uid}-acesso" class={rotulo}>Link de acesso</label><input id="{uid}-acesso" type="url" bind:value={d.url_acesso} maxlength="255" autocomplete="off" placeholder="https://produto.com.br" class={campo}></div>
                    <div><label for="{uid}-chave" class={rotulo}>Chave de integração</label><input id="{uid}-chave" type="password" bind:value={d.chave} maxlength="4000" autocomplete="new-password" class={campo}></div>
                    <div><label for="{uid}-desde" class={rotulo}>No catálogo desde</label><input id="{uid}-desde" type="date" bind:value={d.desde} class={campo}></div>
                    <div class="sm:col-span-2"><label for="{uid}-slug" class={rotulo}>Identificador</label><input id="{uid}-slug" type="text" bind:value={d.slug} maxlength="255" pattern="[A-Za-z0-9_\-]*" title="Só letras sem acento, números, hífen e sublinhado" autocomplete="off" placeholder="Em branco, sai do nome" class={campo}>
                        <p class={nota}>É por ele que o ícone e a sincronização acham o sistema. Não muda depois.</p></div>
                </div>
            {/if}
        </section>
    </div>
</Janela>
