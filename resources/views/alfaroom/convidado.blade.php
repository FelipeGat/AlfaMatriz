@php
    $principal = 'inline-flex h-[52px] w-full items-center justify-center rounded-[8px] bg-brand text-[16px] font-semibold text-on-brand hover:bg-brand-bright disabled:opacity-60';
    $aba = 'h-[38px] flex-1 rounded-[6px] text-[14px] transition';
    $titulos = ['suporte' => 'Chamada de suporte', 'audio' => 'Chamada de áudio', 'treinamento' => 'Treinamento', 'reuniao' => 'Reunião'];
    $quem = $atendente ? (strtok(trim($atendente), ' ') ?: $atendente) : 'a Alfa';
    $opcoes = $aberta ? [
        'entrada' => route('alfaroom.convidado.entrada', $chamada->codigo),
        'presenca' => route('alfaroom.convidado.presenca', $chamada->codigo),
        'estado' => route('alfaroom.convidado.estado', $chamada->codigo),
        'csrf' => csrf_token(),
        'convidado' => true,
        'video' => $chamada->temVideo(),
        // No treinamento o cliente entra ouvindo, de microfone fechado, e abre quando quiser falar.
        'mic' => $chamada->tipo !== 'treinamento',
        'cam' => $chamada->tipo === 'reuniao',
        'arranjo' => in_array($chamada->tipo, ['reuniao', 'audio'], true) ? 'grade' : 'palco',
        'previa' => true,
    ] : null;
@endphp
{{-- Telas 8, 9 e 10 do desenho do Room: o que o cliente vê ao abrir o link. Sem login, sem
     menu, feita para o celular; no computador, o chat fica ao lado. Antes de entrar: quem vai
     atender e se já está lá, a própria câmera, o microfone captando e o nome. Dentro, sem
     ninguém da Alfa: o "aguardando" e o recado. --}}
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
        <main class="mx-auto flex min-h-screen w-full max-w-[1100px] flex-col gap-4 px-4 py-5 sm:px-6 sm:py-7"
              @if ($aberta) x-data="salaRoom(@js($opcoes))" @endif>
            <div class="flex items-center gap-3">
                <span class="font-display text-[20px] font-semibold text-brand-text">Alfa Soluções</span>
                @if ($aberta)
                    <span class="flex-1"></span>
                    <span x-show="fase === 'dentro'" x-cloak class="rounded-full bg-brand/15 px-2.5 py-0.5 text-[12px] text-brand-text">Ao vivo</span>
                @endif
            </div>

            @unless ($aberta)
                <div class="flex flex-col gap-2">
                    <h1 class="text-[24px] font-semibold leading-tight">
                        {{ $chamada ? 'Esta chamada já terminou' : 'Link não encontrado' }}
                    </h1>
                    <p class="leading-relaxed text-ink-dim">Peça um link novo a quem te atende na Alfa.</p>
                </div>
            @else
                {{-- Antes de entrar --}}
                <div x-show="fase === 'antes' || fase === 'entrando'" class="mx-auto flex w-full max-w-[440px] flex-col gap-4">
                    <div class="flex flex-col gap-1.5">
                        <h1 class="text-[24px] font-semibold leading-tight">{{ $titulos[$chamada->tipo] ?? 'Chamada' }}</h1>
                        <p class="leading-relaxed text-ink-dim">Com <span class="text-ink">{{ $atendente ?? 'a equipe' }}</span>, da Alfa</p>
                        <p x-show="equipeDentro === true" x-cloak class="flex items-center gap-2 text-[14px] text-good">
                            <span class="h-2 w-2 rounded-full bg-good"></span>{{ $quem }} já está na sala esperando você
                        </p>
                        <p x-show="equipeDentro === false" x-cloak class="text-[14px] text-ink-dim">{{ $quem }} ainda não entrou. Pode entrar e esperar lá dentro.</p>
                    </div>

                    <div class="relative flex items-center justify-center overflow-hidden rounded-[12px] border border-line bg-panel-raised {{ $chamada->temVideo() ? 'h-[240px]' : 'h-[150px]' }}">
                        <div x-ref="previa" x-show="cam" class="absolute inset-0"></div>
                        <div x-show="!cam" class="flex flex-col items-center gap-2 px-6 text-center text-[14px] text-ink-mute">
                            <span class="h-9 w-9"><x-nav-icon :name="$chamada->temVideo() ? 'video-camera' : 'microphone'" :peso="1.6" /></span>
                            <span>{{ $chamada->temVideo() ? 'Você entra com a câmera desligada' : 'Chamada só de voz' }}</span>
                        </div>
                        <div x-show="mic" x-cloak class="absolute left-3 top-3 flex items-center gap-1.5 rounded-[6px] bg-black/50 px-2 py-1 text-[12px] text-white" aria-live="polite">
                            <span class="flex h-3 items-end gap-[2px]" aria-hidden="true">
                                <template x-for="i in 4" :key="i"><span class="w-[3px] rounded-[1px]" :style="'height:' + (i * 3) + 'px'" :class="nivel >= i ? 'bg-good' : 'bg-white/30'"></span></template>
                            </span>
                            <span x-text="nivel > 0 ? 'estamos te ouvindo' : 'fale algo para testar'"></span>
                        </div>
                        <div class="absolute bottom-3 left-0 right-0 flex justify-center gap-3">
                            @include('alfaroom._controles')
                        </div>
                    </div>

                    <label x-show="microfones.length > 1" x-cloak class="flex flex-col gap-1.5">
                        <span class="text-[13px] text-ink-dim">Microfone</span>
                        <select x-model="microfone" @change="trocarMicrofone()" class="rounded-[8px] border border-btn-line bg-input px-3 py-3 text-[15px] text-ink">
                            <template x-for="m in microfones" :key="m.id"><option :value="m.id" x-text="m.nome" :selected="m.id === microfone"></option></template>
                        </select>
                    </label>

                    <p x-show="aviso" x-cloak x-text="aviso" class="text-[14px] text-ink-dim"></p>

                    <form @submit.prevent="entrar()" class="flex flex-col gap-4">
                        <label class="flex flex-col gap-1.5">
                            <span class="text-[13px] text-ink-dim">Seu nome</span>
                            <input type="text" x-model="nome" maxlength="60" required autocomplete="name" placeholder="Como quer ser chamado"
                                   class="rounded-[8px] border border-btn-line bg-input px-3.5 py-3.5 text-[15px] text-ink">
                        </label>
                        <p x-show="erro" x-cloak x-text="erro" class="text-[14px] text-crit"></p>
                        <button class="{{ $principal }}" :disabled="fase === 'entrando'" x-text="fase === 'entrando' ? 'Entrando…' : 'Entrar na chamada'">Entrar na chamada</button>
                    </form>
                </div>

                {{-- Dentro, e depois de sair --}}
                <div x-show="fase === 'dentro' || fase === 'fim'" x-cloak class="flex flex-1 flex-col gap-4 lg:flex-row">
                    <div class="flex min-w-0 flex-col gap-3 lg:flex-[999_1_560px]">
                        <div class="relative flex h-[46vh] min-h-[240px] items-center justify-center overflow-hidden rounded-[12px] border border-line bg-panel-raised lg:h-auto lg:min-h-[480px] lg:flex-1">
                            <div x-ref="palco" x-show="fase === 'dentro'" class="absolute inset-0"></div>
                            <div x-ref="miniaturas" x-show="fase === 'dentro'" class="absolute right-3 top-3 flex max-w-[calc(100%-24px)] flex-wrap justify-end gap-2"></div>
                            <div x-ref="sons" class="hidden"></div>

                            {{-- Ninguém da Alfa ainda: o cliente não fica olhando para uma sala vazia sem saber por quê. --}}
                            <template x-if="fase === 'dentro' && equipeDentro === false">
                                <div class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-panel-raised/90 px-6 text-center">
                                    <span class="flex h-16 w-16 items-center justify-center rounded-full border-2 border-dashed border-brand/50 font-display text-[20px] font-semibold text-brand-text">{{ \Illuminate\Support\Str::upper(mb_substr($quem, 0, 1)) }}</span>
                                    <h2 class="text-[20px] font-semibold">Aguardando {{ $quem }} entrar…</h2>
                                    <p class="max-w-[320px] leading-relaxed text-ink-dim">Você já está na sala. {{ $quem }} foi avisado e entra em instantes.</p>
                                    <p x-show="recado" x-text="recado" class="rounded-[8px] bg-brand/15 px-3 py-2 text-[14px] text-ink"></p>
                                </div>
                            </template>

                            <template x-if="fase === 'fim'">
                                <div class="flex flex-col items-center gap-3 px-6 text-center">
                                    <p class="text-[16px] text-ink" x-text="fimMotivo"></p>
                                    <button type="button" @click="entrarDeNovo()" class="inline-flex h-[44px] items-center rounded-[8px] bg-brand px-5 font-semibold text-on-brand">Entrar de novo</button>
                                </div>
                            </template>

                            <div class="pointer-events-none absolute left-1/2 top-3 flex -translate-x-1/2 flex-col items-center gap-1.5" aria-live="polite">
                                <template x-if="reconectando">
                                    <span class="rounded-full border border-warn-line bg-warn-tint px-3.5 py-1.5 text-[13px] text-warn">Reconectando…</span>
                                </template>
                                <template x-for="a in avisos" :key="a.id">
                                    <span class="whitespace-nowrap rounded-full border border-good-line bg-good-tint px-3.5 py-1.5 text-[13px] text-ink" x-text="a.texto"></span>
                                </template>
                            </div>
                            <button type="button" x-show="precisaSom" x-cloak @click="ouvir()" class="absolute bottom-3 left-1/2 -translate-x-1/2 rounded-[8px] bg-brand px-4 py-2.5 font-semibold text-on-brand">Toque para ouvir</button>
                        </div>

                        <p x-show="aviso && fase === 'dentro'" x-cloak x-text="aviso" class="text-center text-[14px] text-ink-dim"></p>

                        <div x-show="fase === 'dentro'" class="flex justify-center gap-3">
                            @include('alfaroom._controles')
                            <button type="button" @click="sair()" class="h-12 rounded-full bg-crit px-5 font-semibold text-white">Sair</button>
                        </div>
                    </div>

                    <section x-show="fase === 'dentro'" class="flex min-h-[320px] min-w-0 flex-col rounded-[12px] border border-line bg-surface lg:max-w-[360px] lg:flex-[1_1_300px]">
                        <div role="tablist" class="m-2 flex rounded-[8px] bg-chip p-[3px]">
                            <button type="button" role="tab" @click="aba = 'pessoas'" :aria-selected="(aba === 'pessoas').toString()" class="{{ $aba }}"
                                    :class="aba === 'pessoas' ? 'bg-surface font-semibold text-ink' : 'text-ink-dim'">Pessoas · <span x-text="pessoas.length"></span></button>
                            <button type="button" role="tab" @click="aba = 'chat'" :aria-selected="(aba === 'chat').toString()" class="{{ $aba }}"
                                    :class="aba === 'chat' ? 'bg-surface font-semibold text-ink' : 'text-ink-dim'">
                                Chat<span x-show="naoLidas" x-cloak class="ml-1.5 rounded-full bg-warn px-1.5 text-[11px] font-semibold text-canvas" x-text="naoLidas"></span>
                            </button>
                        </div>
                        <div x-show="aba === 'chat'" class="flex min-h-0 flex-1 flex-col">
                            @include('alfaroom._chat')
                        </div>
                        <div x-show="aba === 'pessoas'">
                            <template x-for="p in pessoas" :key="p.id">
                                <div class="flex items-center gap-2 border-t border-line px-4 py-2.5 text-[14px]">
                                    <span class="h-2 w-2 shrink-0 rounded-full" :class="p.falando ? 'bg-good' : 'bg-transparent'"></span>
                                    <span class="min-w-0 flex-1 truncate" x-text="p.nome"></span>
                                    <span x-show="p.mudo" class="h-4 w-4 shrink-0 text-crit" title="Microfone fechado"><x-nav-icon name="microphone" :peso="1.8" /></span>
                                    <span class="shrink-0 text-[12px] text-ink-mute" x-text="p.convidado ? '' : 'Alfa'"></span>
                                </div>
                            </template>
                        </div>
                    </section>
                </div>
            @endunless

            <p class="text-center text-[13px] leading-relaxed text-ink-mute">Funciona no navegador, sem instalar nada. A chamada não é gravada.</p>
        </main>
    </body>
</html>
