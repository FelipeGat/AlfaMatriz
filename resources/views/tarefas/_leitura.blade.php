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

    // Sem valor, o campo não aparece: "—" ao lado do que existe só fazia a
    // tarefa parecer incompleta. Na fila é diferente: ali o que falta é
    // justamente o que a triagem vem decidir.
    $naFila = $tarefa->status === 'aberta' ? 'A definir' : null;

    $dados = array_filter([
        'Responsável' => $tarefa->responsavel?->name ?? 'A definir',
        'Prioridade' => \App\Models\Tarefa::PRIORIDADES[$tarefa->prioridade] ?? $tarefa->prioridade,
        'Sistema' => $tarefa->sistema?->nome ?? $naFila,
        'Prazo' => $tarefa->prazo?->format('d/m/Y'),
    ]);

    $doBug = $ehBug
        ? collect([$tarefa->defeito_quem, $tarefa->defeito_quando?->format('d/m/Y H:i')])->filter()->implode(' · ')
        : '';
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

<div>
    <h4 class="text-[12px] font-semibold text-ink-mute">{{ $ehBug ? 'O que aconteceu' : 'O que precisa ser feito' }}</h4>
    @if (filled($tarefa->resumo))
        <p class="mt-1 text-[13px] leading-[1.5] text-ink whitespace-pre-wrap break-words">{{ $tarefa->resumo }}</p>
    @else
        <p class="mt-1 text-[13px] leading-[1.5] text-ink-faint">
            Sem descrição.
            <button type="button" @click="editar('resumo')" class="font-medium text-brand-text underline transition hover:text-brand">Escrever</button>
        </p>
    @endif
    @if ($doBug)
        <p class="mt-1 text-[11.5px] text-ink-faint" title="Quem foi afetado e quando">{{ $doBug }}</p>
    @endif
</div>
