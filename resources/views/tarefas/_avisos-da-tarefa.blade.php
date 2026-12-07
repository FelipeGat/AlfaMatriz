@php
    /**
     * Os banners do topo do modal, na ordem do card: pergunta, retorno,
     * bloqueio. O veredito dos portões mora em `_proximo-passo`.
     *
     * Eles respondem "por que esta tarefa está parada" antes de qualquer campo.
     * Enterrados no meio do formulário, seriam lidos depois de a pessoa já ter
     * decidido o que veio fazer.
     *
     * Partial própria porque os três mudam sem que a tarefa mude de etapa —
     * perguntar, responder, travar e destravar acontecem com o modal aberto, e
     * é este bloco que volta redesenhado no JSON para ser trocado no lugar. O
     * resto do formulário fica onde está de propósito: é o que preserva o
     * título editado e o comentário ainda não publicado.
     *
     * Espera: $tarefa.
     */
@endphp

{{-- O arquivo (#208) vem antes dos outros três: é ele que explica por que a
     tarefa não está no quadro e por que o "Mover" sumiu. Desarquivar é envio
     próprio (`desarquivar-{id}`, em `_modais`), como o Destravar. --}}
@if ($tarefa->estaArquivada())
    <div class="px-[11px] py-[9px] rounded-[5px] border border-line border-l-2"
         style="background: var(--chip); border-left-color: rgb(var(--ink-mute))">
        <div class="flex items-center gap-2.5">
            <span class="h-3.5 w-3.5 shrink-0 text-ink-mute"><x-nav-icon name="arquivo" :peso="1.8" /></span>
            <span class="flex-1 min-w-0 text-[12.5px] text-ink">
                Arquivada · <span class="font-medium">{{ $tarefa->rotuloDoArquivamento() }}</span>
                <span class="text-ink-faint">
                    — {{ $tarefa->arquivadaPor ? 'por '.$tarefa->arquivadaPor->name.' ' : '' }}em {{ $tarefa->arquivada_em->format('d/m/Y') }}
                </span>
            </span>

            @if (auth()->user()?->podeTriarTarefas())
                <button type="submit" form="desarquivar-{{ $tarefa->id }}"
                        title="Volta para {{ \App\Models\Tarefa::rotuloDaEtapa($tarefa->status) }}"
                        class="shrink-0 h-6 px-2.5 rounded-tile border border-btn-line text-[11.5px] font-semibold
                               text-ink-dim transition hover:text-ink hover:bg-chip">
                    Desarquivar
                </button>
            @endif
        </div>

        @if (filled($tarefa->arquivamento_nota))
            <p class="mt-1.5 text-[12.5px] leading-[1.45] text-ink whitespace-pre-wrap">{{ $tarefa->arquivamento_nota }}</p>
        @endif

        <p class="mt-1.5 text-[11.5px] leading-[1.45] text-ink-faint">
            Fora do quadro, em {{ \App\Models\Tarefa::rotuloDaEtapa($tarefa->status) }}.
            @if ($tarefa->criadoPor)
                Um comentário de {{ $tarefa->criadoPor->name }} a traz de volta.
            @endif
        </p>
    </div>
@endif

@if ($tarefa->temPergunta())
    @php $perguntaParaMim = $tarefa->pergunta_para_id === auth()->id(); @endphp
    <div class="px-[11px] py-[9px] rounded-[5px] border border-l-2"
         style="background: var(--pergunta-tint); border-color: var(--pergunta-line);
                border-left-color: rgb(var(--pergunta))">
        <div class="flex items-center gap-2.5">
            <span class="h-3.5 w-3.5 shrink-0 text-pergunta"><x-nav-icon name="duvida" :peso="1.8" /></span>
            <span class="flex-1 min-w-0 text-[12.5px] font-medium text-ink">
                Aguardando resposta de {{ $perguntaParaMim ? 'você' : ($tarefa->perguntaPara?->name ?? 'alguém') }}
            </span>
            <span class="shrink-0 font-sans tabular text-[10.5px] whitespace-nowrap text-pergunta">
                {{ max(1, $tarefa->rodadas) }}ª rodada
            </span>
            {{-- A resposta se escreve na conversa, e é para lá que o botão leva. --}}
            @if ($perguntaParaMim)
                <button type="button"
                        x-on:click="$dispatch('close-modal', 'editar-tarefa-{{ $tarefa->id }}'); $dispatch('abrir-chat', {{ $tarefa->id }})"
                        class="shrink-0 h-6 px-2.5 rounded-tile border text-[11.5px] font-semibold text-pergunta transition hover:bg-chip"
                        style="border-color: var(--pergunta-line)">
                    Responder
                </button>
            @endif
        </div>

        @if ($tarefa->conversaEmpacada())
            <p class="mt-1.5 text-[11.5px] leading-[1.45] text-ink-dim">
                Três idas e voltas sem resolver costuma querer dizer que o PR está grande demais ou que
                a tarefa foi mal especificada — considere devolver para correção.
            </p>
        @endif
    </div>
@endif

{{--
    O retorno faltava aqui, e era o único dos três que só existia no card. Lá o
    motivo é clamp de duas linhas — quem abria a tarefa para LER o que reprovou
    encontrava o formulário sem nenhuma menção à devolução, e a única cópia
    inteira do texto estava no `title` da tarja. Por isso este não tem clamp: é
    este o lugar onde o motivo aparece por extenso, com as quebras de linha que
    quem escreveu deu.
--}}
@if ($tarefa->temRetorno())
    <div class="px-[11px] py-[9px] rounded-[5px] border border-l-2"
         style="background: var(--retorno-tint); border-color: var(--retorno-line);
                border-left-color: rgb(var(--retorno))">
        <div class="flex items-center gap-2.5">
            <span class="h-3.5 w-3.5 shrink-0" style="color: rgb(var(--retorno))">
                <x-nav-icon name="arrow-uturn-left" :peso="1.8" />
            </span>
            <span class="flex-1 min-w-0 font-mono text-[10.5px] font-semibold uppercase tracking-[0.08em]"
                  style="color: rgb(var(--retorno))">{{ $tarefa->rotuloDoRetorno() }}</span>
        </div>

        @if (filled($tarefa->retorno_motivo))
            <p class="mt-1.5 text-[12.5px] leading-[1.45] text-ink whitespace-pre-wrap">{{ $tarefa->retorno_motivo }}</p>
        @endif

        {{-- As imagens que vieram COM esta devolução — a metade do motivo que
             o texto não carrega. Elas também estão na seção de anexos, mas lá
             misturadas ao acervo inteiro da tarefa; aqui o banner responde
             "o que reprovou" com o print ao lado da frase. Mesma grade e
             mesmo par miniatura/original dos anexos (`_anexos`). --}}
        @if ($tarefa->retornoAnexos()->isNotEmpty())
            <div class="mt-2 grid grid-cols-4 gap-1.5">
                @foreach ($tarefa->retornoAnexos() as $imagem)
                    <a href="{{ $imagem->url }}" target="_blank" rel="noopener"
                       title="{{ $imagem->nome_original }} · {{ $imagem->tamanho_formatado }} · {{ $imagem->autor_nome }}"
                       class="block aspect-[4/3] rounded-[5px] border border-line bg-surface overflow-hidden
                              transition hover:border-brand">
                        <img src="{{ $imagem->url_miniatura }}" alt="{{ $imagem->nome_original }}"
                             loading="lazy" class="h-full w-full object-cover">
                    </a>
                @endforeach
            </div>
        @endif
    </div>
@endif

@if ($tarefa->estaBloqueada())
    <div class="flex items-center gap-2.5 px-[11px] py-[9px] rounded-[5px] border border-l-2"
         style="background: var(--bloqueio-tint); border-color: var(--bloqueio-line);
                border-left-color: rgb(var(--bloqueio))">
        <span class="h-3.5 w-3.5 shrink-0" style="color: rgb(var(--bloqueio))">
            <x-nav-icon name="cadeado-fechado" :peso="1.8" />
        </span>
        <span class="flex-1 min-w-0 text-[12.5px] text-ink">{{ $tarefa->bloqueio_motivo }}</span>
        <span class="shrink-0 font-sans tabular text-[10.5px] font-semibold whitespace-nowrap"
              style="color: rgb(var(--bloqueio))">{{ $tarefa->bloqueadaHa() }}</span>

        {{-- Destravar é envio próprio, e o formulário da tarefa não pode aninhar
             outro: o `form` aponta para fora, como o corrigir e o apagar da
             conversa. --}}
        <button type="submit" form="bloquear-tarefa-{{ $tarefa->id }}"
                class="shrink-0 h-6 px-2.5 rounded-tile border text-[11.5px] font-semibold transition hover:bg-chip"
                style="border-color: var(--bloqueio-line); color: rgb(var(--bloqueio))">
            Destravar
        </button>
    </div>
@endif
