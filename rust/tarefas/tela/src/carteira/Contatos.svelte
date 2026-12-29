<script lang="ts" generics="T extends { principal: boolean; financeiro?: boolean }">
    import { whatsapp } from '../funil/formato';
    import Icone from '../Icone.svelte';
    import Secao from './Secao.svelte';

    /** A lista de e-mails ou de telefones. Cada mudança grava a lista inteira: só um é o principal. */
    let { titulo, lista, campo, nome, exemplo, arrumar, tipo, maximo, edita, salvar }: {
        titulo: string; lista: T[]; campo: keyof T & string; nome: string; exemplo: string; arrumar: (t: string) => string; tipo: 'email' | 'tel'; maximo: number; edita: boolean; salvar: (l: T[]) => Promise<boolean>;
    } = $props();
    let abrindo = $state(false);
    let novo = $state('');
    let indo = $state(false);
    const de = (x: T) => String(x[campo]);
    async function gravar(l: T[]) {
        indo = true;
        const deu = await salvar(l);
        indo = false;
        return deu;
    }
    const fechar = () => { novo = ''; abrindo = false; };
    async function incluir() {
        const texto = arrumar(novo);
        if (!texto || indo) return;
        if (lista.some((x) => de(x) === texto)) return void fechar();
        const item = { [campo]: texto, principal: !lista.length, ...(tipo === 'email' ? { financeiro: false } : {}) } as unknown as T;
        if (await gravar([...lista, item])) fechar();
    }
    async function corrigir(el: HTMLInputElement, i: number) {
        const digitado = el.value;
        const texto = arrumar(digitado);
        if (texto !== de(lista[i]!) && !await gravar(texto ? lista.map((x, k) => (k === i ? { ...x, [campo]: texto } : x)) : lista.filter((_, k) => k !== i)) && el.value === digitado) el.value = de(lista[i]!);
    }
    const linha = 'h-[30px] max-md:h-11 min-w-0 flex-1 truncate max-md:basis-full rounded-control border !border-transparent !bg-transparent px-2 -ml-2 py-0 text-[13px] max-md:text-[16px] font-medium transition hover:!bg-chip focus:!border-brand focus:!bg-input';
    const marca = 'shrink-0 h-[24px] max-md:h-9 px-2 rounded-badge border text-[12px] font-medium whitespace-nowrap transition disabled:pointer-events-none';
    const ligada = 'border-transparent bg-nav-active text-brand-text';
    const solta = 'border-line text-ink-mute hover:border-brand hover:text-brand-text';
    const atalho = 'shrink-0 px-1 text-[12.5px] font-medium text-brand-text hover:underline max-md:py-3';
    const botao = 'h-[34px] max-md:h-11 px-3 rounded-control text-[12.5px] font-semibold transition disabled:pointer-events-none';
</script>

{#snippet ao_lado()}{#if edita && !abrindo}<button type="button" onclick={() => (abrindo = true)} class="inline-flex h-[28px] max-md:h-11 items-center gap-1.5 rounded-control px-2 text-[12.5px] font-medium text-brand-text transition hover:bg-chip"><span class="h-3 w-3"><Icone nome="mais" peso={2.2} /></span>Incluir {nome.toLowerCase()}</button>{/if}{/snippet}

<Secao {titulo} {ao_lado}>
    {#if lista.length || abrindo}
        <ul class="rounded-lg border border-line bg-panel divide-y divide-[color:var(--rule)]">
            {#each lista as x, i (de(x))}
                {const zap = $derived(tipo === 'tel' ? whatsapp(de(x)) : null)}
                <li class="flex min-h-[44px] items-center gap-2 px-3.5 py-1 max-md:flex-wrap">
                    {#if edita}<input type={tipo} value={de(x)} maxlength={maximo} aria-label="{nome} {i + 1}" title={de(x)} autocomplete="off" disabled={indo} onkeydown={(e) => { if (e.key === 'Enter') e.currentTarget.blur(); }} onchange={(e) => corrigir(e.currentTarget, i)} class={linha}>
                    {:else}<span class="min-w-0 flex-1 text-[13.5px] font-medium [overflow-wrap:anywhere]">{de(x)}</span>{/if}
                    {#if lista.length > 1 && (edita || x.principal)}<button type="button" aria-pressed={x.principal} disabled={!edita || indo || x.principal} onclick={() => gravar(lista.map((y, k) => ({ ...y, principal: k === i })))}
                            class="{marca} {x.principal ? ligada : solta}">Principal</button>{/if}
                    {#if tipo === 'email' && (edita || x.financeiro)}<button type="button" aria-pressed={!!x.financeiro} disabled={!edita || indo} title="Recebe as cobranças" onclick={() => gravar(lista.map((y, k) => (k === i ? { ...y, financeiro: !y.financeiro } : y)))}
                            class="{marca} {x.financeiro ? ligada : solta}">Financeiro</button>{/if}
                    {#if tipo === 'email'}<a href="mailto:{de(x)}" class={atalho}>Escrever</a>
                    {:else}<a href={zap ?? `tel:${de(x).replace(/[^\d+]/g, '')}`} target={zap ? '_blank' : undefined} rel="noopener noreferrer" class={atalho}>{zap ? 'WhatsApp' : 'Ligar'}</a>{/if}
                    {#if edita}<button type="button" disabled={indo} onclick={() => gravar(lista.filter((_, k) => k !== i))} aria-label="Tirar {de(x)}" title="Tirar" class="-mr-1.5 shrink-0 h-[26px] w-[26px] max-md:h-11 max-md:w-9 flex items-center justify-center rounded-badge text-ink-faint transition hover:bg-chip hover:text-crit"><span class="h-3 w-3"><Icone nome="fechar" peso={2} /></span></button>{/if}
                </li>
            {/each}
            {#if abrindo}
                <li class="px-3.5 py-2.5">
                    <form onsubmit={(e) => { e.preventDefault(); incluir(); }} class="flex flex-wrap justify-end gap-1.5">
                        <input type={tipo} bind:value={novo} maxlength={maximo} aria-label="Novo {nome.toLowerCase()}" placeholder={exemplo} autocomplete="off" {@attach (el) => el.focus()}
                               onkeydown={(e) => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); fechar(); } }} class="h-[34px] max-md:h-11 min-w-0 flex-1 max-md:basis-full rounded-control border-line bg-input px-2.5 py-0 text-[13.5px] max-md:text-[16px] placeholder:text-ink-faint">
                        <button type="button" onclick={fechar} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Cancelar</button>
                        <button type="submit" disabled={indo || !novo.trim()} class="{botao} bg-brand text-on-brand hover:bg-brand-bright disabled:opacity-45">Incluir</button>
                    </form>
                </li>
            {/if}
        </ul>
    {:else}<p class="rounded-lg border border-dashed border-line px-3.5 py-3 text-[13px] text-ink-mute">Nenhum {nome.toLowerCase()} cadastrado.</p>{/if}
</Secao>
