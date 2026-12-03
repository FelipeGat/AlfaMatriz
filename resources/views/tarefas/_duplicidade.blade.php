{{--
    O vínculo de duplicidade (#205), nas duas pontas: de quem esta é cópia e quem
    a copiou. Marcar duplicada e as parecidas moram em `_parecidas`.

    Espera: $tarefa.
--}}
@if ($tarefa->duplicadaDe)
    <p x-show="! editando" class="px-[11px] py-[9px] rounded-[5px] border border-line text-[12px] leading-[1.45] text-ink-dim">
        Cancelada como duplicada de
        <span class="font-mono text-ink">{{ $tarefa->duplicadaDe->codigo() }}</span> · {{ $tarefa->duplicadaDe->titulo }}
    </p>
@endif

@if ($tarefa->duplicadas->isNotEmpty())
    <p x-show="! editando" class="px-[11px] py-[9px] rounded-[5px] border border-line text-[12px] leading-[1.45] text-ink-dim">
        Pedida de novo em
        @foreach ($tarefa->duplicadas as $duplicada)
            <span class="font-mono text-ink">{{ $duplicada->codigo() }}</span>@if (! $loop->last), @endif
        @endforeach
        — {{ $tarefa->duplicadas->count() === 1 ? 'cancelada' : 'canceladas' }} como duplicada desta.
    </p>
@endif
