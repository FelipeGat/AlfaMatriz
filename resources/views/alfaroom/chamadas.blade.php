@php
    $campo = 'w-full rounded-control border border-btn-line bg-canvas px-2.5 py-2 text-[13px] text-ink';
    $botao = 'inline-flex h-[34px] items-center whitespace-nowrap rounded-control border border-btn-line px-3.5 text-[13px] text-ink hover:border-brand hover:text-brand';
    $principal = 'inline-flex h-[34px] items-center whitespace-nowrap rounded-control bg-brand px-3.5 text-[13px] font-semibold text-on-brand hover:bg-brand-bright';
    $rotulo = 'font-mono text-[10.5px] uppercase tracking-caps text-ink-faint';
@endphp
{{-- Tela 2 do desenho do AlfaRoom (claude.ai/artifact/DWK9rxx6k74jhcFEhH8Ukz): gerar o link,
     mandar pelo WhatsApp e entrar; ao lado, as chamadas de hoje. --}}
<x-app-layout>
    <x-slot name="titulo">Chamadas</x-slot>
    <x-slot name="contexto"><span>Voz · vídeo · tela · sem gravação</span></x-slot>

    <div class="mx-auto w-full max-w-[1200px] space-y-5">
        @if (session('status'))<x-aviso>{{ session('status') }}</x-aviso>@endif
        @if ($errors->any())<x-aviso tom="critico" :segundos="0">{{ $errors->first() }}</x-aviso>@endif

        @unless ($configurado)
            <div class="rounded-panel border border-warn-line bg-warn-tint px-4 py-3 text-[13px] text-ink">
                O servidor de chamada ainda não está configurado. Dá para gerar o link, mas ninguém consegue entrar até ele estar no ar.
            </div>
        @endunless

        <div class="flex flex-wrap items-start gap-5">
            @if ($podeIncluir)
                <section class="flex min-w-0 flex-[1_1_420px] flex-col gap-4 rounded-panel border border-line bg-surface p-5">
                    <h2 class="text-[16px] font-semibold text-ink">Nova chamada</h2>
                    <form method="POST" action="{{ route('alfaroom.chamadas.store') }}" class="flex flex-col gap-4" x-data="{ tipo: @js(old('tipo', 'atendimento')) }">
                        @csrf
                        <label class="flex flex-col gap-1.5">
                            <span class="text-[12px] text-ink-dim">Cliente</span>
                            <select name="cliente_id" required class="{{ $campo }}">
                                <option value="">Escolha o cliente</option>
                                @foreach ($clientes as $c)
                                    <option value="{{ $c->id }}" @selected((int) old('cliente_id') === $c->id)>{{ $c->nome_exibicao }}</option>
                                @endforeach
                            </select>
                        </label>
                        <fieldset class="flex flex-col gap-1.5">
                            <legend class="pb-1.5 text-[12px] text-ink-dim">Tipo</legend>
                            <div class="flex gap-2">
                                @foreach (\App\Models\Chamada::TIPOS as $valor => $nome)
                                    <label class="flex flex-1 cursor-pointer items-center gap-2 rounded-control border px-3 py-2.5 text-[13.5px] text-ink"
                                           :class="tipo === @js($valor) ? 'border-brand bg-brand/10' : 'border-btn-line'">
                                        <input type="radio" name="tipo" value="{{ $valor }}" x-model="tipo" class="text-brand focus:ring-brand"> {{ $nome }}
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                        <label class="flex items-center gap-2.5 text-[13.5px] text-ink-dim">
                            <input type="hidden" name="abrir_acesso" value="0">
                            <input type="checkbox" name="abrir_acesso" value="1" @checked(old('abrir_acesso')) class="rounded text-brand focus:ring-brand">
                            Já abrir o acesso remoto deste cliente junto
                        </label>
                        <div><button class="{{ $principal }}">Gerar link</button></div>
                    </form>

                    @if ($nova)
                        <div class="flex flex-col gap-2.5 border-t border-line pt-4" x-data="{ copiado: false }">
                            <div class="{{ $rotulo }} !text-brand-text">Link pronto · {{ $nova->cliente?->nome_exibicao }} · vale até a chamada acabar</div>
                            <div class="break-all rounded-control border border-btn-line bg-canvas px-3 py-2.5 font-mono text-[13px] text-ink">{{ $nova->link() }}</div>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" class="{{ $botao }}" @click="navigator.clipboard.writeText(@js($nova->link())); copiado = true; setTimeout(() => copiado = false, 2000)" x-text="copiado ? 'Copiado' : 'Copiar link'">Copiar link</button>
                                <a href="{{ $whatsapp }}" target="_blank" rel="noopener" class="{{ $botao }} !border-good/45 bg-good-tint">Enviar no WhatsApp</a>
                                <a href="{{ route('alfaroom.chamadas.sala', $nova) }}" class="{{ $principal }}">Entrar na chamada</a>
                            </div>
                            <p class="text-[12px] leading-relaxed text-ink-mute">"Enviar no WhatsApp" abre a conversa com o cliente já com o link escrito. O cliente abre no navegador, sem instalar nada.</p>
                        </div>
                    @endif
                </section>
            @endif

            <section class="min-w-0 flex-[1_1_380px] rounded-panel border border-line bg-surface">
                <div class="border-b border-line px-4 py-3 {{ $rotulo }}">Chamadas de hoje</div>
                @forelse ($chamadas as $c)
                    @php $pessoas = $c->participantes->unique(fn ($p) => $p->user_id ? 'u'.$p->user_id : 'n'.mb_strtolower($p->nome))->count(); @endphp
                    <div class="flex items-center gap-3 border-b border-line px-4 py-3.5 last:border-b-0">
                        <div class="flex min-w-0 flex-1 flex-col gap-1">
                            @if ($c->estaAberta())
                                <a href="{{ route('alfaroom.chamadas.sala', $c) }}" class="truncate font-medium text-ink hover:text-brand">{{ $c->cliente?->nome_exibicao ?? 'Cliente removido' }}</a>
                            @else
                                <span class="truncate font-medium text-ink">{{ $c->cliente?->nome_exibicao ?? 'Cliente removido' }}</span>
                            @endif
                            <div class="truncate text-[12px] text-ink-mute">
                                {{ $c->rotuloTipo() }} ·
                                @if ($c->estaAberta())
                                    desde {{ $c->iniciada_em->isToday() ? $c->iniciada_em->format('H:i') : $c->iniciada_em->format('d/m H:i') }}
                                @elseif ($c->fim_automatico)
                                    {{ $c->iniciada_em->format('H:i') }}
                                @else
                                    {{ $c->iniciada_em->format('H:i') }} – {{ $c->encerrada_em->format('H:i') }}
                                @endif
                                · {{ $pessoas === 1 ? '1 pessoa' : $pessoas.' pessoas' }}
                            </div>
                        </div>
                        @if ($c->estaAberta())
                            <span class="shrink-0 rounded-full bg-brand/15 px-2 py-0.5 text-[11px] text-brand-text">Em andamento</span>
                        @elseif ($c->fim_automatico)
                            <span class="shrink-0 rounded-full bg-warn-tint px-2 py-0.5 text-[11px] text-warn">Sem fim informado</span>
                        @else
                            <span class="shrink-0 rounded-full bg-chip px-2 py-0.5 text-[11px] text-ink-dim">Encerrada</span>
                        @endif
                    </div>
                @empty
                    <p class="px-4 py-3 text-[12.5px] text-ink-mute">Nenhuma chamada hoje.</p>
                @endforelse
            </section>
        </div>
    </div>
</x-app-layout>
