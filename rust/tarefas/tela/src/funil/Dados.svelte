<script lang="ts">
    import Icone from '../Icone.svelte';
    import Marca from '../Marca.svelte';
    import Propriedade from '../Propriedade.svelte';
    import { quadro } from '../quadro.svelte';
    import { avisar } from '../recados.svelte';
    import { funil } from './estado.svelte';
    import { comoDocumento, comoTelefone, emCentavos, reais, whatsapp } from './formato';
    import type { Lead } from './tipos';

    let { lead: l, edita, salvar }: { lead: Lead; edita: boolean; salvar: (dados: object) => Promise<boolean> } = $props();
    let sistema = $derived(quadro.sistema(l.sistema));
    let sistemas = $derived([...quadro.sistemas.values()].filter((s) => (s.ativo && s.natureza === 'produto') || s.id === l.sistema));
    // A revenda desativada continua na lista deste lead, senão o campo mostraria outra.
    let revendas = $derived([...funil.dados!.revendas, ...(l.revenda && !funil.dados!.revendas.some((r) => r.id === l.revenda) ? [{ id: l.revenda, nome: l.revenda_nome ?? 'Revenda removida' }] : [])]);
    let origens = $derived([...new Set([...funil.dados!.origens, ...(l.origem ? [l.origem] : [])])]);
    let zap = $derived(l.telefone && whatsapp(l.telefone));

    const LISTA = 'absolute inset-0 h-full w-full cursor-pointer opacity-0';
    const LINHA = 'h-[30px] w-full min-w-0 truncate !border-0 !bg-transparent p-0 text-[13px] max-md:text-[16px] font-medium placeholder:font-normal placeholder:text-ink-faint focus:!ring-0';
    const contato = 'relative z-10 shrink-0 text-[12.5px] font-medium text-brand-text hover:underline underline-offset-2 max-md:py-3';
    type Campo = 'cpf_cnpj' | 'email' | 'telefone';
    async function mudar(el: HTMLInputElement, campo: Campo, arrumar: (t: string) => string) {
        const digitado = (el.value = arrumar(el.value));
        // O que se escreveu enquanto gravava não se apaga.
        if (!await salvar({ [campo]: digitado || null }) && el.value === digitado) el.value = l[campo] ?? '';
    }
    async function valorar(el: HTMLInputElement) {
        const digitado = el.value;
        const v = emCentavos(digitado);
        if (v === undefined) avisar('Escreva o valor assim: 1.500 ou 1.500,50.', true);
        else await salvar({ valor: v });
        if (el.value === digitado) el.value = l.valor === null ? '' : reais(l.valor);
    }
    async function escolher(el: HTMLSelectElement, dados: object, gravado: string) {
        if (!await salvar(dados)) el.value = gravado;
    }
    const numero = (v: string) => (v ? Number(v) : null);
    const enter = (e: KeyboardEvent) => { if (e.key === 'Enter') (e.currentTarget as HTMLElement).blur(); };
</script>

{#snippet linha(campo: Campo, rotulo: string, exemplo: string, maximo: number, arrumar: (t: string) => string, tipo: 'text' | 'email' | 'tel' = 'text')}
    {#if edita}<input type={tipo} value={l[campo] ?? ''} maxlength={maximo} aria-label={rotulo} placeholder={exemplo} title={l[campo]} autocomplete="off" onkeydown={enter} onchange={(e) => mudar(e.currentTarget, campo, arrumar)} class={LINHA}>
    {:else}<span class="min-w-0 break-words">{l[campo] ?? '—'}</span>{/if}
{/snippet}

<!-- No celular os campos têm 16px, para o iPhone não ampliar a tela: o resto acompanha. -->
<div class="grid sm:grid-cols-2 gap-x-6 max-md:[&>div>div]:text-[16px]">
    <Propriedade rotulo="Valor" vazio={l.valor === null} editavel={edita}>
        {#if edita}<input type="text" inputmode="decimal" value={l.valor === null ? '' : reais(l.valor)} aria-label="Valor" placeholder="Quanto vale" autocomplete="off" onfocus={(e) => e.currentTarget.select()} onkeydown={enter} onchange={(e) => valorar(e.currentTarget)} class="{LINHA} tabular">
        {:else}{l.valor === null ? '—' : reais(l.valor)}{/if}
    </Propriedade>
    <Propriedade rotulo="Interesse" editavel={edita}>
        <span class="truncate">{funil.interesse(l.interesse)}</span>
        {#if edita}<select value={l.interesse} aria-label="Interesse" class={LISTA} onchange={(e) => escolher(e.currentTarget, { interesse: e.currentTarget.value }, l.interesse)}>{#each funil.dados!.interesses as [v, r] (v)}<option value={v}>{r}</option>{/each}</select>{/if}
    </Propriedade>
    <Propriedade rotulo="Sistema" vazio={!sistema} editavel={edita}>
        {#if sistema}<Marca {sistema} /><span class="truncate">{sistema.nome}</span>{:else}{edita ? 'Escolher' : '—'}{/if}
        {#if edita}<select value={String(l.sistema ?? '')} aria-label="Sistema" class={LISTA} onchange={(e) => escolher(e.currentTarget, { sistema: numero(e.currentTarget.value) }, String(l.sistema ?? ''))}>
            <option value="">Nenhum</option>{#each sistemas as s (s.id)}<option value={String(s.id)}>{s.nome}</option>{/each}</select>{/if}
    </Propriedade>
    <Propriedade rotulo="Revenda" editavel={edita}>
        <span class="truncate" title={l.revenda_nome}>{l.revenda_nome ?? 'Venda direta'}</span>
        {#if edita}<select value={String(l.revenda ?? '')} aria-label="Revenda" class={LISTA} onchange={(e) => escolher(e.currentTarget, { revenda: numero(e.currentTarget.value) }, String(l.revenda ?? ''))}>
            <option value="">Venda direta</option>{#each revendas as r (r.id)}<option value={String(r.id)}>{r.nome}</option>{/each}</select>{/if}
    </Propriedade>
    <Propriedade rotulo="Telefone" vazio={!l.telefone} editavel={edita}>
        {@render linha('telefone', 'Telefone', 'Com DDD', 30, comoTelefone, 'tel')}
        {#if zap}<a href={zap} target="_blank" rel="noopener noreferrer" class={contato}>WhatsApp</a>{:else if l.telefone}<a href="tel:{l.telefone.replace(/[^\d+]/g, '')}" class={contato}>Ligar</a>{/if}
    </Propriedade>
    <Propriedade rotulo="E-mail" vazio={!l.email} editavel={edita}>
        {@render linha('email', 'E-mail', 'nome@empresa.com', 255, (t) => t.trim(), 'email')}
        {#if l.email}<a href="mailto:{l.email}" class={contato}>Escrever</a>{/if}
    </Propriedade>
    <Propriedade rotulo="CPF ou CNPJ" vazio={!l.cpf_cnpj} editavel={edita}>{@render linha('cpf_cnpj', 'CPF ou CNPJ', 'Só os números', 18, comoDocumento)}</Propriedade>
    <Propriedade rotulo="Origem" vazio={!l.origem} editavel={edita}>
        <span class="truncate">{l.origem ?? (edita ? 'Escolher' : '—')}</span>
        {#if edita}<select value={l.origem ?? ''} aria-label="Origem" class={LISTA} onchange={(e) => escolher(e.currentTarget, { origem: e.currentTarget.value || null }, l.origem ?? '')}><option value="">Não sei</option>{#each origens as o (o)}<option>{o}</option>{/each}</select>{/if}
    </Propriedade>
    <Propriedade rotulo="Vendedor" vazio={!l.vendedor} dica="Quem cadastrou o lead"><span class="truncate">{l.vendedor ?? 'Ninguém'}</span></Propriedade>
    {#if l.cliente}<Propriedade rotulo="Cliente"><a href={quadro.eu.clientes.ler ? `revendas?aba=clientes&cliente=${l.cliente}` : `${quadro.casa}/clientes?busca=${encodeURIComponent(l.nome)}`} class="inline-flex items-center gap-1.5 text-brand-text hover:underline underline-offset-2"><span class="h-3.5 w-3.5"><Icone nome="certo" /></span>Já tem cadastro</a></Propriedade>{/if}
</div>
