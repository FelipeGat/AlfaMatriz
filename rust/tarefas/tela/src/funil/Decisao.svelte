<script lang="ts">
    import Modal from '../Modal.svelte';
    import { funil, PERDIDO } from './estado.svelte';
    import type { Estagio, Lead } from './tipos';

    let { pendente: p }: { pendente: { lead: Lead; para: Estagio } } = $props();
    let perdeu = $derived(p.para === PERDIDO);
    const fechar = () => (funil.pendente = null);
    function decidir(motivo?: string) {
        // Fechar esvazia o pedido: guarda antes.
        const { lead, para } = p;
        fechar();
        funil.gravarMudanca(lead, para, motivo);
    }
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

<Modal {fechar} rotulo={perdeu ? 'Motivo da perda' : 'Virar cliente'} largura={420}>
    <div class="min-h-0 overflow-y-auto px-4 py-4">
        <h2 class="font-display text-[16px] font-semibold leading-[1.3] [overflow-wrap:anywhere]">{perdeu ? `Por que perdemos ${p.lead.nome}?` : `${p.lead.nome} vai virar cliente`}</h2>
        {#if perdeu}
            <div role="group" aria-label="Motivo" class="mt-3.5 grid grid-cols-2 gap-2">
                {#each funil.dados!.motivos as [chave, rotulo] (chave)}
                    <button type="button" onclick={() => decidir(chave)} class="min-h-[42px] max-md:min-h-12 rounded-control border border-btn-line px-3 text-left text-[13px] font-medium transition hover:border-crit hover:bg-crit-tint">{rotulo}</button>
                {/each}
            </div>
        {:else}
            <p class="mt-2 text-[13px] leading-[1.5] text-ink-dim">O cadastro dele é criado em Revendas e clientes, com os dados que estão aqui no lead.</p>
            {#if !p.lead.cpf_cnpj}<p class="mt-2 text-[13px] leading-[1.5] text-warn">Este lead está sem CPF ou CNPJ. Dá para completar depois, no cadastro do cliente.</p>{/if}
        {/if}
    </div>
    <footer class="shrink-0 flex items-center justify-end gap-2.5 px-4 py-3 border-t border-line bg-head max-md:pb-[calc(12px+env(safe-area-inset-bottom))]">
        <button type="button" onclick={fechar} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Cancelar</button>
        {#if !perdeu}<button type="button" onclick={() => decidir()} class="{botao} bg-brand text-on-brand hover:bg-brand-bright">Virar cliente</button>{/if}
    </footer>
</Modal>
