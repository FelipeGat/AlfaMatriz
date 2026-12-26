<script lang="ts" generics="T extends { principal: boolean; financeiro?: boolean }">
    import { whatsapp } from '../funil/formato';
    import Icone from '../Icone.svelte';

    /** A lista de e-mails ou de telefones. Cada mudança grava a lista inteira: só um é o principal. */
    let { lista, campo, nome, exemplo, arrumar, tipo, maximo, edita, salvar }: {
        lista: T[]; campo: keyof T & string; nome: string; exemplo: string; arrumar: (t: string) => string; tipo: 'email' | 'tel'; maximo: number; edita: boolean; salvar: (l: T[]) => Promise<boolean>;
    } = $props();
    let novo = $state('');
    let indo = $state(false);
    const de = (x: T) => String(x[campo]);
    async function gravar(l: T[]) {
        indo = true;
        const deu = await salvar(l);
        indo = false;
        return deu;
    }
    async function incluir() {
        const texto = arrumar(novo);
        if (!texto || indo) return;
        if (lista.some((x) => de(x) === texto)) return void (novo = '');
        const item = { [campo]: texto, principal: !lista.length, ...(tipo === 'email' ? { financeiro: false } : {}) } as unknown as T;
        if (await gravar([...lista, item])) novo = '';
    }
    async function corrigir(el: HTMLInputElement, i: number) {
        const texto = arrumar(el.value);
        if (texto !== de(lista[i]!) && !await gravar(texto ? lista.map((x, k) => (k === i ? { ...x, [campo]: texto } : x)) : lista.filter((_, k) => k !== i))) el.value = de(lista[i]!);
    }
    const linha = 'h-[34px] max-md:h-11 min-w-0 flex-1 truncate max-md:basis-full rounded-control border !border-transparent !bg-transparent px-2 -ml-2 py-0 text-[13px] max-md:text-[16px] font-medium transition hover:!bg-chip focus:!border-brand focus:!bg-input';
    const marca = 'shrink-0 h-[26px] max-md:h-11 px-2 rounded-badge text-[12px] font-medium whitespace-nowrap transition disabled:pointer-events-none';
</script>

<ul>
    {#each lista as x, i (de(x))}
        {const zap = $derived(tipo === 'tel' ? whatsapp(de(x)) : null)}
        <li class="flex items-center gap-1.5 max-md:flex-wrap">
            {#if edita}<input type={tipo} value={de(x)} maxlength={maximo} aria-label="{nome} {i + 1}" title={de(x)} autocomplete="off" disabled={indo} onkeydown={(e) => { if (e.key === 'Enter') e.currentTarget.blur(); }} onchange={(e) => corrigir(e.currentTarget, i)} class={linha}>
            {:else}<span class="min-w-0 flex-1 py-1.5 text-[13px] font-medium [overflow-wrap:anywhere]">{de(x)}</span>{/if}
            {#if tipo === 'email'}<a href="mailto:{de(x)}" class="shrink-0 px-1 text-[12.5px] font-medium text-brand-text hover:underline max-md:py-3">Escrever</a>
            {:else}<a href={zap ?? `tel:${de(x).replace(/[^\d+]/g, '')}`} target={zap ? '_blank' : undefined} rel="noopener noreferrer" class="shrink-0 px-1 text-[12.5px] font-medium text-brand-text hover:underline max-md:py-3">{zap ? 'WhatsApp' : 'Ligar'}</a>{/if}
            {#if tipo === 'email' && (edita || x.financeiro)}<button type="button" aria-pressed={!!x.financeiro} disabled={!edita || indo} title="Recebe as cobranças" onclick={() => gravar(lista.map((y, k) => (k === i ? { ...y, financeiro: !y.financeiro } : y)))}
                    class="{marca} {x.financeiro ? 'bg-nav-active text-brand-text' : 'text-ink-faint hover:bg-chip hover:text-ink-dim'}">Financeiro</button>{/if}
            {#if lista.length > 1 && (edita || x.principal)}<button type="button" aria-pressed={x.principal} disabled={!edita || indo || x.principal} onclick={() => gravar(lista.map((y, k) => ({ ...y, principal: k === i })))}
                    class="{marca} {x.principal ? 'bg-nav-active text-brand-text' : 'text-ink-faint hover:bg-chip hover:text-ink-dim'}">Principal</button>{/if}
            {#if edita}<button type="button" disabled={indo} onclick={() => gravar(lista.filter((_, k) => k !== i))} aria-label="Tirar {de(x)}" title="Tirar" class="shrink-0 h-[26px] w-[26px] max-md:h-11 max-md:w-9 flex items-center justify-center rounded-badge text-ink-faint transition hover:bg-chip hover:text-crit"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
        </li>
    {:else}{#if !edita}<li class="py-1.5 text-[13px] text-ink-mute">Nenhum</li>{/if}{/each}
</ul>
{#if edita}
    <form onsubmit={(e) => { e.preventDefault(); incluir(); }} class="mt-1 flex gap-1.5">
        <input type={tipo} bind:value={novo} maxlength={maximo} aria-label="Novo {nome.toLowerCase()}" placeholder={exemplo} autocomplete="off" class="h-[34px] max-md:h-11 min-w-0 flex-1 rounded-control border-line bg-input px-2.5 py-0 text-[13px] max-md:text-[16px] placeholder:text-ink-faint">
        <button type="submit" disabled={indo || !novo.trim()} class="h-[34px] max-md:h-11 px-3 rounded-control border border-btn-line text-[12.5px] font-semibold text-ink-dim transition hover:border-brand hover:text-brand disabled:opacity-45 disabled:pointer-events-none">Incluir</button>
    </form>
{/if}
