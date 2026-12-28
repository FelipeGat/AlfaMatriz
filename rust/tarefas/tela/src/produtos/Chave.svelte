<script lang="ts">
    import Dado from '../carteira/Dado.svelte';
    import { produtos } from './estado.svelte';
    import type { Produto } from './tipos';

    /** A chave só entra: o que está gravado nunca volta para a tela. Trocar por engano desliga a ligação, e por isso há um botão. */
    let { p, edita }: { p: Produto; edita: boolean } = $props();
    let aberto = $state(false);
    let chave = $state('');
    let indo = $state(false);
    const fechar = () => { aberto = false; chave = ''; };
    async function salvar(e: SubmitEvent) {
        e.preventDefault();
        if (indo || !chave.trim()) return;
        indo = true;
        if (await produtos.mandar('PUT', String(p.id), { chave })) fechar();
        indo = false;
    }
    const link = 'shrink-0 text-[12.5px] font-medium text-brand-text hover:underline max-md:min-h-11';
</script>

<Dado rotulo="Chave de integração" casas="col-span-6" vazio={!p.tem_chave && !aberto}>
    {#if aberto}
        <form onsubmit={salvar} class="flex w-full flex-wrap items-center gap-3">
            <input type="password" bind:value={chave} required maxlength="4000" autocomplete="new-password" aria-label="Nova chave de integração" {@attach (el) => el.focus()} onkeydown={(e) => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); fechar(); } }}
                   class="h-8 max-md:h-11 min-w-[160px] flex-1 rounded-control border-line bg-input px-2.5 py-0 text-[13.5px] max-md:text-[16px]">
            <button type="submit" disabled={indo} class={link}>{indo ? 'Gravando…' : 'Gravar'}</button><button type="button" onclick={fechar} class="{link} !text-ink-mute">Cancelar</button>
        </form>
    {:else}
        <span class="flex-1">{p.tem_chave ? 'Guardada' : 'Nenhuma'}</span>
        {#if edita}<button type="button" onclick={() => (aberto = true)} class={link}>{p.tem_chave ? 'Trocar' : 'Colocar'}</button>{/if}
    {/if}
</Dado>
