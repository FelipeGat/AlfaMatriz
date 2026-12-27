@php
    $campo = 'w-full rounded-control border border-btn-line bg-canvas px-2.5 py-1.5 text-[13px] text-ink focus:border-brand focus:outline-none';
    $rotulo = 'mb-1 block font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint';
    $botao = 'inline-flex h-[30px] items-center rounded-control bg-brand px-3.5 text-[12.5px] font-semibold text-on-brand hover:bg-brand-bright';
@endphp
<x-app-layout>
    <x-slot name="titulo">Suporte WhatsApp</x-slot>
    <x-slot name="contexto"><span>Os nomes pelos quais o cliente é chamado e o cadastro não tem</span></x-slot>

    {{-- docs/specs/apelido-de-cliente: o apelido só ajuda a achar o cliente e a saber a torre; não dá acesso a dado sensível. --}}
    <div class="mx-auto w-full max-w-6xl space-y-4">
        @include('suporte._abas', ['aba' => 'apelidos'])
        @if (session('status'))<x-aviso>{{ session('status') }}</x-aviso>@endif
        @if ($errors->any())<x-aviso tom="critico" :segundos="0">{{ $errors->first() }}</x-aviso>@endif
        <p class="text-[12.5px] text-ink-dim">Apelido curto e comum (como "Centro") pode casar com uma frase que não é sobre o cliente. Use o que só ele é chamado.</p>

        <x-tabela min="640px">
                <thead><tr class="text-left font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint">
                    <th class="px-3 py-2">Apelido</th><th class="px-3 py-2">Complemento</th><th class="px-3 py-2">Cliente no Gestor</th><th class="px-3 py-2"></th>
                </tr></thead>
                <tbody>
                @forelse ($apelidos as $linha)
                    @php $a = $linha['modelo']; $cl = $linha['cliente']; @endphp
                    <tr class="border-t border-line align-top">
                        <td class="px-3 py-2">
                            @if ($podeEditar)
                                <form id="f{{ $a->id }}" method="POST" action="{{ route('suporte.apelidos.salvar', $a) }}">@csrf
                                    <input name="apelido" value="{{ $a->apelido }}" maxlength="120" required class="{{ $campo }}">
                                    <input type="hidden" name="gestor_cliente_id" value="{{ $a->gestor_cliente_id }}">
                                </form>
                            @else{{ $a->apelido }}@endif
                        </td>
                        <td class="px-3 py-2">
                            @if ($podeEditar)<input form="f{{ $a->id }}" name="complemento" value="{{ $a->complemento }}" maxlength="120" class="{{ $campo }}">@else{{ $a->complemento }}@endif
                        </td>
                        <td class="px-3 py-2">{{ $cl ? ($cl['fantasia'] ?? $cl['nome'] ?? $cl['razao'] ?? '') : 'cliente fora do retrato' }} <span class="text-ink-faint">#{{ $a->gestor_cliente_id }}</span></td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            @if ($podeEditar)
                                <button form="f{{ $a->id }}" class="{{ $botao }}">Salvar</button>
                                <form method="POST" action="{{ route('suporte.apelidos.apagar', $a) }}" class="inline" onsubmit="return confirm('Apagar este apelido?')">@csrf
                                    <button class="ml-1 text-[12px] font-semibold text-crit">Apagar</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-3 py-6 text-center text-ink-dim">Nenhum apelido cadastrado.</td></tr>
                @endforelse
                </tbody>
        </x-tabela>

        @if ($podeEditar)
            <form method="POST" action="{{ route('suporte.apelidos.criar') }}" class="grid gap-3 rounded-panel border border-line bg-surface p-4 sm:grid-cols-4">@csrf
                <div><label class="{{ $rotulo }}" for="ap">Apelido</label><input id="ap" name="apelido" maxlength="120" required class="{{ $campo }}"></div>
                <div><label class="{{ $rotulo }}" for="co">Complemento (opcional)</label><input id="co" name="complemento" maxlength="120" placeholder="torre Ipês" class="{{ $campo }}"></div>
                <div><label class="{{ $rotulo }}" for="cl">Nº do cliente no Gestor</label><input id="cl" name="gestor_cliente_id" type="number" min="1" required class="{{ $campo }}"></div>
                <div class="flex items-end"><button class="{{ $botao }}">Adicionar</button></div>
            </form>
        @else
            <p class="text-[12.5px] text-ink-dim">Só quem administra o Pedro cria ou altera apelidos.</p>
        @endif
    </div>
</x-app-layout>
