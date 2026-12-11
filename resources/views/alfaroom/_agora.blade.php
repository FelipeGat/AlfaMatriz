@php
    $rotulo = 'font-mono text-[10.5px] uppercase tracking-caps text-ink-faint';
    $botao = 'inline-flex h-[32px] items-center whitespace-nowrap rounded-control border border-btn-line px-3 text-[13px] text-ink hover:border-brand hover:text-brand';
    $principal = 'inline-flex h-[32px] items-center whitespace-nowrap rounded-control bg-brand px-3 text-[13px] font-semibold text-on-brand hover:bg-brand-bright';
    // Uma pessoa, uma vez: quem recarrega a página ou troca de aparelho deixa a entrada velha
    // viva até o sinal vencer, e a linha diria "Maria e Maria".
    $unicos = fn ($presentes) => $presentes->unique(fn ($p) => $p->user_id ? 'u'.$p->user_id : 'n'.mb_strtolower(trim($p->nome)));
    $nomes = function ($presentes) use ($unicos) {
        $nomes = $unicos($presentes)->map(fn ($p) => strtok(trim($p->nome), ' ') ?: $p->nome)->values();
        if ($nomes->isEmpty()) return null;
        if ($nomes->count() <= 3) return $nomes->count() === 1 ? $nomes[0] : $nomes->slice(0, -1)->join(', ').' e '.$nomes->last();
        return $nomes->slice(0, 2)->join(', ').' e mais '.($nomes->count() - 2);
    };
@endphp
{{-- O pedaço ao vivo da tela de Salas (tela 6 do desenho): a tela o busca de novo a cada 10 s
     (`alfaroom.chamadas.agora`), sem recarregar. Só marcação e formulário comum, sem Alpine:
     o conteúdo é trocado inteiro. --}}
<div class="flex flex-col gap-5">
    <section class="min-w-0 rounded-panel border border-line bg-surface">
        <div class="border-b border-line px-4 py-3 {{ $rotulo }}">Salas da equipe · sempre abertas</div>
        @foreach ($fixas as $f)
            @php $quem = $nomes($f->presentes); @endphp
            <div class="flex items-center gap-3 border-b border-line px-4 py-3.5 last:border-b-0">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-control {{ $quem ? 'bg-brand/15 text-brand-text' : 'bg-chip text-ink-dim' }}">
                    <span class="h-[18px] w-[18px]"><x-nav-icon :name="$f->temVideo() ? 'video-camera' : 'microphone'" :peso="1.8" /></span>
                </span>
                <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span class="font-medium text-ink">{{ $f->titulo() }}</span>
                    <span class="flex min-w-0 items-center gap-1.5 text-[12px] {{ $quem ? 'text-ink-dim' : 'text-ink-mute' }}">
                        @if ($quem)
                            <span class="h-[7px] w-[7px] shrink-0 rounded-full bg-good"></span>
                            <span class="truncate">{{ $quem }} {{ $f->presentes->count() === 1 ? 'está' : 'estão' }} dentro</span>
                        @else
                            <span class="truncate">Ninguém agora{{ $f->temVideo() ? '' : ' · só voz, sem câmera' }}</span>
                        @endif
                    </span>
                </div>
                <a href="{{ route('alfaroom.chamadas.fixa', $f->fixa) }}" class="{{ $quem ? $principal : $botao }}">Entrar</a>
            </div>
        @endforeach
    </section>

    <section class="min-w-0 rounded-panel border border-line bg-surface">
        <div class="flex justify-between border-b border-line px-4 py-3 {{ $rotulo }}">
            <span>Com clientes · hoje</span>
            <span class="flex items-center gap-1.5 text-good"><span class="h-[6px] w-[6px] rounded-full bg-good"></span>ao vivo</span>
        </div>
        @forelse ($chamadas as $c)
            @php
                $esperando = $c->estaAberta() && $c->esperando();
                $quem = $nomes($c->presentes);
                $jaEntraram = $c->participantes->unique(fn ($p) => $p->user_id ? 'u'.$p->user_id : 'n'.mb_strtolower($p->nome))->count();
            @endphp
            <div @class(['flex items-center gap-3 border-b border-line px-4 py-3.5 last:border-b-0', 'bg-warn-tint' => $esperando])>
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    @if ($c->estaAberta())
                        <a href="{{ route('alfaroom.chamadas.sala', $c) }}" class="truncate font-medium text-ink hover:text-brand">{{ $c->titulo() }}</a>
                    @else
                        <span class="truncate font-medium text-ink">{{ $c->titulo() }}</span>
                    @endif
                    <div @class(['flex min-w-0 items-center gap-1.5 text-[12px]', 'text-warn' => $esperando, 'text-ink-mute' => ! $esperando])>
                        @if ($c->estaAberta() && $quem && ! $esperando)
                            <span class="h-[7px] w-[7px] shrink-0 rounded-full bg-good"></span>
                        @endif
                        <span class="truncate">
                            {{ $c->rotuloTipo() }} ·
                            @if ($esperando)
                                {{ $quem }} {{ $unicos($c->presentes)->count() === 1 ? 'está' : 'estão' }} esperando há {{ max(1, (int) $c->esperandoDesde()?->diffInMinutes(now())) }} min · ninguém da Alfa na sala
                            @elseif ($c->estaAberta() && $quem)
                                desde {{ $c->iniciada_em->format('H:i') }} · {{ $quem }}
                            @elseif ($c->estaAberta())
                                criada {{ $c->iniciada_em->isToday() ? $c->iniciada_em->format('H:i') : $c->iniciada_em->format('d/m H:i') }} · ninguém dentro agora
                            @elseif ($c->fim_automatico)
                                {{ $c->iniciada_em->format('H:i') }} · {{ $jaEntraram === 1 ? '1 pessoa' : $jaEntraram.' pessoas' }}
                            @else
                                {{ $c->iniciada_em->format('H:i') }} – {{ $c->encerrada_em->format('H:i') }} · {{ $jaEntraram === 1 ? '1 pessoa' : $jaEntraram.' pessoas' }}
                            @endif
                        </span>
                    </div>
                </div>
                @if ($esperando)
                    <div class="flex shrink-0 flex-wrap justify-end gap-2">
                        @if ($c->recadoAtual())
                            <span class="self-center text-[12px] text-ink-mute">Avisado</span>
                        @else
                            <form method="POST" action="{{ route('alfaroom.chamadas.recado', $c) }}">
                                @csrf
                                <button class="{{ $botao }}">Avisar que já vou</button>
                            </form>
                        @endif
                        <a href="{{ route('alfaroom.chamadas.sala', ['chamada' => $c, 'entrar' => 1]) }}" class="{{ $principal }}">Entrar</a>
                    </div>
                @elseif ($c->estaAberta() && $quem)
                    <span class="shrink-0 rounded-full bg-brand/15 px-2 py-0.5 text-[11px] text-brand-text">Ao vivo · {{ $c->presentes->count() }}</span>
                @elseif ($c->estaAberta())
                    <span class="shrink-0 rounded-full bg-chip px-2 py-0.5 text-[11px] text-ink-dim">Vazia</span>
                @elseif ($c->fim_automatico)
                    <span class="shrink-0 rounded-full bg-warn-tint px-2 py-0.5 text-[11px] text-warn">Sem fim informado</span>
                @else
                    <span class="shrink-0 rounded-full bg-chip px-2 py-0.5 text-[11px] text-ink-dim">Encerrada</span>
                @endif
            </div>
        @empty
            <p class="px-4 py-3 text-[12.5px] text-ink-mute">Nenhuma sala com cliente hoje.</p>
        @endforelse
    </section>
</div>
