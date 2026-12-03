{{--
    O cabeçalho da tarefa aberta: número e etapa, Conversa, Editar e o menu ⋯,
    com o título embaixo.

    O que se faz todo dia fica à vista; bloquear, marcar duplicada, arquivar e
    excluir moram no menu. Antes eram seis botões espalhados pela tela, e o que
    se faz uma vez por mês disputava a leitura com a tarefa.

    Aqui e não no rodapé porque o cabeçalho não sai da vista: ação que rola para
    fora da tela é ação que ninguém acha.

    Espera as variáveis do `_form`.
--}}
@php
    $itemDoMenu = 'flex w-full items-center gap-2.5 px-3 py-2.5 text-left text-[13px] text-ink-dim transition hover:bg-chip hover:text-ink';
    $etapa = \App\Models\Tarefa::rotuloDaEtapa($tarefa->status);
@endphp

<header class="sticky top-0 z-10 shrink-0 px-4 py-3.5 border-b border-line bg-panel">
    <div class="flex items-center gap-2">
        <span class="h-[7px] w-[7px] shrink-0 rounded-full"
              style="background: rgb(var(--{{ $corDaEtapa }}))"></span>

        {{-- O número abre a linha porque é o que se copia daqui para pedir a
             tarefa a alguém. O instante exato em que a etapa começou fica na
             dica: quem precisa dele é quem está conferindo. --}}
        <span class="min-w-0 flex-1 truncate font-mono text-[11px] uppercase tracking-[0.08em] text-ink-mute"
              title="{{ $tarefa->codigo() }} · {{ $etapa }} · há {{ $tempoNaEtapa }} · desde {{ $entrouEm->format('d/m/Y H:i') }}">
            {{-- No celular só o número cabe inteiro; a etapa está no rodapé. --}}
            {{ $tarefa->codigo() }}<span class="hidden sm:inline"> · {{ $etapa }}</span>
        </span>

        <div class="flex shrink-0 items-center gap-2" x-show="! editando">
            @if ($podeVerAConversa)
            {{-- Fecha a tarefa antes de abrir o chat: ele é do canto da tela, e
                 com o modal por cima ficaria escondido. --}}
            <button type="button" title="Abrir no chat"
                    x-on:click="$dispatch('close-modal', 'editar-tarefa-{{ $tarefa->id }}'); $dispatch('abrir-chat', {{ $tarefa->id }})"
                    class="h-[30px] px-3 rounded-control bg-brand text-on-brand inline-flex items-center gap-1.5
                           text-[12.5px] font-semibold transition hover:bg-brand-bright">
                <span class="h-3.5 w-3.5"><x-nav-icon name="chat" :peso="1.8" /></span>
                Conversa
                @if ($novasNoChat)
                    <span class="rounded-full px-1.5 text-[10.5px] tabular" aria-label="{{ $novasNoChat }} mensagens novas"
                          style="background: rgb(var(--on-brand)); color: rgb(var(--brand))">{{ $novasNoChat }}</span>
                @endif
            </button>
            @endif

            <button type="button" @click="editar()" aria-label="Editar" title="Editar"
                    class="h-[30px] px-2.5 sm:px-3 rounded-control border border-btn-line inline-flex items-center gap-1.5
                           text-[12.5px] font-semibold text-ink transition hover:bg-chip">
                <span class="h-3.5 w-3.5"><x-nav-icon name="pencil" :peso="1.8" /></span>
                <span class="hidden sm:inline">Editar</span>
            </button>

            <div class="relative"
                 @click.outside="menu = false; confirmandoExclusao = false"
                 @keydown.escape="if (menu) { $event.stopPropagation(); menu = false }">
                <button type="button" @click="menu = ! menu; confirmandoExclusao = false"
                        aria-label="Mais ações" title="Mais ações" :aria-expanded="menu"
                        class="h-[30px] w-[30px] rounded-control border border-btn-line flex items-center justify-center
                               text-ink-mute transition hover:text-ink hover:bg-chip">
                    <span class="h-4 w-4"><x-nav-icon name="ellipsis-horizontal" :peso="2" /></span>
                </button>

                <div x-show="menu" x-cloak role="menu"
                     class="absolute right-0 top-full mt-1 w-[228px] rounded-panel border border-line bg-panel-raised overflow-hidden">
                    <button type="button" role="menuitem" x-show="! bloqueada" @click="abrirAcao('bloquear')" class="{{ $itemDoMenu }}">
                        <span class="h-4 w-4 shrink-0"><x-nav-icon name="cadeado-fechado" :peso="1.7" /></span>
                        Marcar como bloqueada
                    </button>
                    <button type="submit" role="menuitem" x-show="bloqueada" form="bloquear-tarefa-{{ $tarefa->id }}"
                            @click="menu = false" class="{{ $itemDoMenu }}">
                        <span class="h-4 w-4 shrink-0"><x-nav-icon name="cadeado-aberto" :peso="1.7" /></span>
                        Destravar tarefa
                    </button>

                    @if ($podeMarcarDuplicada)
                        <button type="button" role="menuitem" @click="abrirAcao('duplicada')" class="{{ $itemDoMenu }}"
                                title="É o mesmo pedido de outra tarefa?">
                            <span class="h-4 w-4 shrink-0"><x-nav-icon name="view-list" :peso="1.7" /></span>
                            Marcar como duplicada
                        </button>
                    @endif

                    @if ($podeArquivar)
                        <button type="button" role="menuitem" @click="abrirAcao('arquivar')" class="{{ $itemDoMenu }}"
                                title="Não vai andar agora? Arquivar">
                            <span class="h-4 w-4 shrink-0"><x-nav-icon name="arquivo" :peso="1.7" /></span>
                            Arquivar
                        </button>
                    @endif

                    {{--
                        Excluir em DOIS passos, e o segundo se anuncia no próprio
                        botão. É a única ação do quadro sem desfazer, e a nota
                        diz a diferença para cancelar — sem ela as duas palavras
                        são sinônimas na cabeça de quem lê, e uma apaga o
                        histórico que a outra existe para guardar.
                    --}}
                    @if ($podeTriar)
                        <button type="button" role="menuitem"
                                @click="confirmandoExclusao ? $refs.excluir.click() : confirmandoExclusao = true"
                                title="Excluir apaga o registro. Para encerrar com rastro, use Cancelar no menu Mover."
                                class="flex w-full items-center gap-2.5 border-t border-rule px-3 py-2.5 text-left text-[13px] font-medium transition"
                                :style="confirmandoExclusao
                                    ? 'background: rgb(var(--crit)); color: rgb(var(--on-brand))'
                                    : 'color: rgb(var(--crit))'">
                            <span class="h-4 w-4 shrink-0"><x-nav-icon name="trash" :peso="1.7" /></span>
                            <span x-text="confirmandoExclusao ? 'Confirmar exclusão' : 'Excluir'"></span>
                        </button>

                        {{-- O envio de verdade mora fora do formulário da tarefa:
                             aninhar formulário é HTML inválido e o navegador
                             descarta o de dentro. --}}
                        <button type="submit" form="excluir-tarefa-{{ $tarefa->id }}" x-ref="excluir" class="hidden"></button>

                        <p x-show="confirmandoExclusao" x-cloak class="px-3 py-2 text-[11.5px] leading-[1.35]"
                           style="color: rgb(var(--crit))">
                            Apaga o registro. Para encerrar com rastro, cancele pelo menu Mover.
                        </p>
                    @endif
                </div>
            </div>
        </div>

        <button type="button" @click="$dispatch('close')" aria-label="Fechar"
                class="shrink-0 h-[26px] w-[26px] rounded-tile flex items-center justify-center
                       text-ink-mute transition hover:text-ink">
            <span class="h-[13px] w-[13px]"><x-nav-icon name="x-mark" :peso="2" /></span>
        </button>
    </div>

    {{-- Título longo (os do vigia de logs trazem o erro inteiro) diminui em vez de
         ser cortado: três linhas grandes tomavam o lugar da tarefa. --}}
    <h3 x-show="! editando" class="mt-1.5 font-display {{ mb_strlen($tarefa->titulo) > 80 ? 'text-[15px]' : 'text-[18px]' }} font-semibold leading-[1.3] text-ink break-words">{{ $tarefa->titulo }}</h3>
    <h3 x-show="editando" x-cloak class="mt-1.5 font-display text-[18px] font-semibold leading-[1.3] text-ink">Editar tarefa</h3>
</header>
