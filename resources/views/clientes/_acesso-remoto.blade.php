@php
    $campo = 'rounded-control border border-btn-line bg-canvas px-2 py-1.5 text-[12.5px] text-ink';
    $botao = 'inline-flex h-[30px] items-center whitespace-nowrap rounded-control border border-btn-line px-2.5 text-[12px] font-semibold text-ink-dim hover:border-brand hover:text-brand';
    $principal = 'inline-flex h-[30px] items-center whitespace-nowrap rounded-control bg-brand px-3 text-[12.5px] font-semibold text-on-brand hover:bg-brand-bright';
    $podeEditar = auth()->user()->canPermissao('acesso_remoto', 'editar');
@endphp
{{-- AlfaRoom (10/12/2026): o número do RustDesk mora na ficha do cliente, onde
     quem atende já procura. A lista completa e o registro de acessos ficam na
     tela de Acesso remoto, e as duas gravam pelas mesmas rotas. --}}
<section class="rounded-panel border border-line bg-surface">
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-2.5">
        <h2 class="font-display text-[15px] font-semibold text-ink">Acesso remoto (RustDesk)</h2>
        <span class="flex-1"></span>
        <a href="{{ route('alfaroom.acesso-remoto') }}" class="text-[12px] text-ink-mute hover:text-brand">Registro de acessos</a>
    </div>
    {{-- Editar e remover moram aqui, e não na tela do Acesso remoto: lá a linha
         tem só o "Acessar", como no desenho; corrigir o número é coisa da ficha. --}}
    @forelse ($cliente->computadores as $pc)
        <div x-data="{ editando: false }" class="border-b border-line px-4 py-2.5 text-[13px]">
            <div class="flex flex-wrap items-center gap-3">
                <span class="min-w-0 flex-1 font-semibold text-ink">{{ $pc->apelido }}</span>
                <span class="font-mono text-ink">{{ $pc->numero_legivel }}</span>
                @if ($podeEditar)
                    <form method="POST" action="{{ route('alfaroom.computadores.acessar', $pc) }}">
                        @csrf
                        <button class="{{ $principal }}">Acessar</button>
                    </form>
                    <button type="button" @click="editando = !editando" :aria-expanded="editando"
                            class="inline-flex h-7 w-7 items-center justify-center rounded-tile text-ink-mute transition hover:bg-chip hover:text-brand"
                            title="Editar {{ $pc->apelido }}" aria-label="Editar {{ $pc->apelido }}">
                        <span class="h-[15px] w-[15px]"><x-nav-icon name="pencil" /></span>
                    </button>
                @endif
                @if (auth()->user()->canPermissao('acesso_remoto', 'excluir'))
                    <x-confirmar :action="route('alfaroom.computadores.destroy', $pc)" method="DELETE"
                                 icone="trash" destrutivo confirmar="Remover"
                                 :titulo="'Remover '.$pc->apelido.'?'"
                                 mensagem="O número sai do cadastro. Os acessos já feitos continuam no registro." />
                @endif
            </div>
            @if ($podeEditar)
                <form x-show="editando" x-cloak method="POST" action="{{ route('alfaroom.computadores.update', $pc) }}" class="mt-2 flex flex-wrap items-end gap-2">
                    @csrf @method('PUT')
                    <label class="flex flex-col gap-1 text-[12px] text-ink-mute">Computador
                        <input name="apelido" value="{{ $pc->apelido }}" maxlength="60" required class="{{ $campo }} w-44">
                    </label>
                    <label class="flex flex-col gap-1 text-[12px] text-ink-mute">Número do RustDesk
                        <input name="rustdesk_id" value="{{ $pc->numero_legivel }}" inputmode="numeric" required class="{{ $campo }} w-40 font-mono">
                    </label>
                    <button class="{{ $botao }}">Salvar</button>
                </form>
            @endif
        </div>
    @empty
        <p class="border-b border-line px-4 py-3 text-[12.5px] text-ink-mute">Nenhum computador deste cliente com o RustDesk da Alfa.</p>
    @endforelse
    @if (auth()->user()->canPermissao('acesso_remoto', 'incluir'))
        <form method="POST" action="{{ route('alfaroom.computadores.store') }}" class="flex flex-wrap items-end gap-2 px-4 py-3">
            @csrf
            <input type="hidden" name="cliente_id" value="{{ $cliente->id }}">
            <label class="flex flex-col gap-1 text-[12px] text-ink-mute">Computador
                <input name="apelido" maxlength="60" required placeholder="Recepção, Caixa 2…" class="{{ $campo }} w-44">
            </label>
            <label class="flex flex-col gap-1 text-[12px] text-ink-mute">Número do RustDesk
                <input name="rustdesk_id" inputmode="numeric" required placeholder="123 456 789" class="{{ $campo }} w-40 font-mono">
            </label>
            <button class="{{ $botao }}">Cadastrar</button>
        </form>
        @foreach (['apelido', 'rustdesk_id'] as $campoComErro)
            @error($campoComErro)<p class="px-4 pb-3 text-[12px] text-crit">{{ $message }}</p>@enderror
        @endforeach
    @endif
    {{-- A ficha não mostra aviso de sucesso em lugar nenhum (salvar volta para
         a lista); o único que chega aqui é o das rotas do acesso remoto. --}}
    @if (session('status'))
        <p class="px-4 pb-3 text-[12px] text-good">{{ session('status') }}</p>
    @endif
</section>
@if (session('abrir_rustdesk'))
    {{-- Só depois de a página carregar: pedir o RustDesk no meio da leitura
             interrompe a página e deixa a tela em branco (visto no staging). --}}
            <script>window.addEventListener('load', () => { window.location.href = @js(session('abrir_rustdesk')); });</script>
@endif
