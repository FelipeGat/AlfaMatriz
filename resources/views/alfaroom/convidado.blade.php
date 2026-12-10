@php
    $principal = 'inline-flex h-[52px] w-full items-center justify-center rounded-[8px] bg-brand text-[16px] font-semibold text-on-brand hover:bg-brand-bright disabled:opacity-60';
    $opcoes = $aberta ? [
        'entrada' => route('alfaroom.convidado.entrada', $chamada->codigo),
        'csrf' => csrf_token(),
        'convidado' => true,
        'camera' => false,
    ] : null;
@endphp
{{-- Tela 3 do desenho do AlfaRoom: o que o cliente vê ao abrir o link. Sem login, sem menu,
     feita para o celular; no computador fica no meio da tela. Só pede o nome. --}}
<!DOCTYPE html>
<html lang="pt-BR">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="robots" content="noindex">
        <title>Chamada com a Alfa</title>
        <link rel="icon" href="/icon-matriz-solid.svg" type="image/svg+xml">
        <link rel="icon" href="/favicon.ico" sizes="16x16 32x32 48x48">
        @if ($aberta)
            @include('alfaroom._chamada')
        @endif
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="min-h-screen bg-canvas font-sans text-ink antialiased">
        <main class="mx-auto flex min-h-screen w-full max-w-[960px] flex-col gap-5 px-6 py-8"
              @if ($aberta) x-data="chamadaAlfaRoom(@js($opcoes))" @endif>
            <div class="font-display text-[20px] font-semibold text-brand-text">Alfa Soluções</div>

            @unless ($aberta)
                <div class="flex flex-col gap-2">
                    <h1 class="text-[24px] font-semibold leading-tight">
                        {{ $chamada ? 'Esta chamada já terminou' : 'Link não encontrado' }}
                    </h1>
                    <p class="leading-relaxed text-ink-dim">Peça um link novo a quem te atende na Alfa.</p>
                </div>
            @else
                <div class="flex flex-col gap-1.5" x-show="fase !== 'dentro'">
                    <h1 class="text-[24px] font-semibold leading-tight">{{ $chamada->tipo === 'treinamento' ? 'Treinamento' : 'Chamada de suporte' }}</h1>
                    <p class="leading-relaxed text-ink-dim">Quem vai te atender: <span class="text-ink">Suporte Alfa</span></p>
                </div>

                <div class="relative flex items-center justify-center overflow-hidden rounded-[12px] border border-line bg-panel-raised"
                     :class="fase === 'dentro' ? 'min-h-[60vh] flex-1' : 'h-[300px]'">
                    <div x-show="fase !== 'dentro'" class="flex flex-col items-center gap-2.5 px-6 text-center text-ink-mute">
                        <template x-if="fase === 'fim'"><p class="text-[15px] text-ink" x-text="fimMotivo"></p></template>
                        <template x-if="fase !== 'fim'">
                            <div class="flex flex-col items-center gap-2.5">
                                <span class="h-10 w-10"><x-nav-icon name="video-camera" :peso="1.6" /></span>
                                <span x-text="cam ? 'Você entra com a câmera ligada' : 'Você entra com a câmera desligada'"></span>
                            </div>
                        </template>
                    </div>
                    <div x-ref="palco" x-show="fase === 'dentro'" class="absolute inset-0"></div>
                    <div x-ref="miniaturas" x-show="fase === 'dentro'" class="absolute bottom-[72px] right-3 flex max-w-[calc(100%-24px)] flex-wrap justify-end gap-2"></div>
                    <div x-ref="sons" class="hidden"></div>
                    <button type="button" x-show="precisaSom" x-cloak @click="ouvir()" class="absolute left-1/2 top-3 -translate-x-1/2 rounded-[8px] bg-brand px-4 py-2.5 font-semibold text-on-brand">Toque para ouvir</button>
                    <div x-show="fase !== 'fim'" class="absolute bottom-3 left-0 right-0 flex justify-center gap-3">
                        @include('alfaroom._controles')
                        <button type="button" x-show="fase === 'dentro'" x-cloak @click="sair()" class="h-12 rounded-full bg-crit px-5 font-semibold text-white">Sair</button>
                    </div>
                </div>

                <p x-show="erro" x-cloak x-text="erro" class="text-center text-[14px] text-crit"></p>
                <p x-show="aviso" x-cloak x-text="aviso" class="text-center text-[14px] text-ink-dim"></p>

                <form x-show="fase === 'antes' || fase === 'entrando'" @submit.prevent="entrar()" class="flex flex-col gap-5">
                    <label class="flex flex-col gap-1.5">
                        <span class="text-[13px] text-ink-dim">Seu nome</span>
                        <input type="text" x-model="nome" maxlength="60" required autocomplete="name" placeholder="Como quer ser chamado"
                               class="rounded-[8px] border border-btn-line bg-input px-3.5 py-3.5 text-[15px] text-ink">
                    </label>
                    <button class="{{ $principal }}" :disabled="fase === 'entrando'" x-text="fase === 'entrando' ? 'Entrando…' : 'Entrar na chamada'">Entrar na chamada</button>
                </form>
                <button type="button" x-show="fase === 'fim'" x-cloak @click="fase = 'antes'" class="{{ $principal }}">Entrar de novo</button>
            @endunless

            <p class="text-center text-[13px] leading-relaxed text-ink-mute">Funciona no navegador, sem instalar nada. A chamada não é gravada.</p>
        </main>
    </body>
</html>
