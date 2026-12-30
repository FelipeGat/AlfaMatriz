<script lang="ts">
    import { onMount } from 'svelte';
    import { manterLogin, sair } from './api';
    import Modal from './Modal.svelte';
    import { plural } from './texto';
    import { guardar } from './ui.svelte';

    /** `olhando`: o quadro em tela cheia é para ser visto, sem ninguém mexer no mouse (T-994). */
    let { minutos, olhando = false }: { minutos: number; olhando?: boolean } = $props();
    const CHAVE = 'alfamatriz:atividade';
    // Sai um pouco antes de o login vencer, e avisa um minuto antes de sair.
    let limite = $derived((minutos - Math.max(1, Math.min(10, Math.floor(minutos / 4)))) * 60);
    let faltam = $state(Infinity);
    let ultima = Date.now();
    let gravada = Date.now();
    const RENOVA = 5 * 60_000;
    let renovada = 0;

    function mexeu(e?: Event) {
        // Com o aviso na tela, só o botão conta: um esbarrão no mouse não é resposta.
        if (faltam <= 60 && e) return;
        contar(!e);
    }
    function contar(gravar = false) {
        ultima = Date.now();
        if (ultima - gravada > 30_000 || gravar) {
            gravada = ultima;
            guardar(CHAVE, String(ultima));
        }
    }
    function conferir() {
        // Conta como uso: a outra aba parada também não derruba, e ao sair da tela cheia o prazo recomeça dali.
        if (olhando) contar();
        let outraAba = 0;
        try { outraAba = Number(localStorage.getItem(CHAVE)) || 0; } catch { /* só esta aba */ }
        const agora = Date.now();
        const parada = agora - Math.max(ultima, Math.min(outraAba, agora));
        faltam = Math.ceil(limite - parada / 1000);
        if (faltam <= 0) return sair();
        // Só com alguém do outro lado: tela esquecida não segura o login.
        if (parada < RENOVA && agora - renovada >= RENOVA) {
            renovada = agora;
            manterLogin();
        }
    }
    onMount(() => {
        mexeu();
        const relogio = setInterval(conferir, 1000);
        const eventos = ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart'];
        for (const e of eventos) addEventListener(e, mexeu, { passive: true });
        return () => {
            clearInterval(relogio);
            for (const e of eventos) removeEventListener(e, mexeu);
        };
    });
    function continuar() {
        mexeu();
        faltam = limite;
    }
    const botao = 'h-[34px] max-md:h-11 px-3.5 rounded-control text-[12.5px] font-semibold transition';
</script>

{#if faltam <= 60}
    <Modal fechar={continuar} fechaFora={false} rotulo="Sua sessão está prestes a expirar" largura={420}>
        <div class="p-5">
            <h2 class="font-display text-[16px] font-semibold">Sua sessão está prestes a expirar</h2>
            <p class="mt-2 text-[13.5px] leading-[1.5] text-ink-dim">Por segurança, você será desconectado em <strong class="tabular text-ink">{plural(Math.max(0, faltam), 'segundo', 'segundos')}</strong>. O que estiver aberto e não salvo será perdido.</p>
            <div class="mt-4 flex justify-end gap-2.5">
                <button type="button" onclick={() => sair()} class="{botao} border border-btn-line text-ink-dim hover:text-ink">Sair agora</button>
                <button type="button" onclick={continuar} {@attach (el) => el.focus()} class="{botao} bg-brand text-on-brand hover:bg-brand-bright">Continuar conectado</button>
            </div>
        </div>
    </Modal>
{/if}
