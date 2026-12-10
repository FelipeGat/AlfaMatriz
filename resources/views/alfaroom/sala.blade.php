@php
    $botao = 'inline-flex h-[34px] flex-1 items-center justify-center whitespace-nowrap rounded-control border border-btn-line px-3 text-[13px] text-ink hover:border-brand hover:text-brand';
    $principal = 'inline-flex h-[38px] items-center justify-center whitespace-nowrap rounded-control bg-brand px-3.5 text-[13px] font-semibold text-on-brand hover:bg-brand-bright';
    $rotulo = 'font-mono text-[10.5px] uppercase tracking-caps text-ink-faint';
    // "Já abrir o acesso remoto junto": com um computador só, o clique em Entrar abre os dois.
    // Com vários, o cartão do lado mostra todos e quem atende escolhe.
    $acessarAoEntrar = $chamada->abrir_acesso && $computadores->count() === 1
        ? route('alfaroom.computadores.acessar', $computadores->first())
        : null;
    $opcoes = [
        'entrada' => route('alfaroom.chamadas.entrada', $chamada),
        'csrf' => csrf_token(),
        'nome' => auth()->user()->name,
        'convidado' => false,
        'camera' => false,
        'acessarAoEntrar' => $acessarAoEntrar,
    ];
@endphp
{{-- Tela 4 do desenho do AlfaRoom: a chamada em andamento, com o acesso remoto do mesmo
     cliente ao lado — no treinamento os dois andam juntos. --}}
<x-app-layout>
    <x-slot name="caminho">
        <div class="flex min-w-0 items-baseline gap-3">
            <a href="{{ route('alfaroom.chamadas') }}" class="shrink-0 text-[13px] text-ink-dim hover:text-brand">← Chamadas</a>
            <h1 class="truncate font-display text-[17px] font-semibold text-ink">{{ $chamada->cliente?->nome_exibicao ?? 'Cliente removido' }} · {{ $chamada->rotuloTipo() }}</h1>
        </div>
    </x-slot>
    <x-slot name="contexto"><span>Sem gravação</span></x-slot>

    @include('alfaroom._chamada')

    <div class="mx-auto flex w-full max-w-[1400px] flex-wrap items-stretch gap-4" x-data="chamadaAlfaRoom(@js($opcoes))">
        <section aria-label="Vídeo" class="flex min-w-0 flex-[999_1_560px] flex-col gap-3">
            <div class="relative flex min-h-[420px] flex-1 items-center justify-center overflow-hidden rounded-[10px] border border-line bg-panel-raised">
                {{-- Antes de entrar: um clique de propósito, que também libera o som no navegador. --}}
                <div x-show="fase !== 'dentro'" class="flex flex-col items-center gap-3 px-6 text-center">
                    <template x-if="fase === 'fim'">
                        <div class="flex flex-col items-center gap-3">
                            <p class="text-[15px] text-ink" x-text="fimMotivo"></p>
                            <button type="button" @click="fase = 'antes'; entrar()" class="{{ $principal }}">Entrar de novo</button>
                        </div>
                    </template>
                    <template x-if="fase !== 'fim'">
                        <div class="flex flex-col items-center gap-3">
                            <span class="h-11 w-11 text-ink-mute"><x-nav-icon name="video-camera" /></span>
                            <p class="max-w-[360px] text-[13.5px] leading-relaxed text-ink-dim">
                                @if ($configurado)
                                    Escolha embaixo se entra com microfone e câmera, e clique em Entrar.
                                @else
                                    O servidor de chamada ainda não está configurado.
                                @endif
                            </p>
                            @if ($configurado)
                                <button type="button" @click="entrar()" :disabled="fase === 'entrando'" class="{{ $principal }} px-5"
                                        x-text="fase === 'entrando' ? 'Entrando…' : 'Entrar na chamada'">Entrar na chamada</button>
                            @endif
                        </div>
                    </template>
                </div>
                <div x-ref="palco" x-show="fase === 'dentro'" class="absolute inset-0"></div>
                <div x-ref="miniaturas" x-show="fase === 'dentro'" class="absolute bottom-3 right-3 flex max-w-[calc(100%-24px)] flex-wrap justify-end gap-2"></div>
                <div x-ref="sons" class="hidden"></div>
                <button type="button" x-show="precisaSom" x-cloak @click="ouvir()" class="absolute left-1/2 top-3 -translate-x-1/2 {{ $principal }}">Clique para ouvir a chamada</button>
            </div>

            <p x-show="erro" x-cloak x-text="erro" class="text-center text-[13px] text-crit"></p>
            <p x-show="aviso" x-cloak x-text="aviso" class="text-center text-[13px] text-ink-dim"></p>

            <div class="flex flex-wrap justify-center gap-3">
                @include('alfaroom._controles')
                @if ($podeEncerrar)
                    <form method="POST" action="{{ route('alfaroom.chamadas.encerrar', $chamada) }}" x-ref="formEncerrar">
                        @csrf
                        <button type="button" @click="encerrar($refs.formEncerrar)" class="h-12 rounded-full bg-crit px-5 text-[14px] font-semibold text-white hover:bg-crit/90">Encerrar</button>
                    </form>
                @endif
            </div>
            <p class="text-center text-[12px] text-ink-mute">"Encerrar" tira todo mundo da chamada e o link para de abrir. Para sair sem encerrar, volte para Chamadas.</p>
        </section>

        <aside class="flex min-w-0 max-w-[360px] flex-[1_1_300px] flex-col gap-4">
            @if ($computadores->isNotEmpty())
                <section class="flex flex-col gap-2.5 rounded-panel border border-brand/40 bg-surface p-4">
                    <div class="{{ $rotulo }} !text-brand-text">Acesso remoto deste cliente</div>
                    @foreach ($computadores as $pc)
                        <div class="flex items-center gap-2">
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-[13px] text-ink-dim">{{ $pc->apelido }}</div>
                                <div class="font-mono text-[13px] text-ink">{{ $pc->numero_legivel }}</div>
                            </div>
                            <button type="button" @click="acessar(@js(route('alfaroom.computadores.acessar', $pc)))" class="{{ $principal }} h-[32px] text-[12.5px]">Acessar a máquina</button>
                        </div>
                    @endforeach
                    <button type="button" x-show="acessoAberto" x-cloak @click="encerrarAcesso()" class="{{ $botao }} flex-none">Encerrar o acesso remoto</button>
                    <p class="text-[12px] leading-relaxed text-ink-mute">Abre o RustDesk ao lado. A chamada continua aberta; peça a senha da hora ao cliente pela própria chamada.</p>
                </section>
            @endif

            <section class="rounded-panel border border-line bg-surface">
                <div class="border-b border-line px-4 py-3 {{ $rotulo }}">Na chamada · <span x-text="pessoas.length">0</span></div>
                <template x-for="p in pessoas" :key="p.id">
                    <div class="flex justify-between gap-2 border-t border-line px-4 py-2.5 text-[13.5px] first:border-t-0">
                        <span class="truncate text-ink" x-text="p.nome"></span>
                        <span class="shrink-0 text-ink-mute" x-text="p.convidado ? 'convidado' : 'atendente'"></span>
                    </div>
                </template>
                <p x-show="pessoas.length === 0" class="px-4 py-2.5 text-[12.5px] text-ink-mute">Ninguém ainda. Quem entrar aparece aqui.</p>
            </section>

            <section class="flex flex-col gap-2 rounded-panel border border-line bg-surface p-4" x-data="{ copiado: false }">
                <div class="{{ $rotulo }}">Chamar mais alguém</div>
                <div class="flex gap-2">
                    <button type="button" class="{{ $botao }}" @click="navigator.clipboard.writeText(@js($chamada->link())); copiado = true; setTimeout(() => copiado = false, 2000)" x-text="copiado ? 'Copiado' : 'Copiar link'">Copiar link</button>
                    <a href="{{ $whatsapp }}" target="_blank" rel="noopener" class="{{ $botao }} !border-good/45 bg-good-tint">WhatsApp</a>
                </div>
            </section>
        </aside>
    </div>
</x-app-layout>
