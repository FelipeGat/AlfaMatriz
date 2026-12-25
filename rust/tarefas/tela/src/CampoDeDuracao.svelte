<script lang="ts">
    import { duracao } from './dias';
    import Icone from './Icone.svelte';
    /** Quanto dura, em horas e minutos. As setas andam de 15 em 15; quem digita escreve 2h45, 2:45, 45 min ou 3. */
    let { min, mudar, parado, classe }: { min: number; mudar: (min: number) => void; parado: boolean; classe: string } = $props();
    /** O que está sendo digitado; fora disso, o campo mostra a duração escrita por extenso. */
    let digitado = $state<string | null>(null);

    function ler(texto: string) {
        const t = texto.trim().toLowerCase().replace(',', '.');
        const so = /^(\d+)\s*m(in)?$/.exec(t);
        const hm = /^(\d+)\s*[h:]\s*(\d{1,2})?\s*(m|min)?$/.exec(t);
        const horas = /^\d+(\.\d+)?$/.exec(t);
        const n = so ? Number(so[1]) : hm ? Number(hm[1]) * 60 + Number(hm[2] ?? 0) : horas ? Math.round(Number(t) * 60) : 0;
        return n >= 15 && n <= 1440 ? n : null;
    }
    function digitar(texto: string) {
        digitado = texto;
        const n = ler(texto);
        if (n) mudar(n);
    }
    function andar(sentido: 1 | -1) {
        digitado = null;
        // De uma duração quebrada, a primeira seta leva ao quarto de hora mais perto naquele sentido.
        const passo = sentido > 0 ? Math.floor(min / 15) + 1 : Math.ceil(min / 15) - 1;
        mudar(Math.min(1440, Math.max(15, passo * 15)));
    }
    function tecla(e: KeyboardEvent) {
        if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
        e.preventDefault();
        andar(e.key === 'ArrowUp' ? 1 : -1);
    }
    const seta = 'flex h-1/2 w-6 max-md:h-full max-md:w-10 items-center justify-center text-ink-mute transition enabled:hover:text-brand disabled:opacity-40';
</script>

<div class="relative w-[104px] max-md:w-[168px] shrink-0">
    <input type="text" value={digitado ?? duracao(min)} oninput={(e) => digitar(e.currentTarget.value)} onblur={() => (digitado = null)} onfocus={(e) => e.currentTarget.select()} onkeydown={tecla}
           disabled={parado} aria-label="Quanto dura" autocomplete="off" class="{classe} tabular !pr-7 max-md:!pr-[84px]">
    {#if !parado}
        <div class="absolute inset-y-[3px] right-[3px] flex flex-col max-md:flex-row-reverse">
            <button type="button" tabindex="-1" onclick={() => andar(1)} disabled={min >= 1440} aria-label="Mais 15 minutos" class={seta}><span class="h-3 w-3 max-md:h-4 max-md:w-4 -rotate-90"><Icone nome="proxima" peso={2.4} /></span></button>
            <button type="button" tabindex="-1" onclick={() => andar(-1)} disabled={min <= 15} aria-label="Menos 15 minutos" class={seta}><span class="h-3 w-3 max-md:h-4 max-md:w-4 rotate-90"><Icone nome="proxima" peso={2.4} /></span></button>
        </div>
    {/if}
</div>
