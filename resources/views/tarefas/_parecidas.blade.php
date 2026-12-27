@php
    /**
     * Duplicidade no modal da tarefa (#205): o lembrete da triagem e o gesto de
     * marcar duplicada. O vínculo já feito mora em `_duplicidade`.
     *
     * O lembrete é uma linha que abre no clique, e só existe quando há tarefa
     * parecida (pedido do dono em 03/12/2026): aberto e no topo, ele empurrava
     * para baixo o que a pessoa veio ler.
     *
     * O lembrete aparece só na fila (Aberta) e só para quem triaga, porque é a
     * hora em que as três perguntas mudam alguma coisa: depois de direcionada,
     * descobrir que o sistema estava errado já custou o trabalho de alguém. Foi
     * o que aconteceu com a #185 — aberta no AlfaControl, que não tem Wellhub, e
     * pedida de novo como #191 com outra prioridade.
     *
     * As perguntas vêm respondidas com o que o quadro sabe, e não como caixas a
     * marcar: um checklist que ninguém grava vira hábito de clicar sem ler.
     *
     * Marcar duplicada é um envio próprio (`duplicada-{id}`, em `_modais`):
     * formulário aninhado é HTML inválido, e o campo aponta para fora pelo
     * atributo `form`, como o bloqueio do rodapé.
     *
     * O campo é aberto pelo menu ⋯ do cabeçalho, ou pelo "É esta" das parecidas.
     *
     * Espera: $tarefa e $podeMarcarDuplicada (`_detalhe`).
     */
    $usuario = auth()->user();
    $naTriagem = $tarefa->status === 'aberta' && ($usuario?->podeTriarTarefas() ?? false);

    $parecidas = $naTriagem
        ? app(\App\Services\DuplicidadeDeTarefas::class)
            ->parecidas($tarefa->titulo, $tarefa->resumo, $tarefa->sistema_id, ignorarId: $tarefa->id)
        : collect();

    $outrosSistemas = $parecidas->pluck('sistema.nome')->filter()->unique()
        ->reject(fn ($nome) => $nome === $tarefa->sistema?->nome);

    $rotulo = fn ($chave) => \App\Models\Tarefa::PRIORIDADES[$chave] ?? $chave;
@endphp

@if ($parecidas->isNotEmpty() || $podeMarcarDuplicada)
    <div class="flex flex-col gap-2" x-data="{ original: '', vendo: false }" data-acao="duplicada"
         x-show="({{ $parecidas->isNotEmpty() ? 'true' : 'false' }} || acao === 'duplicada')">
        @if ($parecidas->isNotEmpty())
            <button type="button" @click="vendo = ! vendo" :aria-expanded="vendo"
                    class="flex w-full items-center gap-2 rounded-control px-3 py-[9px] text-left text-[12.5px] text-ink-dim"
                    style="background: var(--warn-tint)">
                <span class="h-[15px] w-[15px] shrink-0"><x-nav-icon name="alert-triangle" :peso="1.7" /></span>
                <span class="min-w-0 flex-1"><span class="font-medium text-ink">{{ $parecidas->count() === 1 ? '1 tarefa parecida.' : $parecidas->count().' tarefas parecidas.' }}</span> Pode ser repetida.</span>
                <span class="font-medium text-ink" x-text="vendo ? 'Fechar' : 'Comparar'">Comparar</span>
            </button>

            <div x-show="vendo" x-cloak class="px-[11px] py-[9px] rounded-[5px] border border-line text-[11.5px] leading-[1.5] text-ink-dim"
                 data-triagem>
                <h4 class="font-mono text-[11.5px] font-semibold caixa-frase tracking-caps text-ink">Antes de direcionar</h4>

                <ul class="mt-1.5 space-y-1.5">
                    <li>
                        <strong class="font-semibold text-ink">O sistema confere?</strong>
                        @if ($tarefa->sistema)
                            Está em {{ $tarefa->sistema->nome }}.
                        @else
                            Ainda sem sistema.
                        @endif
                        @if ($outrosSistemas->isNotEmpty())
                            As parecidas estão em {{ $outrosSistemas->implode(', ') }}.
                        @endif
                    </li>

                    <li>
                        <strong class="font-semibold text-ink">Existe duplicada?</strong>
                            Parecidas em curso:
                            <ul class="mt-1 space-y-1">
                                @foreach ($parecidas as $parecida)
                                    <li class="flex items-center gap-2">
                                        <span class="flex-1 min-w-0">
                                            <span class="font-mono text-ink">{{ $parecida->codigo() }}</span>
                                            · {{ $parecida->titulo }}
                                            <span class="text-ink-faint">
                                                — {{ \App\Models\Tarefa::rotuloDaEtapa($parecida->status) }}{{ $parecida->estaArquivada() ? ' (arquivada)' : '' }}
                                                · {{ $parecida->sistema?->nome ?? 'sem sistema' }}
                                            </span>
                                        </span>
                                        @if ($podeMarcarDuplicada)
                                            <button type="button"
                                                    @click="original = @js($parecida->codigo()); acao = 'duplicada'"
                                                    class="shrink-0 h-6 px-2.5 rounded-tile border border-btn-line text-[11.5px] font-semibold
                                                           text-ink-dim transition hover:text-ink hover:bg-chip">
                                                É esta
                                            </button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                    </li>

                    <li>
                        <strong class="font-semibold text-ink">Prioridade coerente?</strong>
                            As parecidas estão como
                            {{ $parecidas->map(fn ($p) => $p->codigo().' '.mb_strtolower($rotulo($p->prioridade)))->implode(', ') }}.
                    </li>
                </ul>
            </div>
        @endif

        @if ($podeMarcarDuplicada)
            <div x-show="acao === 'duplicada'" x-cloak>
                <div class="flex items-end gap-2">
                    <div class="flex-1 min-w-0">
                        <label for="duplicada-de-{{ $tarefa->id }}" class="block mb-[5px] text-[12px] font-medium text-ink-dim">
                            Duplicada de qual tarefa?
                        </label>
                        <input id="duplicada-de-{{ $tarefa->id }}" type="text" name="original" x-model="original"
                               form="duplicada-{{ $tarefa->id }}" required maxlength="20" placeholder="#185"
                               class="block w-full h-[34px] px-2.5 py-0 rounded-control bg-input border-line text-ink text-[12.5px]">
                    </div>
                    <button type="submit" form="duplicada-{{ $tarefa->id }}"
                            class="shrink-0 h-[34px] px-3 rounded-control border text-[12.5px] font-semibold transition hover:bg-chip"
                            style="border-color: var(--warn-line); color: rgb(var(--warn))">
                        Cancelar como duplicada
                    </button>
                </div>

                <p class="mt-1 text-[11px] leading-[1.4] text-ink-faint">
                    Esta tarefa é cancelada, e o vínculo fica visível nas duas.
                </p>
            </div>
        @endif
    </div>
@endif
