{{--
    Título e descrição da tarefa, que se editam no lugar: clicar no texto o troca
    por um campo, sair do campo grava, Esc desiste.

    Com texto selecionado o clique não abre o campo: quem arrastou sobre a
    descrição queria copiar.

    Espera: $tarefa e o `x-data` do `_detalhe`.
--}}
@php
    $ehBug = $tarefa->tipo === 'bug';
    $partes = \App\Support\ErroLegivel::partes((string) $tarefa->resumo);
    $convite = $ehBug ? 'Escreva aqui o que aconteceu…' : 'Escreva aqui o que precisa ser feito…';
@endphp

<div>
    <h3 x-show="campo !== 'titulo'" tabindex="0" title="Clique para editar"
        @click="aoClicarNoTexto('titulo')" @keydown.enter.prevent="editar('titulo')"
        class="-mx-2 cursor-text rounded-control px-2 py-0.5 font-display text-[19px] font-semibold leading-[1.28] tracking-[-0.01em]
               text-ink break-words transition hover:bg-chip sm:text-[22px]">{{ \App\Support\ErroLegivel::titulo($tarefa->titulo) }}</h3>

    <label for="titulo-{{ $tarefa->id }}" class="sr-only">Título</label>
    <textarea id="titulo-{{ $tarefa->id }}" name="titulo" rows="1" maxlength="255" x-show="campo === 'titulo'" x-cloak
              @input="ajustar($el)" @keydown.enter.prevent="$el.blur()" @keydown.escape.stop="desistir($el)"
              @blur="gravarTexto($el)"
              class="-mx-2 block w-[calc(100%+1rem)] resize-none overflow-hidden rounded-control border-line bg-input px-2 py-0.5
                     font-display text-[19px] font-semibold leading-[1.28] tracking-[-0.01em] text-ink sm:text-[22px]">{{ $tarefa->titulo }}</textarea>

    <div x-show="campo !== 'resumo'" tabindex="0" title="Clique para editar"
         @click="aoClicarNoTexto('resumo')" @keydown.enter.prevent="editar('resumo')"
         class="-mx-2 mt-2 cursor-text rounded-control px-2 py-1 text-[14px] leading-[1.6] text-ink-dim transition hover:bg-chip">
        @if (blank($tarefa->resumo))
            <p class="text-ink-faint">{{ $convite }}</p>
        @elseif ($partes['erro'] === null)
            <p class="whitespace-pre-wrap break-words">{{ $tarefa->resumo }}</p>
        @else
            <p class="whitespace-pre-wrap break-words">{{ $partes['antes'] }}</p>
            <div class="my-2.5 rounded-control border border-line bg-canvas px-[13px] py-[11px] font-mono text-[12px] leading-[1.55] break-words text-ink">
                <p class="text-crit">{{ $partes['erro'] }}</p>
                @if ($partes['comando']) <p>{{ $partes['comando'] }}</p> @endif
            </div>
            @if ($partes['depois']) <p class="text-[12.5px] text-ink-faint">{{ $partes['depois'] }}</p> @endif
        @endif
    </div>

    <label for="resumo-{{ $tarefa->id }}" class="sr-only">{{ $ehBug ? 'O que aconteceu' : 'O que precisa ser feito' }}</label>
    <textarea id="resumo-{{ $tarefa->id }}" name="resumo" rows="3" maxlength="500" x-show="campo === 'resumo'" x-cloak
              @input="ajustar($el)" @keydown.escape.stop="desistir($el)" @blur="gravarTexto($el)"
              placeholder="{{ $ehBug ? 'Descreva o que aconteceu, o que deveria ter acontecido e a mensagem de erro, se houve…' : $convite }}"
              class="-mx-2 mt-2 block w-[calc(100%+1rem)] resize-none overflow-hidden rounded-control border-line bg-input px-2 py-1
                     text-[14px] leading-[1.6] text-ink">{{ $tarefa->resumo }}</textarea>
</div>
