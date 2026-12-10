@php
    use App\Models\AcessoRemoto;
    $campo = 'rounded-control border border-btn-line bg-canvas px-2 py-1.5 text-[12.5px] text-ink';
    $botao = 'inline-flex h-[30px] items-center gap-1 whitespace-nowrap rounded-control border border-btn-line px-2.5 text-[12px] font-semibold text-ink-dim hover:border-brand hover:text-brand';
    $principal = 'inline-flex h-[30px] items-center whitespace-nowrap rounded-control bg-brand px-3 text-[12.5px] font-semibold text-on-brand hover:bg-brand-bright';
    $sistemas = fn ($cliente) => $cliente->sistemas->where('pivot.ativo', true)->pluck('nome')->implode(', ');
@endphp
<x-app-layout>
    <x-slot name="titulo">Acesso remoto</x-slot>
    <x-slot name="contexto"><span>AlfaRoom · RustDesk com o servidor da Alfa</span></x-slot>

    <div class="mx-auto w-full max-w-6xl space-y-4">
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
                <div class="text-[12px] text-ink-mute">Em andamento</div>
            </div>
            <div class="min-w-[150px] rounded-panel border border-line bg-surface px-4 py-3">
                <div class="text-[22px] font-semibold text-ink">{{ $numeros['clientes'] }}</div>
                <div class="text-[12px] text-ink-mute">Clientes com RustDesk</div>
            </div>
        </div>

        <div class="flex flex-wrap items-start gap-4">
            <div class="min-w-0 flex-[3_1_560px] space-y-2">
                <x-tabela min="560px" titulo="Computadores dos clientes">
                    <x-slot name="cabecalho">
                        <form method="GET" action="{{ route('alfaroom.acesso-remoto') }}" class="flex items-center gap-1.5">
                            <label class="sr-only" for="busca-acesso">Buscar cliente ou número</label>
                            <input id="busca-acesso" type="search" name="q" value="{{ $busca }}" maxlength="80" placeholder="Buscar cliente ou número" class="rounded-control border border-btn-line bg-canvas px-2 py-1 text-[12.5px] text-ink w-52">
                            <button class="{{ $botao }} !h-[26px]">Buscar</button>
                        </form>
                    </x-slot>
                    <thead>
                        <tr class="bg-head border-b border-line font-mono text-[10.5px] uppercase tracking-caps text-ink-faint">
                            <th class="px-4 py-2.5 font-semibold">Cliente</th>
                            <th class="px-2 py-2.5 font-semibold">Sistema</th>
                            <th class="whitespace-nowrap px-2 py-2.5 font-semibold">Nº RustDesk</th>
                            <th class="whitespace-nowrap px-2 py-2.5 font-semibold">Último acesso</th>
                            <th class="px-4 py-2.5 font-semibold text-right">Ações</th>
                        </tr>
                    </thead>
                        <tbody class="text-[13px]">
                            @forelse ($computadores as $pc)
                                <tr class="border-t border-line" x-data="{ editando: false }">
                                    <td class="px-4 py-2.5">
                                        <a href="{{ route('clientes.edit', $pc->cliente) }}" class="font-semibold text-ink hover:text-brand">{{ $pc->cliente->nome_exibicao }}</a>
                                        <div class="text-[12px] text-ink-mute">{{ $pc->apelido }}@if ($pc->cliente->cidade) · {{ $pc->cliente->cidade }}@endif</div>
                                    </td>
                                    <td class="px-2 py-2.5 text-ink-dim">{{ $sistemas($pc->cliente) ?: '—' }}</td>
                                    <td class="whitespace-nowrap px-2 py-2.5 font-mono text-ink">{{ $pc->numero_legivel }}</td>
                                    <td class="whitespace-nowrap px-2 py-2.5 text-ink-dim">
                                        @if ($u = $pc->ultimoAcesso)
                                            {{ $u->iniciado_em->isToday() ? 'hoje, '.$u->iniciado_em->format('H:i') : $u->iniciado_em->format('d/m/Y') }}
                                            <div class="text-[11.5px] text-ink-faint">{{ $u->usuario?->name }}</div>
                                        @else
                                            nunca
                                        @endif
                                    </td>
                                    <td class="px-4 py-2.5">
                                        <div class="flex items-center justify-end gap-1.5">
                                            @if ($podeEditar)
                                                <form method="POST" action="{{ route('alfaroom.computadores.acessar', $pc) }}">
                                                    @csrf
                                                    <button class="{{ $principal }}">Acessar</button>
                                                </form>
                                                {{-- Ícone, como o de remover ao lado: com "Editar" por extenso, a coluna
                                                     de ações empurrava a tabela para fora do painel. --}}
                                                <button type="button" @click="editando = !editando" :aria-expanded="editando"
                                                        class="inline-flex h-7 w-7 items-center justify-center rounded-tile text-ink-mute transition hover:bg-chip hover:text-brand"
                                                        title="Editar {{ $pc->apelido }}" aria-label="Editar {{ $pc->apelido }}">
                                                    <span class="h-[15px] w-[15px]"><x-nav-icon name="pencil" /></span>
                                                </button>
                                            @endif
                                            @if ($podeExcluir)
                                                <x-confirmar :action="route('alfaroom.computadores.destroy', $pc)" method="DELETE"
                                                             icone="trash" destrutivo confirmar="Remover"
                                                             :titulo="'Remover '.$pc->apelido.' de '.$pc->cliente->nome_exibicao.'?'"
                                                             mensagem="O número sai da lista. Os acessos já feitos continuam no registro." />
                                            @endif
                                        </div>
                                        @if ($podeEditar)
                                            <form x-show="editando" x-cloak method="POST" action="{{ route('alfaroom.computadores.update', $pc) }}" class="mt-2 flex flex-wrap justify-end gap-1.5">
                                                @csrf @method('PUT')
                                                <label class="sr-only" for="apelido-{{ $pc->id }}">Apelido</label>
                                                <input id="apelido-{{ $pc->id }}" name="apelido" value="{{ $pc->apelido }}" maxlength="60" required class="{{ $campo }} w-32">
                                                <label class="sr-only" for="numero-{{ $pc->id }}">Número do RustDesk</label>
                                                <input id="numero-{{ $pc->id }}" name="rustdesk_id" value="{{ $pc->numero_legivel }}" inputmode="numeric" required class="{{ $campo }} w-32 font-mono">
                                                <button class="{{ $botao }}">Salvar</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-4 py-6 text-center text-ink-mute">
                                    {{ $busca !== '' ? 'Nenhum computador com essa busca.' : 'Nenhum computador cadastrado ainda. Cadastre o número do RustDesk do cliente ao lado.' }}
                                </td></tr>
                            @endforelse
                        </tbody>
                </x-tabela>
                <p class="px-1 text-[12px] text-ink-mute">"Acessar" registra o acesso e abre o RustDesk no seu computador já com o número do cliente. O cliente passa a senha da hora, como no AnyDesk.</p>
            </div>

            <aside class="flex min-w-0 flex-[1_1_300px] flex-col gap-4">
                <section class="rounded-panel border border-line bg-surface">
                    <h2 class="border-b border-line px-4 py-2.5 font-display text-[15px] font-semibold text-ink">Registro de acessos · hoje</h2>
                    @forelse ($registro as $a)
                        <div class="flex flex-col gap-1 border-b border-line px-4 py-2.5 last:border-b-0">
                            <div class="flex items-center gap-2">
                                <span class="min-w-0 flex-1 truncate font-semibold text-ink">{{ $a->cliente?->nome_exibicao ?? 'Cliente removido' }}</span>
                                @if ($a->estaAberto())
                                    <span class="rounded-badge bg-brand/10 px-2 py-0.5 text-[11px] font-semibold text-brand-text">Em andamento</span>
                                @elseif ($a->fim_automatico)
                                    <span class="rounded-badge bg-warn-tint px-2 py-0.5 text-[11px] text-warn">Sem fim informado</span>
                                @else
                                    <span class="rounded-badge bg-head px-2 py-0.5 text-[11px] text-ink-dim">Encerrado</span>
                                @endif
                            </div>
                            <div class="text-[12px] text-ink-mute">
                                {{ $a->apelido }} · {{ $a->usuario?->name }} ·
                                @if ($a->estaAberto())
                                    desde {{ $a->iniciado_em->isToday() ? $a->iniciado_em->format('H:i') : $a->iniciado_em->format('d/m H:i') }}
                                @elseif ($a->fim_automatico)
                                    {{ $a->iniciado_em->format('H:i') }}
                                @else
                                    {{ $a->iniciado_em->format('H:i') }} – {{ $a->encerrado_em->format('H:i') }}
                                @endif
                            </div>
                            @if ($a->estaAberto() && $podeEditar)
                                <form method="POST" action="{{ route('alfaroom.acessos.encerrar', $a) }}">
                                    @csrf
                                    <button class="{{ $botao }}">Encerrar</button>
                                </form>
                            @endif
                        </div>
                    @empty
                        <p class="px-4 py-3 text-[12.5px] text-ink-mute">Nenhum acesso hoje.</p>
                    @endforelse
                </section>

                @if ($podeIncluir)
                    <section class="rounded-panel border border-line bg-surface">
                        <h2 class="border-b border-line px-4 py-2.5 font-display text-[15px] font-semibold text-ink">Cadastrar RustDesk de um cliente</h2>
                        <form method="POST" action="{{ route('alfaroom.computadores.store') }}" class="flex flex-col gap-2.5 px-4 py-3">
                            @csrf
                            <label class="flex flex-col gap-1 text-[12px] text-ink-mute">Cliente
                                <select name="cliente_id" required class="{{ $campo }}">
                                    <option value="">Escolha o cliente</option>
                                    @foreach ($clientes as $c)
                                        <option value="{{ $c->id }}" @selected((int) old('cliente_id') === $c->id)>{{ $c->nome_exibicao }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="flex flex-col gap-1 text-[12px] text-ink-mute">Computador
                                <input name="apelido" value="{{ old('apelido') }}" maxlength="60" required placeholder="Recepção, Caixa 2…" class="{{ $campo }}">
                            </label>
                            <label class="flex flex-col gap-1 text-[12px] text-ink-mute">Número do RustDesk
                                <input name="rustdesk_id" value="{{ old('rustdesk_id') }}" inputmode="numeric" required placeholder="123 456 789" class="{{ $campo }} font-mono">
                            </label>
                            <button class="{{ $principal }} self-start">Cadastrar</button>
                        </form>
                    </section>
                @endif

                <section class="flex flex-col gap-2 rounded-panel border border-line bg-surface px-4 py-3">
                    <h2 class="font-display text-[15px] font-semibold text-ink">Cliente novo</h2>
                    @if ($instalador = config('alfaroom.instalador_url'))
                        <p class="text-[12.5px] leading-relaxed text-ink-dim">Mande este link pelo WhatsApp. O cliente instala uma vez o RustDesk da Alfa, já configurado para o nosso servidor.</p>
                        <div x-data="{ copiado: false }" class="flex items-center gap-2 rounded-control border border-btn-line bg-canvas px-2.5 py-1.5">
                            <span class="min-w-0 flex-1 truncate font-mono text-[12px] text-brand-text">{{ $instalador }}</span>
                            <button type="button" class="{{ $botao }}" @click="navigator.clipboard.writeText(@js($instalador)); copiado = true; setTimeout(() => copiado = false, 2000)" x-text="copiado ? 'Copiado' : 'Copiar'">Copiar</button>
                        </div>
                    @else
                        <p class="text-[12.5px] leading-relaxed text-ink-dim">O link do instalador do RustDesk da Alfa aparece aqui quando o servidor do RustDesk estiver no ar.</p>
                    @endif
                </section>
            </aside>
        </div>
    </div>
</x-app-layout>
