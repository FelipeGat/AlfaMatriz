@props([
    'tom' => 'neutro',   // bom | ambar | atencao | critico | marca | neutro
                         // …e as notícias do card: pergunta | exame | bloqueio | retorno | triagem
    'ponto' => false,    // ponto de status antes do texto
])

@php
    // Cada tom é um token; o fundo é o mesmo token com a alpha de tingimento
    // do tema (0,13 no escuro, 0,10 no claro) — por isso ele vem de
    // `var(--tint-alpha)` e não de um número fixo aqui.
    // `ambar` e `atencao` são dois âmbares de propósito, e o sistema já os
    // trazia separados: a escala de prioridade precisa de cinco degraus
    // distinguíveis entre si (AC-126), e o alerta de tarefa parada não pode
    // dividir tom com o grau "Alta", que é gravidade e não alarme.
    $token = match ($tom) {
        'bom' => 'good',
        'ambar' => 'amber',
        'atencao' => 'warn',
        'critico' => 'crit',
        'marca' => 'brand-text',
        // As notícias do card têm cada uma o seu matiz, sem repetir (AC-358):
        // desde que a borda virou a prioridade, todo tom de sinal já quer dizer
        // um grau, e tarja emprestada pinta duas coisas com a mesma cor.
        'pergunta' => 'pergunta',
        'exame' => 'exame',
        'bloqueio' => 'bloqueio',
        'retorno' => 'retorno',
        'triagem' => 'triagem',
        default => null,
    };

    $base = 'inline-flex items-center gap-1.5 rounded-badge px-1.5 py-[3px] '
        .'font-mono text-[11px] font-semibold caixa-frase tracking-caps whitespace-nowrap';

    // O tom neutro é o único que não tinge: ele usa a superfície de chip.
    $classes = $token ? $base : $base.' bg-chip text-ink-dim';

    $estilo = $token
        ? 'background: rgb(var(--'.$token.') / var(--tint-alpha)); color: rgb(var(--'.$token.'))'
        : null;
@endphp

<span {{ $attributes->merge(array_filter(['class' => $classes, 'style' => $estilo])) }}>
    @if ($ponto)
        <span class="h-[5px] w-[5px] rounded-full shrink-0"
              style="background: {{ $token ? 'rgb(var(--'.$token.'))' : 'rgb(var(--ink-mute))' }}"></span>
    @endif

    {{-- Texto puro ganha o próprio bloco: a etiqueta é flex, e `::first-letter`
         não alcança texto solto dentro de flex. --}}
    @if (str_contains($slot->toHtml(), '<'))
        {{ $slot }}
    @else
        <span class="caixa-frase">{{ $slot }}</span>
    @endif
</span>
