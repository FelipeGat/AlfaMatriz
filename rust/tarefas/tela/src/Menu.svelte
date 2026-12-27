<script lang="ts">
    // Um arquivo por tema, como em `components/application-logo`; quem esconde o outro é o `app.css`.
    import palavraClaro from '../../../../public/alfamatriz.png';
    import palavraEscuro from '../../../../public/alfamatriz-escuro.png';
    import marcaClaro from '../../../../public/icon-matriz-claro.svg';
    import marcaEscuro from '../../../../public/icon-matriz-escuro.svg';
    import { sair } from './api';
    import IconeDoSistema from './IconeDoSistema.svelte';
    import { focar, moldura } from './moldura.svelte';
    import { quadro } from './quadro.svelte';
    import SinoBotao from './SinoBotao.svelte';
    import type { ItemDoMenu } from './tipos';
    import { ui } from './ui.svelte';

    // As classes são as de `layouts/navigation.blade.php`: quem troca de tela não pode ver o menu mudar.
    const linha = 'group flex items-center gap-3 h-item text-[13.5px] font-medium transition-colors border-l-[3px] px-[13px] my-[3px] rail:lg:my-0 rail:lg:justify-center rail:lg:pl-0 rail:lg:pr-[3px] max-md:my-0 max-md:h-11 max-md:border-l-0 max-md:px-4 max-md:text-[16px] max-md:font-normal max-md:border-b max-md:border-b-rule max-md:last:border-b-0';
    const redondo = 'h-[30px] w-[30px] max-md:h-11 max-md:w-11 shrink-0 rounded-ctl text-ink-mute hover:text-ink hover:bg-chip transition flex items-center justify-center';
    const daConta = 'flex w-full items-center gap-2.5 px-3 py-2.5 max-md:min-h-11 text-[13px] text-ink-dim transition';
    const daqui = (i: ItemDoMenu) => !!i.tela && i.tela === ui.tela;
</script>

{#if moldura.gaveta}<button type="button" tabindex="-1" aria-hidden="true" onclick={() => (moldura.gaveta = false)} class="fixed inset-0 z-30 cursor-default bg-black/60 lg:hidden"></button>{/if}

<aside class="fixed inset-y-0 left-0 z-40 shrink-0 flex flex-col bg-panel border-r border-line w-sidebar rail:lg:w-rail max-md:w-full max-md:bg-canvas max-md:border-r-0
              transition-[transform,visibility] duration-200 ease-in-out motion-reduce:transition-none lg:sticky lg:top-0 lg:h-dvh lg:transition-[width] lg:duration-rail lg:ease-out overflow-hidden
              {moldura.gaveta ? '' : 'max-lg:-translate-x-full max-lg:invisible'}">
    <div class="h-topbar shrink-0 flex items-center gap-2.5 border-b border-line px-4 rail:lg:px-0 rail:lg:justify-center max-md:h-auto max-md:border-b-0 max-md:pt-[calc(14px+env(safe-area-inset-top))] max-md:pb-1">
        <a href={moldura.endereco({ caminho: quadro.menu?.inicio ?? undefined })} class="flex items-center gap-2.5 min-w-0 max-md:min-h-11">
            <span role="img" aria-label="AlfaMatriz" class="inline-flex items-center gap-2">
                <img src={marcaEscuro} alt="" class="marca-escuro h-5 w-5 rail:lg:h-7 rail:lg:w-7 shrink-0">
                <img src={marcaClaro} alt="" class="marca-claro h-5 w-5 rail:lg:h-7 rail:lg:w-7 shrink-0">
                <img src={palavraEscuro} alt="" class="marca-escuro h-[15px] rail:lg:hidden w-auto shrink-0">
                <img src={palavraClaro} alt="" class="marca-claro h-[15px] rail:lg:hidden w-auto shrink-0">
            </span>
        </a>
        <button type="button" onclick={() => (moldura.gaveta = false)} aria-label="Fechar menu" class="{redondo} ml-auto lg:hidden max-md:hidden"><span class="h-4 w-4"><IconeDoSistema nome="x-mark" /></span></button>
    </div>

    <nav id="menu-principal" aria-label="Menu principal" class="flex-1 overflow-y-auto overscroll-contain py-2 max-md:pb-4">
        <h2 class="md:hidden px-4 pt-1 pb-2 font-display text-[28px] font-semibold leading-tight text-ink">Mais</h2>
        {#each quadro.menu?.grupos ?? [] as grupo, i (grupo.nome)}
            {const fechado = $derived(moldura.fechados.includes(grupo.nome))}
            {#if i}<div class="hidden rail:lg:block h-px mx-[9px] my-[11px] bg-rule-strong"></div>{/if}
            <button type="button" onclick={() => moldura.trocarGrupo(grupo.nome)} aria-expanded={!fechado} aria-controls="menu-grupo-{i}"
                    class="flex w-full items-center justify-between px-[14px] pt-3 pb-1 font-mono text-[10.5px] font-semibold caixa-frase tracking-caps-max text-ink-faint hover:text-ink rail:lg:hidden max-md:px-8 max-md:pt-5 max-md:pb-1.5 max-md:text-[11px]">
                <span>{grupo.nome}</span>
                <span class="h-3 w-3 transition-transform {fechado ? '-rotate-90' : ''}"><IconeDoSistema nome="chevron-down" peso={1.5} /></span></button>
            <div id="menu-grupo-{i}" class="max-md:mx-4 max-md:overflow-hidden max-md:rounded-xl max-md:border max-md:border-line max-md:bg-panel {fechado ? 'hidden rail:lg:block' : ''}">
                {#each grupo.itens as item (item.rotulo)}
                    <a href={moldura.endereco(item)} onclick={(e) => moldura.seguir(e, item)} title={item.rotulo} aria-current={daqui(item) ? 'page' : undefined}
                       class="{linha} {daqui(item) ? 'bg-nav-active text-brand-text border-brand' : 'text-ink-dim border-transparent hover:bg-chip hover:text-ink'}">
                        <span class="h-[18px] w-[18px] shrink-0 {daqui(item) ? 'text-brand-text' : 'text-ink-mute group-hover:text-ink-dim'}"><IconeDoSistema nome={item.icone} /></span>
                        <span class="truncate rail:lg:hidden">{item.rotulo}</span>
                        <span class="md:hidden ml-auto h-4 w-4 shrink-0 text-ink-faint"><IconeDoSistema nome="chevron-right" peso={2} /></span>
                    </a>
                {/each}
            </div>
        {/each}
    </nav>

    {#if quadro.menu}
        <div class="shrink-0 flex items-center gap-2.5 border-t border-line px-[14px] py-3 rail:lg:flex-col rail:lg:px-2 rail:lg:gap-2 max-md:px-5 max-md:pb-[calc(96px+env(safe-area-inset-bottom))]">
            <button type="button" onclick={() => (moldura.conta = !moldura.conta)} aria-expanded={moldura.conta} title="Conta de {quadro.eu.nome}" aria-label="Conta de {quadro.eu.nome}"
                    class="group min-w-0 flex-1 rail:lg:flex-none flex items-center gap-2.5 max-md:min-h-11">
                <span class="h-[30px] w-[30px] shrink-0 rounded-full bg-brand/20 text-brand-text flex items-center justify-center text-[11.5px] font-semibold">{quadro.eu.nome.slice(0, 1).toUpperCase()}</span>
                <span class="min-w-0 truncate text-[12.5px] text-ink-dim group-hover:text-ink transition rail:lg:hidden">{quadro.eu.nome}</span></button>
            {#if quadro.menu.sino}<SinoBotao classe={redondo} />{/if}
            <button type="button" onclick={() => ui.trocarTema()} aria-label={ui.claro ? 'Usar tema escuro' : 'Usar tema claro'} title={ui.claro ? 'Tema escuro' : 'Tema claro'} class={redondo}>
                <span class="h-[18px] w-[18px]"><IconeDoSistema nome={ui.claro ? 'moon' : 'sun'} /></span></button>
        </div>
    {/if}
</aside>

<!-- Fora do menu: ele corta o que passa da borda, e recolhido tem 60px. -->
{#if moldura.conta && quadro.menu}
    <button type="button" tabindex="-1" aria-hidden="true" onclick={() => (moldura.conta = false)} class="fixed inset-0 z-[46] cursor-default"></button>
    <div {@attach focar} tabindex="-1" role="group" aria-label="Conta" class="fixed left-3 bottom-[62px] rail:lg:left-[calc(theme(spacing.rail)+12px)] rail:lg:bottom-3 z-50 w-[228px] rounded-panel border border-line bg-panel overflow-hidden outline-none shadow-xl max-md:bottom-[calc(150px+env(safe-area-inset-bottom))]">
        <div class="px-3 py-2.5 border-b border-rule">
            <p class="text-[13px] font-medium text-ink truncate">{quadro.eu.nome}</p>
            <p class="font-mono text-[11px] text-ink-faint truncate">{quadro.eu.email}</p>
        </div>
        <a href={quadro.casa + quadro.menu.conta} class="{daConta} hover:bg-chip hover:text-ink"><span class="h-4 w-4 shrink-0"><IconeDoSistema nome="settings" /></span>Configurações</a>
        <button type="button" onclick={() => sair('/logout')} class="{daConta} border-t border-rule hover:bg-crit-tint hover:text-crit"><span class="h-4 w-4 shrink-0"><IconeDoSistema nome="logout" /></span>Sair</button>
    </div>
{/if}

{#if quadro.menu}
    <nav class="abas-celular md:hidden" aria-label="Abas">
        {#each quadro.menu.abas as aba (aba.rotulo)}
            <a href={moldura.endereco(aba)} class="aba-celular {moldura.gaveta ? 'aba-celular--apagada' : ''}" data-ativa={daqui(aba) ? '' : undefined} aria-current={daqui(aba) ? 'page' : undefined}
               onclick={(e) => moldura.seguir(e, aba)}>
                <span class="aba-celular__icone"><IconeDoSistema nome={aba.icone} /></span><span>{aba.rotulo}</span></a>
        {/each}
        <button type="button" onclick={() => (moldura.gaveta = !moldura.gaveta)} aria-expanded={moldura.gaveta} aria-controls="menu-principal" data-ativa={moldura.gaveta ? '' : undefined} class="aba-celular">
            <span class="aba-celular__icone"><IconeDoSistema nome="ellipsis-horizontal" /></span><span>Mais</span></button>
    </nav>
{/if}
