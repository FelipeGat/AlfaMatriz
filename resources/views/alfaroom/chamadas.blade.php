@php
    $campo = 'w-full rounded-control border border-btn-line bg-canvas px-2.5 py-2 text-[13px] text-ink';
    $principal = 'inline-flex h-[36px] items-center whitespace-nowrap rounded-control bg-brand px-4 text-[13px] font-semibold text-on-brand hover:bg-brand-bright';
    $descricoes = [
        'suporte' => 'Voz e tela, com o acesso remoto do cliente ao lado',
        'audio' => 'Só voz, sem câmera',
        'treinamento' => 'Você apresenta; o cliente entra de microfone fechado',
        'reuniao' => 'Voz e vídeo, todos do mesmo tamanho',
    ];
@endphp
{{-- Tela 6 do desenho do Room (claude.ai/artifact/DWK9rxx6k74jhcFEhH8Ukz): as salas da equipe,
     a sala nova com cliente (criar e já entrar) e quem está dentro de cada uma, ao vivo. --}}
<x-app-layout>
    <x-slot name="titulo">Salas</x-slot>
    <x-slot name="contexto"><span>Voz · vídeo · tela · chat · sem gravação</span></x-slot>

    <div class="mx-auto w-full max-w-[1200px] space-y-5">
        @if (session('status'))<x-aviso>{{ session('status') }}</x-aviso>@endif
        @if ($errors->any())<x-aviso tom="critico" :segundos="0">{{ $errors->first() }}</x-aviso>@endif

        @unless ($configurado)
            <div class="rounded-panel border border-warn-line bg-warn-tint px-4 py-3 text-[13px] text-ink">
                O servidor de chamada ainda não está configurado. Dá para criar a sala, mas ninguém consegue entrar até ele estar no ar.
            </div>
        @endunless

        <div class="flex flex-wrap items-start gap-5">
            @if ($podeIncluir)
                <section class="flex min-w-0 flex-[1_1_420px] flex-col gap-4 rounded-panel border border-line bg-surface p-5">
                    <h2 class="text-[16px] font-semibold text-ink">Nova sala com cliente</h2>
                    <form method="POST" action="{{ route('alfaroom.chamadas.store') }}" class="flex flex-col gap-4" x-data="{ tipo: @js(old('tipo', 'suporte')) }">
                        @csrf
                        <fieldset class="flex flex-col gap-1.5">
                            <legend class="pb-1.5 text-[12px] text-ink-dim">Tipo</legend>
                            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                @foreach (\App\Models\Chamada::TIPOS as $valor => $nome)
                                    <label class="flex cursor-pointer items-start gap-2.5 rounded-control border px-3 py-2.5"
                                           :class="tipo === @js($valor) ? 'border-brand bg-brand/10' : 'border-btn-line'">
                                        <input type="radio" name="tipo" value="{{ $valor }}" x-model="tipo" class="mt-0.5 text-brand focus:ring-brand">
                                        <span class="flex flex-col gap-0.5">
                                            <span class="text-[13.5px] text-ink">{{ $nome }}</span>
                                            <span class="text-[12px] leading-snug text-ink-dim">{{ $descricoes[$valor] }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>
                        <label class="flex flex-col gap-1.5">
                            <span class="text-[12px] text-ink-dim">Cliente</span>
                            <select name="cliente_id" required class="{{ $campo }}">
                                <option value="">Escolha o cliente</option>
                                @foreach ($clientes as $c)
                                    <option value="{{ $c->id }}" @selected((int) old('cliente_id') === $c->id)>{{ $c->nome_exibicao }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label x-show="tipo === 'suporte'" class="flex items-center gap-2.5 text-[13.5px] text-ink-dim">
                            <input type="hidden" name="abrir_acesso" value="0">
                            <input type="checkbox" name="abrir_acesso" value="1" @checked(old('abrir_acesso')) class="rounded text-brand focus:ring-brand">
                            Já abrir o acesso remoto deste cliente
                        </label>
                        <div class="flex flex-wrap items-center gap-3">
                            <button class="{{ $principal }}">Criar e entrar</button>
                            <span class="text-[12px] text-ink-mute">Você entra primeiro. O link e o WhatsApp ficam dentro da sala.</span>
                        </div>
                    </form>
                </section>
            @endif

            {{-- Ao vivo: quem está em cada sala e quem está esperando. A cada 10 s, só com a aba à vista. --}}
            <div class="min-w-0 flex-[1_1_440px]"
                 x-data="{ ref() { if (document.visibilityState !== 'visible') return; fetch(@js(route('alfaroom.chamadas.agora')), { headers: { 'Accept': 'text/html' } }).then(r => r.ok && !r.redirected ? r.text() : null).then(h => { if (h) this.$refs.agora.innerHTML = h; }).catch(() => {}); } }"
                 x-init="setInterval(() => ref(), 10000); document.addEventListener('visibilitychange', () => ref())">
                <div x-ref="agora">
                    @include('alfaroom._agora')
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
