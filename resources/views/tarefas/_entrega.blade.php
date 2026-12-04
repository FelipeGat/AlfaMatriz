@php
    /**
     * A entrega da passagem atual (#210), abaixo do que foi pedido, enquanto
     * o código está nos portões — revisão, staging, produção.
     *
     * É o que quem revisa e quem testa abrem a tarefa para ler: o que mudou,
     * como conferir e onde está o código. Antes isso ficava espalhado pelo
     * resumo, pelos motivos e pela conversa, e cada um procurava num lugar.
     *
     * As entregas anteriores ficam recolhidas, e não somem: a 1ª é o que a
     * revisão reprovou, e quem examina a 2ª precisa poder comparar.
     *
     * Espera: $tarefa.
     */
    $entrega = $tarefa->entregaAtual();
@endphp

@if ($entrega)
    @php
        $anteriores = $tarefa->entregas->where('numero', '<', $entrega->numero)->sortByDesc('numero')->values();
    @endphp

    <div x-data="{ anteriores: false }"
         title="Entrega para a revisão · {{ $entrega->autor ? $entrega->autor->name.' · ' : '' }}{{ $entrega->created_at->format('d/m/Y H:i') }}">
        {{-- O número só aparece a partir da 2ª: "1ª entrega" numa tarefa que
             nunca voltou é ruído; "2ª entrega" é a notícia de que ela já foi
             reprovada uma vez. --}}
        <h4 class="mb-2.5 flex items-center gap-2 text-[13px] font-semibold text-ink">
            <span class="h-[15px] w-[15px] text-ink-mute"><x-nav-icon name="upload" :peso="1.7" /></span>
            {{ $entrega->numero > 1 ? $entrega->numero.'ª entrega' : 'Entrega' }}
        </h4>

        @include('tarefas._entrega-campos', ['entrega' => $entrega])

        @if ($anteriores->isNotEmpty())
            <button type="button" @click="anteriores = ! anteriores"
                    class="mt-2 inline-flex items-center gap-1.5 text-[11.5px] font-medium text-ink-dim transition hover:text-ink">
                <span class="h-3 w-3 transition" :class="anteriores && 'rotate-180'">
                    <x-nav-icon name="chevron-down" :peso="1.8" />
                </span>
                {{ $anteriores->count() === 1 ? 'Ver a entrega anterior' : 'Ver as '.$anteriores->count().' entregas anteriores' }}
            </button>

            <div x-show="anteriores" x-cloak class="mt-2 flex flex-col gap-2">
                @foreach ($anteriores as $anterior)
                    <div class="pt-2 border-t border-rule">
                        <p class="font-mono text-[9.5px] uppercase tracking-[0.08em] text-ink-faint">
                            {{ $anterior->numero }}ª entrega
                            · {{ $anterior->autor ? $anterior->autor->name.' · ' : '' }}{{ $anterior->created_at->format('d/m/Y H:i') }}
                        </p>
                        @include('tarefas._entrega-campos', ['entrega' => $anterior])
                    </div>
                @endforeach
            </div>
        @endif
    </div>
@endif
