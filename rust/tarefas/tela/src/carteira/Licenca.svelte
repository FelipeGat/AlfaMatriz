<script lang="ts">
    import { slide } from 'svelte/transition';
    import { emCentavos, reais } from '../funil/formato';
    import Marca from '../Marca.svelte';
    import Escolha from '../monitor/Escolha.svelte';
    import Situacao from '../monitor/Situacao.svelte';
    import { quadro } from '../quadro.svelte';
    import { diaInteiro, noPlural, plural } from '../texto';
    import { carteira, LICENCAS } from './estado.svelte';
    import type { Cliente, Uso } from './tipos';

    type Gesto = 'liberar' | 'renovar' | 'bloquear' | 'desbloquear';
    /** O cliente num sistema: em que pé está a licença, e o que se pode fazer com ela. */
    let { cliente: c, uso: u }: { cliente: Cliente; uso: Uso } = $props();
    let { eu } = $derived(quadro);
    let s = $derived(quadro.sistema(u.sistema));
    let produto = $derived(carteira.produto(u.sistema));
    let gerencia = $derived(!!produto?.licencas);
    let gesto = $state<Gesto | 'sair' | null>(null);
    let indo = $state(false);
    let anual = $state(false);
    let valor = $state('');
    let obs = $state('');
    let centavos = $derived(emCentavos(valor));

    let detalhes = $derived([
        u.plano && `Plano ${u.plano}`,
        u.inicio && u.fim ? `de ${diaInteiro(u.inicio)} a ${diaInteiro(u.fim)}` : u.fim ? `até ${diaInteiro(u.fim)}` : u.inicio ? `desde ${diaInteiro(u.inicio)}, sem data para acabar` : u.desde ? `usa desde ${diaInteiro(u.desde)}` : '',
        u.medido !== null && produto?.unidade ? plural(u.medido, produto.unidade, noPlural(produto.unidade)) : '',
        u.modulos ? plural(u.modulos, 'módulo', 'módulos') : '',
    ].filter(Boolean).join(' · '));

    function abrir(g: Gesto | 'sair') {
        if (gesto === g) return void (gesto = null);
        gesto = g;
        anual = u.plano === 'anual';
        valor = u.valor === null ? '' : reais(u.valor);
        obs = '';
    }
    async function confirmar(e?: SubmitEvent) {
        e?.preventDefault();
        if (indo || !gesto || centavos === undefined) return;
        indo = true;
        // Vai junto até quando a licença ia: se alguém renovou antes, o servidor recusa a segunda.
        const deu = gesto === 'sair' ? await carteira.mandar('PUT', `clientes/${c.id}/sistemas/${u.sistema}`, { usa: false })
            : await carteira.mandar('POST', `clientes/${c.id}/licencas/${u.sistema}`, { gesto, fim: u.fim, ...(gesto === 'liberar' || gesto === 'renovar' ? { anual, valor: centavos, obs } : {}) });
        indo = false;
        if (deu) gesto = null;
    }
    const FRASES = {
        liberar: ['Liberar a licença', 'Liberando…', 'O cliente passa a entrar no sistema assim que a licença for liberada.'],
        renovar: ['Renovar a licença', 'Renovando…', 'Se a licença atual ainda vale, a nova começa quando ela terminar.'],
        bloquear: ['Suspender o acesso', 'Suspendendo…', 'O cliente fica sem entrar no sistema até alguém reativar.'],
        desbloquear: ['Reativar o acesso', 'Reativando…', 'O acesso do cliente volta a funcionar.'],
        sair: ['Tirar da lista', 'Tirando…', 'Registra aqui que ele não usa mais. No sistema dele, nada muda.'],
    } as const;
    const acao = 'h-[30px] max-md:h-11 px-2.5 rounded-control border border-btn-line text-[12.5px] font-medium text-ink-dim transition hover:border-brand hover:text-brand aria-expanded:border-brand aria-expanded:bg-nav-active aria-expanded:text-ink';
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px]';
    const uid = $props.id();
</script>

<li data-licenca={u.sistema} class="px-3.5 py-3">
    <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
        <Marca sistema={s} /><strong class="text-[14px] font-semibold">{s?.nome ?? 'Sistema removido'}</strong>
        <Situacao tom={LICENCAS[u.licenca].cor as 'crit'} texto={carteira.situacao(u)} dica={LICENCAS[u.licenca].dica} />
        {#if u.valor !== null}<span class="ml-auto tabular text-[14px] font-semibold">{reais(u.valor)}</span>{/if}
    </div>
    {#if detalhes}<p class="mt-1.5 text-[12.5px] leading-[1.45] text-ink-mute">{detalhes}</p>{/if}
    {#if gerencia && !u.tem_licenca && u.licenca !== 'pendente'}<p class="mt-1.5 text-[12.5px] leading-[1.45] text-ink-mute">O {s?.nome} não informou a licença deste cliente, por isso não dá para renovar nem suspender por aqui.</p>{/if}
    <div class="mt-2.5 flex flex-wrap gap-1.5 empty:hidden">
        {#if gerencia && eu.clientes.liberar && u.licenca === 'pendente'}<button type="button" onclick={() => abrir('liberar')} aria-expanded={gesto === 'liberar'} class={gesto === 'liberar' ? acao : 'h-[30px] max-md:h-11 px-3 rounded-control bg-brand text-on-brand text-[12.5px] font-semibold hover:bg-brand-bright'}>Liberar licença</button>{/if}
        {#if gerencia && eu.clientes.liberar && u.tem_licenca && u.licenca !== 'pendente'}<button type="button" onclick={() => abrir('renovar')} aria-expanded={gesto === 'renovar'} class={acao}>Renovar</button>{/if}
        {#if gerencia && eu.clientes.suspender && u.tem_licenca}
            {#if u.licenca === 'suspensa'}<button type="button" onclick={() => abrir('desbloquear')} aria-expanded={gesto === 'desbloquear'} class={acao}>Reativar</button>
            {:else}<button type="button" onclick={() => abrir('bloquear')} aria-expanded={gesto === 'bloquear'} class={acao}>Suspender</button>{/if}
        {/if}
        {#if eu.clientes.editar && u.ativo}<button type="button" onclick={() => abrir('sair')} aria-expanded={gesto === 'sair'} class="{acao} !border-transparent">Não usa mais</button>{/if}
    </div>
    {#if gesto}
        {const [titulo, fazendo, frase] = $derived(FRASES[gesto])}
        <form onsubmit={confirmar} transition:slide={{ duration: 140 }} class="mt-2.5 rounded-lg border border-line bg-canvas p-3">
            <p class="text-[13px] leading-[1.45] text-ink-dim">{frase}</p>
            {#if gesto === 'liberar' || gesto === 'renovar'}
                <div class="mt-3 grid gap-3 sm:grid-cols-[auto_minmax(0,1fr)]">
                    <div><span class="mb-[5px] block text-[12px] font-medium text-ink-dim">Plano</span>
                        <Escolha nome="Plano" opcoes={[['mensal', 'Mensal'], ['anual', 'Anual']]} valor={anual ? 'anual' : 'mensal'} escolher={(v) => (anual = v === 'anual')} /></div>
                    <div><label for="{uid}-valor" class="mb-[5px] block text-[12px] font-medium text-ink-dim">Valor, em reais</label>
                        <input id="{uid}-valor" type="text" inputmode="decimal" bind:value={valor} autocomplete="off" aria-invalid={centavos === undefined} class="{campo} tabular">
                        {#if centavos === undefined}<p role="alert" class="mt-1.5 text-[12.5px] text-crit">Escreva assim: 199 ou 199,90.</p>{/if}</div>
                    <div class="sm:col-span-2"><label for="{uid}-obs" class="mb-[5px] block text-[12px] font-medium text-ink-dim">Observação para o {s?.nome}</label>
                        <input id="{uid}-obs" type="text" bind:value={obs} maxlength="500" autocomplete="off" class={campo}></div>
                </div>
            {/if}
            <div class="mt-3 flex justify-end gap-2">
                <button type="button" onclick={() => (gesto = null)} disabled={indo} class="{acao} !h-[34px] max-md:!h-11 px-3.5">Cancelar</button>
                <button type="submit" disabled={indo} class="h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition disabled:opacity-60 {gesto === 'bloquear' || gesto === 'sair' ? 'border border-crit text-crit hover:bg-crit-tint' : 'bg-brand text-on-brand hover:bg-brand-bright'}">{indo ? fazendo : titulo}</button>
            </div>
        </form>
    {/if}
</li>
