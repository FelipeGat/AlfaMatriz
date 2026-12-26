<script lang="ts">
    import { slide } from 'svelte/transition';
    import { comoDocumento, comoTelefone, emCentavos } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import Escolha from '../monitor/Escolha.svelte';
    import { quadro } from '../quadro.svelte';
    import { limparRecados } from '../recados.svelte';
    import Administrador, { semAdmin, type Admin } from './Administrador.svelte';
    import { comoCep, peloCep, peloCnpj } from './consultas';
    import { carteira } from './estado.svelte';
    import Janela from './Janela.svelte';

    limparRecados();
    const { escolhiveis, produtos } = carteira.dados!;
    const doFiltro = escolhiveis.find((r) => String(r.id) === carteira.pedido.revenda) ?? (escolhiveis.length === 1 ? escolhiveis[0] : undefined);
    let d = $state({
        pessoa: 'pj' as 'pj' | 'pf', documento: '', nome: '', razao_social: '', fantasia: '', revenda: doFiltro ? String(doFiltro.id) : '', email: '', telefone: '',
        cobranca: 'avulso' as 'avulso' | 'contrato', valor: '', vence_dia: '', recebe: 'faturado' as 'faturado' | 'boleto', nota_fiscal: false, desde: carteira.hoje,
        cep: '', logradouro: '', numero: '', complemento: '', bairro: '', cidade: '', uf: '', inscricao_estadual: '', inscricao_municipal: '', observacoes: '',
    });
    let sistemas = $state<number[]>([]);
    let admins = $state<Record<number, Admin>>({});
    const antes = JSON.stringify($state.snapshot(d));
    let mexido = $derived(JSON.stringify(d) !== antes || sistemas.length > 0);
    let indo = $state(false);
    let erro = $state('');
    let mais = $state(false);
    let procurando = $state<'cnpj' | 'cep' | null>(null);
    let naoAchou = $state<'cnpj' | 'cep' | null>(null);
    let pj = $derived(d.pessoa === 'pj');
    let valor = $derived(emCentavos(d.valor));
    let numeros = $derived(d.documento.replace(/\W/g, '').toUpperCase());
    let dono = $derived(numeros.length > 10 ? carteira.dados!.clientes.find((c) => c.documento?.replace(/\W/g, '').toUpperCase() === numeros) : undefined);
    let disponiveis = $derived([...quadro.sistemas.values()].filter((s) => produtos.some((p) => p.id === s.id)));
    let revenda = $derived(carteira.dados!.revendas.find((r) => String(r.id) === d.revenda));
    /** Quem cria o cliente do lado de lá recusa sem telefone, cidade e estado: aqui eles passam a ser obrigatórios, à vista. */
    let nasceLa = $derived(sistemas.some((s) => carteira.produto(s)?.cria_cliente));
    /** O sistema cria o cliente lá pela revenda: sem o acesso dela, o cadastro inteiro é recusado. */
    let travado = $derived(nasceLa && !!revenda && !revenda.provisionada && !!carteira.dados!.provisionador);

    const fechar = () => (carteira.criando = null);
    function marcar(id: number) {
        sistemas = sistemas.includes(id) ? sistemas.filter((s) => s !== id) : [...sistemas, id];
        if (carteira.produto(id)?.pede_admin) admins[id] ??= semAdmin();
    }
    async function salvar() {
        if (d.cobranca === 'contrato' && !valor) return void (erro = valor === undefined ? 'Escreva o valor assim: 199 ou 199,90.' : 'Diga o valor mensal do contrato.');
        erro = '';
        indo = true;
        const { pessoa, cobranca, recebe, email, telefone, vence_dia, ...resto } = $state.snapshot(d);
        const id = await carteira.cadastrar('clientes', {
            ...resto, pessoa_fisica: pessoa === 'pf', revenda: Number(d.revenda) || null, contrato: cobranca === 'contrato', valor: cobranca === 'contrato' ? valor : null, vence_dia: cobranca === 'contrato' ? Number(vence_dia) || null : null,
            boleto: recebe === 'boleto', emails: email.trim() ? [{ email, principal: true, financeiro: false }] : [], telefones: telefone.trim() ? [{ telefone, principal: true }] : [],
            sistemas, admins: Object.fromEntries(sistemas.filter((s) => carteira.produto(s)?.pede_admin).map((s) => [s, $state.snapshot(admins[s])])),
        });
        indo = false;
        if (typeof id === 'string') return void (erro = id);
        fechar();
        carteira.trocarAba('clientes', { cliente: String(id) });
    }
    /** Só completa o que está vazio: o que a pessoa já escreveu vale mais. */
    async function buscarCnpj() {
        d.documento = comoDocumento(d.documento);
        if (!pj || procurando || dono || d.documento.replace(/\W/g, '').length !== 14) return;
        procurando = 'cnpj';
        const e = await peloCnpj(d.documento);
        procurando = null;
        naoAchou = e ? null : 'cnpj';
        for (const k of ['razao_social', 'fantasia', 'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'uf'] as const) d[k] ||= e?.[k] ?? '';
        d.telefone ||= e?.telefone ? comoTelefone(e.telefone) : '';
        d.email ||= e?.email ?? '';
    }
    async function buscarCep() {
        d.cep = comoCep(d.cep);
        if (procurando || d.cep.length !== 9) return;
        procurando = 'cep';
        const e = await peloCep(d.cep);
        procurando = null;
        naoAchou = e ? null : 'cep';
        Object.assign(d, e);
    }
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
    const grade = 'grid sm:grid-cols-2 gap-x-3 gap-y-4';
    const titulo = 'mb-3 text-[13.5px] font-semibold';
    const nota = 'mt-1.5 text-[12.5px] leading-[1.45]';
</script>

{#snippet texto(chave: 'razao_social' | 'fantasia' | 'nome' | 'logradouro' | 'numero' | 'complemento' | 'bairro' | 'cidade' | 'uf' | 'inscricao_estadual' | 'inscricao_municipal', nome: string, maximo: number, obrigatorio = false)}
    <div><label for="{uid}-{chave}" class={rotulo}>{nome}</label><input id="{uid}-{chave}" type="text" bind:value={d[chave]} required={obrigatorio} maxlength={maximo} autocomplete="off" class={campo}></div>
{/snippet}

{#snippet local()}
    <div class="grid grid-cols-[minmax(0,1fr)_72px] gap-3">{@render texto('cidade', 'Cidade', 100, nasceLa)}{@render texto('uf', 'UF', 2, nasceLa)}</div>
{/snippet}

<Janela titulo="Novo cliente" largura={640} {mexido} {indo} {erro} {fechar} {salvar}>
    <div class="flex flex-col gap-6">
        <section>
            <div class="mb-4"><Escolha nome="Tipo de pessoa" opcoes={[['pj', 'Pessoa jurídica'], ['pf', 'Pessoa física']]} valor={d.pessoa} escolher={(v) => (d.pessoa = v)} /></div>
            <div class={grade}>
                <div><label for="{uid}-documento" class={rotulo}>{pj ? 'CNPJ' : 'CPF'}</label>
                    <input id="{uid}-documento" type="text" bind:value={d.documento} oninput={() => (naoAchou = null)} onblur={buscarCnpj} maxlength="20" autocomplete="off" placeholder={pj ? 'Preenche o resto sozinho' : ''} {@attach (el) => el.focus()} class={campo}>
                    {#if dono}<p role="alert" class="{nota} text-crit">Já é do cliente {dono.nome}.</p>
                    {:else if procurando === 'cnpj'}<p role="status" class="{nota} text-ink-mute">Buscando os dados…</p>
                    {:else if naoAchou === 'cnpj'}<p role="status" class="{nota} text-ink-mute">Não achei este CNPJ. Preencha à mão.</p>{/if}</div>
                <div><label for="{uid}-revenda" class={rotulo}>Revenda</label>
                    <select id="{uid}-revenda" bind:value={d.revenda} required class={campo}><option value="" disabled>Escolher</option>{#each escolhiveis as r (r.id)}<option value={String(r.id)}>{r.nome}</option>{/each}</select></div>
                {#if pj}{@render texto('razao_social', 'Razão social', 255, true)}{@render texto('fantasia', 'Nome fantasia', 255)}
                {:else}<div class="sm:col-span-2">{@render texto('nome', 'Nome completo', 255, true)}</div>{/if}
                <div><label for="{uid}-email" class={rotulo}>E-mail</label><input id="{uid}-email" type="email" bind:value={d.email} maxlength="255" autocomplete="off" class={campo}></div>
                <div><label for="{uid}-telefone" class={rotulo}>Telefone</label><input id="{uid}-telefone" type="tel" required={nasceLa} bind:value={d.telefone} onblur={() => (d.telefone = comoTelefone(d.telefone))} maxlength="30" autocomplete="off" class={campo}></div>
            </div>
        </section>
        <section>
            <h3 class={titulo}>Quais sistemas ele usa</h3>
            <div class="flex flex-wrap gap-2">
                {#each disponiveis as s (s.id)}
                    {const usa = $derived(sistemas.includes(s.id))}
                    <button type="button" aria-pressed={usa} onclick={() => marcar(s.id)} class="h-10 max-md:h-11 pl-2.5 pr-3 flex items-center gap-2 rounded-control border text-[13px] font-medium transition {usa ? 'border-brand bg-nav-active text-ink' : 'border-line bg-input text-ink-dim hover:text-ink'}"><Marca sistema={s} />{s.nome}{#if usa}<span class="h-3.5 w-3.5 text-brand-text"><Icone nome="check" peso={2.4} /></span>{/if}</button>
                {/each}
            </div>
            {#if travado && revenda}<p role="alert" class="{nota} text-warn">{revenda.nome} ainda não tem acesso no {carteira.dados!.provisionador!.nome}. Dê o acesso a ela antes, na ficha da revenda.</p>{/if}
            {#if nasceLa}<div transition:slide={{ duration: 140 }} class="mt-4">{@render local()}</div>{/if}
            {#each sistemas.filter((s) => carteira.produto(s)?.pede_admin) as s (s)}
                <div transition:slide={{ duration: 140 }} class="mt-3 rounded-lg border border-line bg-canvas p-3">
                    <p class="mb-3 text-[12.5px] leading-[1.45] text-ink-mute">O cliente é criado agora no {quadro.sistema(s)?.nome}, com esta pessoa para entrar. A licença nasce aguardando liberação.</p>
                    <Administrador bind:admin={admins[s]!} />
                </div>
            {/each}
        </section>
        <section>
            <h3 class={titulo}>Como ele paga</h3>
            <Escolha nome="Como paga" opcoes={[['avulso', 'Avulso'], ['contrato', 'Contrato mensal']]} valor={d.cobranca} escolher={(v) => (d.cobranca = v)} />
            {#if d.cobranca === 'contrato'}
                <div transition:slide={{ duration: 140 }} class="mt-4 {grade}">
                    <div><label for="{uid}-valor" class={rotulo}>Valor mensal, em reais</label><input id="{uid}-valor" type="text" inputmode="decimal" bind:value={d.valor} required autocomplete="off" aria-invalid={valor === undefined} class="{campo} tabular">
                        {#if valor === undefined}<p role="alert" class="{nota} text-crit">Escreva assim: 199 ou 199,90.</p>{/if}</div>
                    <div><label for="{uid}-dia" class={rotulo}>Dia do vencimento, de 1 a 28</label><input id="{uid}-dia" type="number" min="1" max="28" bind:value={d.vence_dia} required class="{campo} tabular"></div>
                </div>
            {/if}
        </section>
        <section>
            <button type="button" onclick={() => (mais = !mais)} aria-expanded={mais} class="flex min-h-[28px] max-md:min-h-11 items-center gap-2 text-[13.5px] font-semibold hover:text-brand-text"><span class="h-3 w-3 text-ink-mute transition-transform {mais ? 'rotate-180' : ''}"><Icone nome="seta" peso={2.2} /></span>Endereço, nota fiscal e observações</button>
            {#if mais}
                <div transition:slide={{ duration: 160 }} class="mt-3 {grade}">
                    <div><label for="{uid}-cep" class={rotulo}>CEP</label><input id="{uid}-cep" type="text" inputmode="numeric" bind:value={d.cep} oninput={() => (naoAchou = null)} onblur={buscarCep} maxlength="10" autocomplete="off" placeholder="Preenche a rua" class={campo}>
                        {#if procurando === 'cep'}<p role="status" class="{nota} text-ink-mute">Buscando o endereço…</p>{:else if naoAchou === 'cep'}<p role="status" class="{nota} text-ink-mute">Não achei este CEP. Preencha à mão.</p>{/if}</div>
                    {@render texto('logradouro', 'Logradouro', 255)}{@render texto('numero', 'Número', 20)}{@render texto('complemento', 'Complemento', 100)}{@render texto('bairro', 'Bairro', 100)}
                    {#if !nasceLa}{@render local()}{/if}
                    {@render texto('inscricao_estadual', 'Inscrição estadual', 30)}{@render texto('inscricao_municipal', 'Inscrição municipal', 30)}
                    <div><label for="{uid}-recebe" class={rotulo}>Recebe por</label><select id="{uid}-recebe" bind:value={d.recebe} class={campo}><option value="faturado">Faturado</option><option value="boleto">Boleto</option></select></div>
                    <div><label for="{uid}-desde" class={rotulo}>Cliente desde</label><input id="{uid}-desde" type="date" bind:value={d.desde} class={campo}></div>
                    <label class="sm:col-span-2 flex min-h-[28px] max-md:min-h-11 items-center gap-2.5 text-[13px]"><input type="checkbox" bind:checked={d.nota_fiscal} class="h-4 w-4 rounded border-btn-line bg-input text-brand">Emite nota fiscal para ele</label>
                    <div class="sm:col-span-2"><label for="{uid}-observacoes" class={rotulo}>Observações</label><textarea id="{uid}-observacoes" bind:value={d.observacoes} rows="2" maxlength="10000" class="block w-full min-h-[62px] max-h-[220px] px-2.5 py-2 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px] leading-[1.45] resize-none [field-sizing:content]"></textarea></div>
                </div>
            {/if}
        </section>
    </div>
</Janela>
