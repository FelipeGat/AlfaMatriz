@php
    $campo = 'w-full rounded-control border border-btn-line bg-canvas px-2.5 py-2 text-[13px] text-ink';
    $botao = 'inline-flex h-[28px] items-center whitespace-nowrap rounded-control border border-btn-line px-2.5 text-[12px] font-semibold text-ink-dim hover:border-brand hover:text-brand';
    $principal = 'inline-flex h-[32px] items-center whitespace-nowrap rounded-control bg-brand px-3.5 text-[12.5px] font-semibold text-on-brand hover:bg-brand-bright';
    $rotulo = 'font-mono text-[10.5px] uppercase tracking-caps text-ink-faint';
    $sistemas = fn ($cliente) => $cliente->sistemas->where('pivot.ativo', true)->pluck('nome')->implode(', ');
@endphp
{{-- Tela 1 do desenho do AlfaRoom (claude.ai/artifact/DWK9rxx6k74jhcFEhH8Ukz): números do dia,
     a lista com "Acessar" e, ao lado, o registro e o link do instalador. Editar e remover um
     computador ficam na ficha do cliente; aqui a linha tem uma ação só, como no desenho. --}}
<x-app-layout>
    <x-slot name="titulo">Acesso remoto</x-slot>
    <x-slot name="contexto"><span>RustDesk · servidor da Alfa</span></x-slot>
    @if ($podeIncluir)
        <x-slot name="acoes">
            <button type="button" x-data @click="$dispatch('open-modal', 'cadastrar-rustdesk')" class="{{ $principal }} h-[34px]">
                Cadastrar RustDesk de um cliente
            </button>
        </x-slot>
    @endif

    <div class="mx-auto w-full max-w-[1200px] space-y-5">
        @if (session('status'))<x-aviso>{{ session('status') }}</x-aviso>@endif
        @if ($errors->any())<x-aviso tom="critico" :segundos="0">{{ $errors->first() }}</x-aviso>@endif

        {{-- Abre o RustDesk na volta do registro (ver AcessoRemotoController::acessar). --}}
        @if (session('abrir_rustdesk'))
            {{-- Só depois de a página carregar: pedir o RustDesk no meio da leitura
                 interrompe a página e deixa a tela em branco (visto no staging). --}}
            <script>window.addEventListener('load', () => { window.location.href = @js(session('abrir_rustdesk')); });</script>
        @endif

        <div class="flex flex-wrap gap-2.5">
            <div class="min-w-[150px] rounded-panel border border-line bg-surface px-4 py-3">
                <div class="text-[22px] font-semibold text-ink">{{ $numeros['hoje'] }}</div>
                <div class="text-[12px] text-ink-mute">Acessos hoje</div>
            </div>
            <div class="min-w-[150px] rounded-panel border px-4 py-3 {{ $numeros['andamento'] ? 'border-brand/40 bg-brand/10' : 'border-line bg-surface' }}">
                <div class="text-[22px] font-semibold {{ $numeros['andamento'] ? 'text-brand-text' : 'text-ink' }}">{{ $numeros['andamento'] }}</div>
                <div class="text-[12px] text-ink-mute">Acesso em andamento</div>
            </div>
            <div class="min-w-[150px] rounded-panel border border-line bg-surface px-4 py-3">
                <div class="text-[22px] font-semibold text-ink">{{ $numeros['clientes'] }}</div>
                <div class="text-[12px] text-ink-mute">Clientes com RustDesk</div>
            </div>
        </div>

        <div class="flex flex-wrap items-start gap-5">
            <div class="min-w-0 flex-[3_1_560px]">
                <x-tabela min="560px" sub="Clientes" class="!bg-surface">
                    <x-slot name="cabecalho">
                        <form method="GET" action="{{ route('alfaroom.acesso-remoto') }}">
                            <label class="sr-only" for="busca-acesso">Buscar cliente ou número</label>
                            <input id="busca-acesso" type="search" name="q" value="{{ $busca }}" maxlength="80" placeholder="Buscar cliente ou número"
                                   class="h-[28px] w-[240px] max-w-full rounded-control border border-btn-line bg-canvas px-2.5 text-[12.5px] text-ink">
                        </form>
                    </x-slot>
                    <thead>
                        <tr class="border-b border-line {{ $rotulo }}">
                            <th class="px-4 py-2.5 font-medium">Cliente</th>
                            <th class="px-2 py-2.5 font-medium">Sistema</th>
                            <th class="whitespace-nowrap px-2 py-2.5 font-medium">Nº RustDesk</th>
                            <th class="whitespace-nowrap px-2 py-2.5 font-medium">Último acesso</th>
                            <th class="px-4 py-2.5"><span class="sr-only">Ação</span></th>
                        </tr>
                    </thead>
                    <tbody class="text-[14px]">
                        @forelse ($computadores as $pc)
                            <tr class="border-t border-line">
                                <td class="px-4 py-3">
                                    <a href="{{ route('clientes.edit', $pc->cliente) }}" class="font-medium text-ink hover:text-brand">{{ $pc->cliente->nome_exibicao }}</a>
                                    @if ($pc->cliente->cidade)<div class="text-[12px] text-ink-mute">{{ $pc->cliente->cidade }}</div>@endif
                                </td>
                                <td class="px-2 py-3 text-ink-dim">{{ $sistemas($pc->cliente) ?: '—' }}</td>
                                <td class="whitespace-nowrap px-2 py-3">
                                    <div class="font-mono text-ink">{{ $pc->numero_legivel }}</div>
                                    <div class="text-[12px] text-ink-mute">{{ $pc->apelido }}</div>
                                </td>
                                <td class="whitespace-nowrap px-2 py-3 text-ink-dim">
                                    @if ($u = $pc->ultimoAcesso)
                                        {{ $u->iniciado_em->isToday() ? 'hoje, '.$u->iniciado_em->format('H:i') : ($u->iniciado_em->isYesterday() ? 'ontem' : $u->iniciado_em->format('d/m')) }}
                                    @else
                                        nunca
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @if ($podeEditar)
                                        <form method="POST" action="{{ route('alfaroom.computadores.acessar', $pc) }}">
                                            @csrf
                                            <button class="{{ $principal }}">Acessar</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-[13px] text-ink-mute">
                                {{ $busca !== '' ? 'Nenhum computador com essa busca.' : 'Nenhum computador cadastrado ainda. Use "Cadastrar RustDesk de um cliente", no alto.' }}
                            </td></tr>
                        @endforelse
                    </tbody>
                </x-tabela>
                <p class="px-1 pt-2.5 text-[12px] text-ink-mute">"Acessar" abre o RustDesk no seu computador já com o número do cliente. O cliente passa a senha da hora, como no AnyDesk. Para corrigir ou remover um número, abra a ficha do cliente.</p>
            </div>

            <aside class="flex min-w-0 flex-[1_1_300px] flex-col gap-5">
                <section class="rounded-panel border border-line bg-surface">
                    <div class="border-b border-line px-4 py-3 {{ $rotulo }}">Registro de acessos · hoje</div>
                    @forelse ($registro as $a)
                        <div class="flex flex-col gap-1 border-b border-line px-4 py-3 last:border-b-0">
                            <div class="flex items-center gap-2">
                                <span class="min-w-0 flex-1 truncate font-medium text-ink">{{ $a->cliente?->nome_exibicao ?? 'Cliente removido' }}</span>
                                @if ($a->estaAberto())
                                    <span class="shrink-0 rounded-full bg-brand/15 px-2 py-0.5 text-[11px] text-brand-text">Em andamento</span>
                                @elseif ($a->fim_automatico)
                                    <span class="shrink-0 rounded-full bg-warn-tint px-2 py-0.5 text-[11px] text-warn">Sem fim informado</span>
                                @else
                                    <span class="shrink-0 rounded-full bg-head px-2 py-0.5 text-[11px] text-ink-dim">Encerrado</span>
                                @endif
                            </div>
                            <div class="flex items-center gap-2 text-[12px] text-ink-mute">
                                <span class="min-w-0 flex-1 truncate">
                                    {{ $a->usuario?->name }} ·
                                    @if ($a->estaAberto())
                                        desde {{ $a->iniciado_em->isToday() ? $a->iniciado_em->format('H:i') : $a->iniciado_em->format('d/m H:i') }}
                                    @elseif ($a->fim_automatico)
                                        {{ $a->iniciado_em->format('H:i') }}
                                    @else
                                        {{ $a->iniciado_em->format('H:i') }} – {{ $a->encerrado_em->format('H:i') }}
                                    @endif
                                </span>
                                @if ($a->estaAberto() && $podeEditar)
                                    <form method="POST" action="{{ route('alfaroom.acessos.encerrar', $a) }}" class="shrink-0">
                                        @csrf
                                        <button class="{{ $botao }}">Encerrar</button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="px-4 py-3 text-[12.5px] text-ink-mute">Nenhum acesso hoje.</p>
                    @endforelse
                </section>

                <section class="flex flex-col gap-2.5 rounded-panel border border-line bg-surface p-4">
                    <div class="{{ $rotulo }}">Cliente novo</div>
                    @if ($instalador = config('alfaroom.instalador_url'))
                        <p class="text-[13px] leading-relaxed text-ink-dim">Mande este link pelo WhatsApp. O cliente instala uma vez o RustDesk da Alfa, já configurado para o nosso servidor.</p>
                        <div x-data="{ copiado: false }" class="flex items-center gap-2 rounded-control border border-btn-line bg-canvas px-2.5 py-2">
                            <span class="min-w-0 flex-1 truncate font-mono text-[12px] text-brand-text">{{ $instalador }}</span>
                            <button type="button" class="{{ $botao }}" @click="navigator.clipboard.writeText(@js($instalador)); copiado = true; setTimeout(() => copiado = false, 2000)" x-text="copiado ? 'Copiado' : 'Copiar'">Copiar</button>
                        </div>
                    @else
                        <p class="text-[13px] leading-relaxed text-ink-dim">Aqui vai aparecer o link do RustDesk da Alfa para mandar ao cliente pelo WhatsApp. Ele sai quando o servidor do RustDesk estiver no ar.</p>
                    @endif
                </section>
            </aside>
        </div>
    </div>

    @if ($podeIncluir)
        <x-modal name="cadastrar-rustdesk" maxWidth="md" :show="$errors->hasAny(['cliente_id', 'apelido', 'rustdesk_id'])">
            <form method="POST" action="{{ route('alfaroom.computadores.store') }}" class="space-y-4 p-5">
                @csrf
                <h2 class="font-display text-[15.5px] font-semibold text-ink">Cadastrar RustDesk de um cliente</h2>
                <label class="block space-y-1 text-[12px] text-ink-mute">Cliente
                    <select name="cliente_id" required class="{{ $campo }}">
                        <option value="">Escolha o cliente</option>
                        @foreach ($clientes as $c)
                            <option value="{{ $c->id }}" @selected((int) old('cliente_id') === $c->id)>{{ $c->nome_exibicao }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block space-y-1 text-[12px] text-ink-mute">Computador
                    <input name="apelido" value="{{ old('apelido') }}" maxlength="60" required placeholder="Recepção, Caixa 2…" class="{{ $campo }}">
                </label>
                <label class="block space-y-1 text-[12px] text-ink-mute">Número do RustDesk (o cliente vê na tela do RustDesk)
                    <input name="rustdesk_id" value="{{ old('rustdesk_id') }}" inputmode="numeric" required placeholder="123 456 789" class="{{ $campo }} font-mono">
                </label>
                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" x-on:click="$dispatch('close')" class="{{ $botao }} h-[32px]">Cancelar</button>
                    <button class="{{ $principal }}">Cadastrar</button>
                </div>
            </form>
        </x-modal>
    @endif
</x-app-layout>
