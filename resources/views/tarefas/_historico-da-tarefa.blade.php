@php
    /**
     * O que aconteceu com a tarefa, do mais novo ao mais antigo: criação,
     * mudanças de etapa, vereditos e mensagens.
     *
     * As mensagens entram só como linha ("escreveu na conversa"), e só para quem
     * pode lê-las: o texto mora no chat do canto, por decisão do dono. Seguidas,
     * viram uma linha só, para dez recados não empurrarem a mudança de etapa.
     *
     * Espera: $tarefa.
     */
    $ordem = array_keys(\App\Models\Tarefa::STATUS);
    $nome = fn ($pessoa) => $pessoa?->name;

    // O que se combinou com o cliente (T-715): o informado ao abrir e cada mudança,
    // com quem e quando. É a resposta para "mas eu tinha prometido".
    $dia = fn ($data) => $data ? \Illuminate\Support\Carbon::parse($data)->format('d/m/Y') : null;
    $combinados = $tarefa->auditorias()->where('acao', 'alterou')->orderBy('id')->get()
        ->filter(fn ($linha) => array_key_exists('combinado_para', $linha->alteracoes ?? []));
    $aoAbrir = $dia($combinados->isEmpty() ? $tarefa->combinado_para : $combinados->first()->alteracoes['combinado_para']['de']);

    $fatos = collect([[
        'quando' => $tarefa->created_at, 'quem' => $nome($tarefa->criadoPor), 'fez' => 'criou a tarefa', 'sem' => 'Tarefa criada',
        'nota' => $aoAbrir ? 'Combinado com o cliente para '.$aoAbrir : null,
    ]]);

    foreach ($combinados as $linha) {
        $para = $dia($linha->alteracoes['combinado_para']['para']);
        $fatos->push([
            'quando' => $linha->created_at, 'quem' => $linha->usuario_nome,
            'fez' => $para ? 'informou o prazo combinado com o cliente:' : 'tirou o prazo combinado com o cliente',
            'sem' => $para ? 'Prazo combinado com o cliente:' : 'Sem prazo combinado com o cliente',
            'etapa' => $para,
        ]);
    }

    foreach ($tarefa->eventos->sortBy('id') as $evento) {
        $de = array_search($evento->de_status, $ordem, true);
        $para = array_search($evento->para_status, $ordem, true);
        // Etapa aposentada não tem lugar na ordem: sem os dois lados, não é volta.
        $volta = $de !== false && $para !== false && $para < $de;

        $fatos->push([
            'quando' => $evento->entrou_em,
            'quem' => $nome($evento->autor),
            'fez' => $volta ? 'devolveu para' : 'mandou para',
            'sem' => $volta ? 'Voltou para' : 'Foi para',
            'etapa' => \App\Models\Tarefa::rotuloDaEtapa($evento->para_status),
            'nota' => $evento->motivo,
        ]);
    }

    foreach ($tarefa->relatoriosTeste as $teste) {
        $fatos->push([
            'quando' => $teste->created_at, 'quem' => $nome($teste->autor),
            'fez' => $teste->aprovado ? 'aprovou o teste' : 'reprovou o teste',
            'sem' => $teste->aprovado ? 'Teste aprovado' : 'Teste reprovado',
            'nota' => $teste->notas,
        ]);
    }

    if (app(\App\Services\ChatDaTarefa::class)->podeVer($tarefa, auth()->user())) {
        foreach ($tarefa->comentarios as $comentario) {
            $fatos->push([
                'quando' => $comentario->created_at, 'quem' => $nome($comentario->autor),
                'fez' => 'escreveu na conversa', 'sem' => 'Mensagem na conversa', 'conversa' => 1,
            ]);
        }
    }

    // Empate no mesmo segundo fica na ordem em que entrou: a criação primeiro.
    $linhas = $fatos->sortBy(fn ($fato) => $fato['quando']->getTimestamp())->reduce(function (array $linhas, array $fato) {
        $ultima = array_key_last($linhas);

        if (isset($fato['conversa'], $linhas[$ultima]['conversa']) && $linhas[$ultima]['quem'] === $fato['quem']) {
            $fato['conversa'] += $linhas[$ultima]['conversa'];
            $fato['fez'] = 'escreveu '.$fato['conversa'].' vezes na conversa';
            $linhas[$ultima] = $fato;
        } else {
            $linhas[] = $fato;
        }

        return $linhas;
    }, []);

    $linhas = array_reverse($linhas);
    $visiveis = 6;
@endphp

<div x-data="{ tudo: false }">
    <h4 class="flex items-center gap-2 text-[13px] font-semibold text-ink">
        <span class="h-[15px] w-[15px] text-ink-mute"><x-nav-icon name="clock" :peso="1.7" /></span>
        Histórico
    </h4>

    <ol class="mt-2.5">
        @foreach ($linhas as $i => $fato)
            <li @if ($i >= $visiveis) x-show="tudo" x-cloak @endif
                class="relative grid grid-cols-[22px_minmax(0,1fr)_auto] gap-x-2.5 pb-[5px] text-[12.5px] leading-[22px] text-ink-mute">
                <span class="flex justify-center pt-[7px]" aria-hidden="true">
                    <span class="z-[1] h-2 w-2 rounded-full border-2"
                          style="{{ $i === 0 ? 'border-color: rgb(var(--brand)); background: rgb(var(--brand))' : 'border-color: rgb(var(--ink-faint)); background: rgb(var(--panel))' }}"></span>
                    @unless ($loop->last)
                        <span class="absolute bottom-[-9px] top-[13px] w-px bg-rule"></span>
                    @endunless
                </span>

                <span class="min-w-0 break-words">
                    @if ($fato['quem'])
                        <span class="font-medium text-ink">{{ $fato['quem'] }}</span> {{ $fato['fez'] }}
                    @else
                        {{ $fato['sem'] }}
                    @endif
                    @isset($fato['etapa']) <span class="font-medium text-ink">{{ $fato['etapa'] }}</span> @endisset
                    @if (filled($fato['nota'] ?? null))
                        <span class="block leading-[1.45] text-ink-dim whitespace-pre-wrap">{{ $fato['nota'] }}</span>
                    @endif
                </span>

                <time class="whitespace-nowrap text-[12px] text-ink-faint tabular" title="{{ $fato['quando']->format('d/m/Y H:i') }}">
                    {{ $fato['quando']->format($fato['quando']->isCurrentYear() ? 'd/m H:i' : 'd/m/Y') }}
                </time>
            </li>
        @endforeach
    </ol>

    @if (count($linhas) > $visiveis)
        <button type="button" @click="tudo = ! tudo" class="mt-1 pl-8 text-[12px] font-medium text-ink-dim transition hover:text-ink"
                x-text="tudo ? 'Mostrar menos' : 'Ver mais {{ count($linhas) - $visiveis }}'"></button>
    @endif
</div>
