<script lang="ts">
    import { plural } from '../texto';
    import { funil, TEMPERATURAS } from './estado.svelte';
    import type { Lead } from './tipos';
    /** Há quantos dias o lead está no estágio, com a cor de quem esfriou. */
    let { lead: l, extenso = false }: { lead: Lead; extenso?: boolean } = $props();
    let dias = $derived(funil.dias(l));
    let t = $derived(funil.temperaturaDe(l));
    let cor = $derived(t && t !== 'quente' ? TEMPERATURAS[t].cor : null);
    let frase = $derived(dias ? `há ${plural(dias, 'dia', 'dias')}` : 'desde hoje');
</script>

<span class="shrink-0 rounded-badge px-1.5 py-0.5 tabular text-[11.5px] font-medium whitespace-nowrap" title="{funil.estagio(l.estagio).rotulo} {frase}{cor ? ` · ${t === 'frio' ? 'frio' : 'esfriando'}` : ''}"
      style={cor ? `background: rgb(var(--${cor}) / var(--tint-alpha)); color: rgb(var(--${cor}))` : 'background: var(--chip); color: rgb(var(--ink-mute))'}>{extenso ? `Em ${funil.estagio(l.estagio).rotulo} ${frase}` : dias ? plural(dias, 'dia', 'dias') : 'hoje'}</span>
