@props(['rotulo', 'vazio' => false, 'dica' => null, 'editavel' => false])

{{--
    Uma linha da lista de dados da tarefa: rótulo à esquerda, valor à direita.

    Editável, o valor se lê como texto e o controle de verdade fica por cima,
    transparente: clicar abre a lista do próprio navegador, que no celular é a
    do aparelho e pelo teclado funciona sem código nenhum.
--}}
<div {{ $attributes->merge(['class' => 'grid grid-cols-[98px_minmax(0,1fr)] items-center min-h-[34px]']) }}
     @if ($dica) title="{{ $dica }}" @endif>
    <span class="text-[12.5px] text-ink-mute">{{ $rotulo }}</span>

    <div class="relative flex min-h-[30px] min-w-0 items-center gap-[7px] rounded-control text-[13px]
                {{ $vazio ? 'text-ink-faint' : 'font-medium text-ink' }}
                {{ $editavel ? '-mx-2 px-2 transition hover:bg-chip focus-within:ring-1 focus-within:ring-brand' : '' }}">
        {{ $slot }}
    </div>
</div>
