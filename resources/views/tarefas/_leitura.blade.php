{{--
    A tarefa para LER: quem, quanto importa, de que sistema, para quando — e o
    que precisa ser feito. Os campos que mudam isto estão no Editar.

    Espera: $tarefa.
--}}
@php
    // O mesmo tom da prioridade no card, e só onde ele avisa alguma coisa:
    // "Média" colorida disputaria a leitura com "Crítica".
    $corDaPrioridade = ['alta' => 'amber', 'critica' => 'crit'][$tarefa->prioridade] ?? 'ink';
    $ehBug = $tarefa->tipo === 'bug';

    $dados = [
        'Responsável' => $tarefa->responsavel?->name ?? '—',
        'Prioridade' => \App\Models\Tarefa::PRIORIDADES[$tarefa->prioridade] ?? $tarefa->prioridade,
        'Sistema' => $tarefa->sistema?->nome ?? '—',
        'Prazo' => $tarefa->prazo?->format('d/m/Y') ?? '—',
    ];

    if ($ehBug && filled($tarefa->defeito_quem)) {
        $dados['Quem'] = $tarefa->defeito_quem;
    }

    if ($ehBug && $tarefa->defeito_quando) {
        $dados['Quando'] = $tarefa->defeito_quando->format('d/m/Y H:i');
    }
@endphp

<dl class="grid grid-cols-2 gap-x-2.5 gap-y-3 sm:grid-cols-4">
    @foreach ($dados as $rotulo => $valor)
        <div class="min-w-0">
            <dt class="text-[11.5px] text-ink-mute">{{ $rotulo }}</dt>
            <dd class="mt-0.5 text-[13px] font-medium text-ink break-words"
                @if ($rotulo === 'Prioridade') style="color: rgb(var(--{{ $corDaPrioridade }}))" @endif>{{ $valor }}</dd>
        </div>
    @endforeach
</dl>

@if (filled($tarefa->resumo))
    <div>
        <h4 class="text-[12px] font-semibold text-ink-mute">{{ $ehBug ? 'O que aconteceu' : 'O que precisa ser feito' }}</h4>
        <p class="mt-1 text-[13px] leading-[1.5] text-ink whitespace-pre-wrap break-words">{{ $tarefa->resumo }}</p>
    </div>
@endif
