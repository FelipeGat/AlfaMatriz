{{--
    O cabeçalho da tarefa aberta: de que sistema ela é, o número, a Conversa e o
    menu ⋯; embaixo, o caminho das etapas com a atual marcada.

    O que se faz todo dia fica à vista; bloquear, marcar duplicada, arquivar e
    excluir moram no menu. Não sai da vista quando a tarefa rola: ação que rola
    para fora da tela é ação que ninguém acha.

    Espera as variáveis do `_detalhe`.
--}}
@php
    $itemDoMenu = 'flex w-full items-center gap-2.5 px-3 py-2.5 text-left text-[13px] text-ink-dim transition hover:bg-chip hover:text-ink';

    // A operacional não passa pelos portões; mostrar as três etapas que ela
    // nunca vai ter faria a tarefa parecer sempre no começo. A exceção é a que
    // virou operacional já dentro de um portão.
    $caminho = array_diff_key(\App\Models\Tarefa::STATUS, ['cancelada' => 1, 'concluida' => 1]);
    if (! $tarefa->passaPelosPortoes() && ! in_array($tarefa->status, \App\Models\Tarefa::PORTOES, true)) {
        $caminho = array_diff_key(\App\Models\Tarefa::STATUS, array_flip([...\App\Models\Tarefa::PORTOES, 'cancelada']));
    }
    if ($tarefa->status === 'cancelada') {
        $caminho = [];
    }
    $posicao = array_search($tarefa->status, array_keys($caminho), true);
    $posicao = $posicao === false ? count($caminho) : $posicao;
@endphp

<header class="sticky top-0 z-10 shrink-0 border-b border-rule bg-panel">
    <div class="flex h-[52px] items-center gap-1 border-b border-rule pl-4 pr-2.5 sm:pl-6">
        {{-- O número é o que se copia daqui para pedir a tarefa a alguém. --}}
        <p class="min-w-0 flex-1 truncate text-[12.5px] text-ink-mute">
            <span class="hidden sm:inline">{{ $tarefa->sistema?->nome ?? 'Sem sistema' }} <span class="px-1">/</span></span>
            @if ($tarefa->pai)
                <button type="button" @click="$dispatch('abrir-tarefa', {{ $tarefa->pai->id }})"
                        title="Subtarefa de {{ $tarefa->pai->codigo() }} · {{ $tarefa->pai->titulo }}"
                        class="font-mono transition hover:text-ink">{{ $tarefa->pai->codigo() }}</button>
                <span class="px-1">/</span>
            @endif
            <span class="font-mono font-medium text-ink">{{ $tarefa->codigo() }}</span>
        </p>

        <div class="flex shrink-0 items-center gap-1">
            {{-- A conversa do T3, onde a tarefa está sendo feita (T-942). A "Conversa"
                 ao lado é o chat do time, daqui mesmo. --}}
            @if ($tarefa->conversa_t3 && $usuario?->veConversasDoT3())
                <a href="{{ $tarefa->conversa_t3 }}" target="_blank" rel="noopener noreferrer"
                   data-conversa-t3 title="Abrir a conversa desta tarefa no T3"
                   class="h-[30px] px-2 rounded-control inline-flex items-center gap-1.5 whitespace-nowrap
                          text-[12.5px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink">
                    <span class="h-4 w-4"><x-nav-icon name="abrir-fora" :peso="1.8" /></span>
                    Abrir conversa
                </a>
            @endif

            @if ($podeVerAConversa)
            {{-- Fecha a tarefa antes de abrir o chat: ele é do canto da tela, e
                 com o modal por cima ficaria escondido. --}}
            <button type="button" title="Abrir no chat"
                    x-on:click="$dispatch('close-modal', 'editar-tarefa-{{ $tarefa->id }}'); $dispatch('abrir-chat', {{ $tarefa->id }})"
                    class="h-[30px] px-2 rounded-control inline-flex items-center gap-1.5
                           text-[12.5px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink">
                <span class="h-4 w-4"><x-nav-icon name="chat" :peso="1.8" /></span>
                Conversa
                @if ($novasNoChat)
                    <span class="rounded-full px-1.5 text-[10.5px] tabular" aria-label="{{ $novasNoChat }} mensagens novas"
                          style="background: rgb(var(--brand)); color: rgb(var(--on-brand))">{{ $novasNoChat }}</span>
                @endif
            </button>
            @endif

            <div class="relative"
                 @click.outside="menu = false; confirmandoExclusao = false"
                 @keydown.escape="if (menu) { $event.stopPropagation(); menu = false }">
                <button type="button" @click="menu = ! menu; confirmandoExclusao = false"
                        aria-label="Mais ações" title="Mais ações" :aria-expanded="menu"
                        class="h-[30px] w-[30px] rounded-control flex items-center justify-center
                               text-ink-dim transition hover:text-ink hover:bg-chip">
                    <span class="h-[18px] w-[18px]"><x-nav-icon name="ellipsis-horizontal" :peso="2" /></span>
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
                                {{-- Trancado depois do envio: a resposta demora (volta
                                     o bloco de modais inteiro), e o segundo clique
                                     de quem achou que nada aconteceu chegava depois
                                     da exclusão — e, por ser o envio mais recente,
                                     era o único que a tela aplicava: o modal ficava
                                     aberto com "tarefa não encontrada". --}}
                                :disabled="excluindo"
                                @click="if (excluindo) return; confirmandoExclusao ? (excluindo = true, $refs.excluir.click()) : confirmandoExclusao = true"
                                title="Excluir apaga o registro. Para encerrar com rastro, use Cancelar no menu Mover."
                                class="flex w-full items-center gap-2.5 border-t border-rule px-3 py-2.5 text-left text-[13px] font-medium transition"
                                :style="confirmandoExclusao
                                    ? 'background: rgb(var(--crit)); color: rgb(var(--on-brand))'
                                    : 'color: rgb(var(--crit))'">
                            <span class="h-4 w-4 shrink-0"><x-nav-icon name="trash" :peso="1.7" /></span>
                            <span x-text="excluindo ? 'Excluindo…' : (confirmandoExclusao ? 'Confirmar exclusão' : 'Excluir')"></span>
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
                class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-control
                       text-ink-dim transition hover:bg-chip hover:text-ink">
            <span class="h-[17px] w-[17px]"><x-nav-icon name="x-mark" :peso="1.8" /></span>
        </button>
    </div>

    {{-- No celular só cabe o nome da etapa atual, embaixo das barras. --}}
    @if ($caminho)
        <ol class="flex gap-1 px-4 pb-2 pt-2.5 sm:px-6" aria-label="Etapas">
            @foreach (array_values($caminho) as $i => $etapa)
                <li class="min-w-0 flex-1 text-[11.5px] {{ $i === $posicao ? 'font-semibold text-ink' : 'text-ink-faint' }}"
                    @if ($i === $posicao) aria-current="step" title="{{ $etapa }} · há {{ $tempoNaEtapa }} · desde {{ $entrouEm->format('d/m/Y H:i') }}" @endif>
                    <span class="block h-1 rounded-full"
                          style="background: {{ $i < $posicao ? 'rgb(var(--brand) / 0.45)' : ($i === $posicao ? 'rgb(var(--brand))' : 'var(--rule)') }}"></span>
                    <span class="mt-1.5 hidden whitespace-nowrap sm:block">{{ $etapa }}</span>
                </li>
            @endforeach
        </ol>
        <p class="px-4 pb-2 text-[12px] font-semibold text-ink sm:hidden">{{ \App\Models\Tarefa::rotuloDaEtapa($tarefa->status) }}</p>
    @else
        <p class="px-4 py-2.5 text-[12px] font-semibold text-ink sm:px-6">Cancelada</p>
    @endif
</header>
