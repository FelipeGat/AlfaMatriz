@php
    $botao = 'inline-flex h-[34px] flex-1 items-center justify-center whitespace-nowrap rounded-control border border-btn-line px-3 text-[13px] text-ink hover:border-brand hover:text-brand';
    $principal = 'inline-flex h-[38px] items-center justify-center whitespace-nowrap rounded-control bg-brand px-3.5 text-[13px] font-semibold text-on-brand hover:bg-brand-bright';
    $rotulo = 'font-mono text-[10.5px] uppercase tracking-caps text-ink-faint';
    $aba = 'flex-1 border-b-2 px-2 py-2.5 text-[13px] transition';
    // "Já abrir o acesso remoto junto": com um computador só, entrar abre os dois.
    // Com vários, o cartão do lado mostra todos e quem atende escolhe.
    $acessarAoEntrar = $chamada->abrir_acesso && $computadores->count() === 1
        ? route('alfaroom.computadores.acessar', $computadores->first())
        : null;
    $opcoes = [
        'entrada' => route('alfaroom.chamadas.entrada', $chamada),
        'presenca' => route('alfaroom.chamadas.presenca', $chamada),
        'csrf' => csrf_token(),
        'nome' => auth()->user()->name,
        'convidado' => false,
        'video' => $chamada->temVideo(),
        'mic' => true,
        // Na reunião e no treinamento quem é da Alfa aparece; no suporte, liga se quiser.
        'cam' => in_array($chamada->tipo, ['reuniao', 'treinamento'], true),
        'arranjo' => in_array($chamada->tipo, ['reuniao', 'audio'], true) ? 'grade' : 'palco',
        'entrarJa' => $entrarJa && $configurado,
        'acessarAoEntrar' => $acessarAoEntrar,
    ];
    $convidar = ! $chamada->ehFixa();
@endphp
{{-- Tela 7 do desenho do Room (e a 11, na sala da equipe): a sala em andamento. Ao lado, o
     acesso remoto do cliente (no suporte), o chat, quem está dentro e o convite. --}}
<x-app-layout>
    <x-slot name="caminho">
        <div class="flex min-w-0 items-baseline gap-3">
            <a href="{{ route('alfaroom.chamadas') }}" class="shrink-0 text-[13px] text-ink-dim hover:text-brand">← Salas</a>
            <h1 class="truncate font-display text-[17px] font-semibold text-ink">
                {{ $chamada->titulo() }}{{ $chamada->ehFixa() ? '' : ' · '.$chamada->rotuloTipo() }}
            </h1>
        </div>
    </x-slot>
    <x-slot name="contexto"><span>{{ $chamada->ehFixa() ? 'Sala da equipe · sempre aberta · ' : '' }}Sem gravação</span></x-slot>

    @include('alfaroom._chamada')

    <div class="mx-auto flex w-full max-w-[1400px] flex-wrap items-stretch gap-4" x-data="salaRoom(@js($opcoes))">
        <section aria-label="Vídeo" class="flex min-w-0 flex-[999_1_560px] flex-col gap-3">
            <div class="relative flex min-h-[460px] flex-1 items-center justify-center overflow-hidden rounded-[10px] border border-line bg-panel-raised">
                {{-- Antes de entrar e depois de sair. --}}
                <div x-show="fase !== 'dentro'" class="flex flex-col items-center gap-3 px-6 text-center">
                    <template x-if="fase === 'fim'">
                        <div class="flex flex-col items-center gap-3">
                            <p class="text-[15px] text-ink" x-text="fimMotivo"></p>
                            <div class="flex flex-wrap justify-center gap-2">
                                <button type="button" @click="entrarDeNovo()" class="{{ $principal }}">Entrar de novo</button>
                                <a href="{{ route('alfaroom.chamadas') }}" class="inline-flex h-[38px] items-center rounded-control border border-btn-line px-3.5 text-[13px] text-ink hover:border-brand hover:text-brand">Voltar para Salas</a>
                            </div>
                        </div>
                    </template>
                    <template x-if="fase !== 'fim'">
                        <div class="flex flex-col items-center gap-3">
                            <span class="h-11 w-11 text-ink-mute"><x-nav-icon :name="$chamada->temVideo() ? 'video-camera' : 'microphone'" /></span>
                            <p class="max-w-[360px] text-[13.5px] leading-relaxed text-ink-dim">
                                @if ($configurado)
                                    <span x-text="fase === 'entrando' ? 'Entrando na sala…' : 'Escolha embaixo como quer entrar e clique em Entrar.'"></span>
                                @else
                                    O servidor de chamada ainda não está configurado.
                                @endif
                            </p>
                            @if ($configurado)
                                <button type="button" x-show="fase === 'antes'" @click="entrar()" class="{{ $principal }} px-5">Entrar na sala</button>
                            @endif
                        </div>
                    </template>
                </div>
                <div x-ref="palco" x-show="fase === 'dentro'" class="absolute inset-0"></div>
                <div x-ref="miniaturas" x-show="fase === 'dentro'" class="absolute bottom-3 right-3 flex max-w-[calc(100%-24px)] flex-wrap justify-end gap-2"></div>
                <div x-ref="sons" class="hidden"></div>

                {{-- Quem entrou e saiu, por 4 s; e a conexão caindo. --}}
                <div class="pointer-events-none absolute left-1/2 top-3 flex -translate-x-1/2 flex-col items-center gap-1.5" aria-live="polite">
                    <template x-if="reconectando">
                        <span class="rounded-full border border-warn-line bg-warn-tint px-3.5 py-1.5 text-[13px] text-warn backdrop-blur">Reconectando…</span>
                    </template>
                    <template x-for="a in avisos" :key="a.id">
                        <span class="whitespace-nowrap rounded-full border border-good-line bg-good-tint px-3.5 py-1.5 text-[13px] text-ink backdrop-blur" x-text="a.texto"></span>
                    </template>
                </div>
                <button type="button" x-show="precisaSom" x-cloak @click="ouvir()" class="absolute bottom-3 left-1/2 -translate-x-1/2 {{ $principal }}">Clique para ouvir a chamada</button>
            </div>

            <p x-show="erro" x-cloak x-text="erro" class="text-center text-[13px] text-crit"></p>
            <p x-show="aviso" x-cloak x-text="aviso" class="text-center text-[13px] text-ink-dim"></p>

            <div class="flex flex-wrap items-center justify-center gap-3">
                @include('alfaroom._controles')
                <template x-if="fase === 'dentro'">
                    <div class="flex items-center gap-3">
                        <span class="mx-1 h-8 w-px bg-line"></span>
                        <button type="button" @click="sair()" class="h-12 rounded-full border border-btn-line px-5 text-[14px] font-semibold text-ink hover:border-brand">Sair</button>
                    </div>
                </template>
                @if ($podeEncerrar)
                    <form method="POST" action="{{ route('alfaroom.chamadas.encerrar', $chamada) }}" x-ref="formEncerrar" class="flex items-center gap-2">
                        @csrf
                        <button type="button" @click="encerrar($refs.formEncerrar)" class="h-12 rounded-full bg-crit px-5 text-[14px] font-semibold text-white hover:bg-crit/90"
                                x-text="confirmandoFim ? 'Sim, tirar todos e encerrar' : 'Encerrar para todos'">Encerrar para todos</button>
                        <button type="button" x-show="confirmandoFim" x-cloak @click="confirmandoFim = false" class="h-12 rounded-full px-4 text-[14px] text-ink-dim hover:text-ink">Cancelar</button>
                    </form>
                @endif
            </div>
            <p class="text-center text-[12px] text-ink-mute">
                @if ($podeEncerrar)
                    Sair: você sai e a sala continua. Encerrar para todos: tira todo mundo e o link para de abrir.
                @else
                    Sair: você sai e a sala continua aberta para quem ficou.
                @endif
            </p>
        </section>

        <aside class="flex min-w-0 max-w-[380px] flex-[1_1_320px] flex-col gap-3">
            @if ($computadores->isNotEmpty())
                <section class="flex flex-col gap-2.5 rounded-panel border border-brand/40 bg-surface p-3.5">
                    <div class="{{ $rotulo }} !text-brand-text">Acesso remoto</div>
                    @foreach ($computadores as $pc)
                        <div class="flex items-center gap-2">
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-[12.5px] text-ink-dim">{{ $pc->apelido }}</div>
                                <div class="font-mono text-[13px] text-ink">{{ $pc->numero_legivel }}</div>
                            </div>
                            <button type="button" @click="acessar(@js(route('alfaroom.computadores.acessar', $pc)))" class="{{ $principal }} h-[32px] text-[12.5px]">Acessar a máquina</button>
                        </div>
                    @endforeach
                    <button type="button" x-show="acessoAberto" x-cloak @click="encerrarAcesso()" class="{{ $botao }} flex-none">Encerrar o acesso remoto</button>
                    <p class="text-[12px] leading-relaxed text-ink-mute">Abre o RustDesk ao lado; a chamada continua. A senha da hora o cliente pode mandar pelo chat.</p>
                </section>
            @endif

            <section class="flex min-h-[420px] flex-1 flex-col rounded-panel border border-line bg-surface">
                <div role="tablist" class="flex border-b border-line">
                    <button type="button" role="tab" @click="aba = 'chat'" :aria-selected="(aba === 'chat').toString()" class="{{ $aba }}"
                            :class="aba === 'chat' ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-dim hover:text-ink'">
                        Chat<span x-show="naoLidas" x-cloak class="ml-1.5 rounded-full bg-warn px-1.5 text-[11px] font-semibold text-canvas" x-text="naoLidas"></span>
                    </button>
                    <button type="button" role="tab" @click="aba = 'pessoas'" :aria-selected="(aba === 'pessoas').toString()" class="{{ $aba }}"
                            :class="aba === 'pessoas' ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-dim hover:text-ink'">
                        Pessoas · <span x-text="pessoas.length">0</span>
                    </button>
                    @if ($convidar)
                        <button type="button" role="tab" @click="aba = 'convidar'" :aria-selected="(aba === 'convidar').toString()" class="{{ $aba }}"
                                :class="aba === 'convidar' ? 'border-brand font-semibold text-ink' : 'border-transparent text-ink-dim hover:text-ink'">Convidar</button>
                    @endif
                </div>

                <div x-show="aba === 'chat'" class="flex min-h-0 flex-1 flex-col">
                    @include('alfaroom._chat')
                </div>

                <div x-show="aba === 'pessoas'" x-cloak>
                    <template x-for="p in pessoas" :key="p.id">
                        <div class="flex items-center gap-2 border-b border-line px-4 py-2.5 text-[13.5px]">
                            <span class="h-2 w-2 shrink-0 rounded-full" :class="p.falando ? 'bg-good' : 'bg-transparent'"></span>
                            <span class="min-w-0 flex-1 truncate text-ink" x-text="p.nome"></span>
                            <span x-show="p.mudo" class="h-4 w-4 shrink-0 text-crit" title="Microfone fechado"><x-nav-icon name="microphone" :peso="1.8" /></span>
                            <span class="shrink-0 text-[12px] text-ink-mute" x-text="p.convidado ? 'cliente' : 'Alfa'"></span>
                        </div>
                    </template>
                    <p x-show="pessoas.length === 0" class="px-4 py-3 text-[12.5px] text-ink-mute">Ninguém ainda. Quem entrar aparece aqui.</p>
                </div>

                @if ($convidar)
                    <div x-show="aba === 'convidar'" x-cloak class="flex flex-col gap-3 p-4">
                        <div class="{{ $rotulo }}">Link da sala · vale até a sala acabar</div>
                        <div class="break-all rounded-control border border-btn-line bg-canvas px-3 py-2.5 font-mono text-[12.5px] text-ink">{{ $chamada->link() }}</div>
                        <button type="button" class="{{ $botao }} flex-none" @click="copiar(@js($chamada->link()), $el)">Copiar link</button>

                        @if ($conversa && $conversa->janelaAberta())
                            <button type="button" class="{{ $principal }}" @click="convidarPeloSuporte(@js(route('alfaroom.chamadas.whatsapp', $chamada)))">Enviar pelo WhatsApp do suporte</button>
                            <p x-show="msgConvite" x-cloak x-text="msgConvite" class="text-[12.5px] text-ink-dim"></p>
                            <p class="text-[12px] leading-relaxed text-ink-mute">Vai na conversa que o cliente já tem com o número de suporte, e fica registrado lá.</p>
                            <a href="{{ $whatsapp }}" target="_blank" rel="noopener" class="text-[12.5px] text-ink-dim underline hover:text-brand">Ou enviar pelo meu WhatsApp</a>
                        @else
                            <a href="{{ $whatsapp }}" target="_blank" rel="noopener" class="{{ $botao }} flex-none !border-good/45 bg-good-tint">Enviar pelo meu WhatsApp</a>
                            <p class="text-[12px] leading-relaxed text-ink-mute">
                                @if ($conversa)
                                    O cliente não escreveu no WhatsApp do suporte nas últimas 24 h, e aí o WhatsApp não deixa o suporte mandar. Vai pelo seu, já com o link escrito.
                                @else
                                    Abre a conversa com o cliente já com o link escrito. Ele abre no navegador, sem instalar nada.
                                @endif
                            </p>
                        @endif
                    </div>
                @endif
            </section>
        </aside>
    </div>
</x-app-layout>
