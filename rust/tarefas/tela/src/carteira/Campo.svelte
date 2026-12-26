<script lang="ts">
    import type { Snippet } from 'svelte';
    import Propriedade from '../Propriedade.svelte';

    /** Uma linha da ficha que se edita no lugar. Grava ao sair ou no Enter; recusada, volta ao que era. */
    let { rotulo, valor, salvar, edita, exemplo = '', maximo = 255, arrumar = (t) => t.trim(), mostrar = (t) => t, tipo = 'text', opcoes, falado, children }: {
        rotulo: string; valor: string | null; salvar: (v: string | null) => Promise<boolean>; edita: boolean; exemplo?: string; maximo?: number;
        arrumar?: (t: string) => string;
        /** Como o gravado aparece, quando é diferente do que se guarda. */
        mostrar?: (t: string) => string;
        tipo?: 'text' | 'email' | 'tel' | 'date';
        /** Com opções, é uma lista de escolher. `falado` é o que se lê quando nenhuma delas está marcada. */
        opcoes?: (readonly [string, string])[];
        falado?: string;
        /** Um atalho ao lado do valor: ligar, buscar o CEP. */
        children?: Snippet;
    } = $props();
    let escolhida = $derived(opcoes?.find((o) => o[0] === (valor ?? ''))?.[1]);
    let texto = $derived(valor ? mostrar(valor) : '');

    async function mudar(el: HTMLInputElement | HTMLSelectElement) {
        const novo = opcoes || tipo === 'date' ? el.value : arrumar(el.value);
        if (novo !== (valor ?? '') && !await salvar(novo || null)) el.value = opcoes ? valor ?? '' : texto;
        else if (!opcoes) el.value = novo ? mostrar(novo) : '';
    }
</script>

<Propriedade {rotulo} vazio={!valor} editavel={edita}>
    {#if opcoes}
        <span class="truncate" title={escolhida}>{escolhida ?? falado ?? '—'}</span>
        {#if edita}<select value={valor ?? ''} aria-label={rotulo} onchange={(e) => mudar(e.currentTarget)} class="absolute inset-0 h-full w-full cursor-pointer opacity-0">{#each opcoes as [v, r] (v)}<option value={v}>{r}</option>{/each}</select>{/if}
    {:else if edita}
        <input type={tipo} value={tipo === 'date' ? valor ?? '' : texto} maxlength={tipo === 'date' ? undefined : maximo} aria-label={rotulo} placeholder={exemplo} title={texto} autocomplete="off"
               onkeydown={(e) => { if (e.key === 'Enter') e.currentTarget.blur(); }} onchange={(e) => { if (tipo !== 'date' || !e.currentTarget.value || e.currentTarget.value > '1900') mudar(e.currentTarget); }}
               class="h-[30px] w-full min-w-0 truncate !border-0 !bg-transparent p-0 text-[13px] max-md:text-[16px] font-medium placeholder:font-normal placeholder:text-ink-faint focus:!ring-0 {valor ? '' : 'text-ink-faint'}">
    {:else}<span class="min-w-0 [overflow-wrap:anywhere]">{texto || '—'}</span>{/if}
    {@render children?.()}
</Propriedade>
