{{--
    Os dados da tarefa, à direita: cada um se muda ali mesmo, com um clique.

    Prioridade e responsável são decisões de triagem. Para quem não a tem, eles
    continuam à vista como texto, sem campo travado: campo travado é um convite
    recusado toda vez que se olha para ele.

    Espera: $tarefa, $usuarios, $sistemas, $podeTriar, $podePrazo, $agruparSistemas,
    $tempoNaEtapa, $entrouEm.
--}}
@php
    $lista = 'absolute inset-0 h-full w-full cursor-pointer opacity-0';

    // Barrinhas que sobem com a prioridade; cor só onde ela avisa alguma coisa.
    [$barras, $corDasBarras] = [
        'baixa' => [1, 'ink-mute'], 'media' => [2, 'brand'], 'alta' => [3, 'amber'], 'critica' => [3, 'crit'],
    ][$tarefa->prioridade] ?? [0, 'ink-mute'];
    $semPrioridade = $barras === 0;

    $examinador = $tarefa->status === 'em_revisao' && $tarefa->passaPelosPortoes() ? $tarefa->apontadoDestaPassagem() : null;
    $diasNaEtapa = preg_replace(['/^1d$/', '/^(\d+)d$/', '/^(\d+)h$/', '/^(\d+)m$/'], ['1 dia', '$1 dias', '$1 h', '$1 min'], $tempoNaEtapa);
@endphp

<x-propriedade rotulo="Responsável" :vazio="! $tarefa->responsavel" :editavel="$podeTriar">
    @if ($tarefa->responsavel)
        <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-brand text-[10px] font-bold text-on-brand" aria-hidden="true">{{ mb_strtoupper(mb_substr($tarefa->responsavel->name, 0, 1)) }}</span>
        <span class="truncate">{{ $tarefa->responsavel->name }}</span>
    @else
        {{ $podeTriar ? 'Escolher' : 'A definir' }}
    @endif
    @if ($podeTriar)
        <select id="responsavel_id-{{ $tarefa->id }}" name="responsavel_id" aria-label="Responsável" class="{{ $lista }}" @change="salvar('responsavel_id')">
            <option value="">Ninguém</option>
            @foreach ($usuarios as $usuario)
                <option value="{{ $usuario->id }}" @selected($tarefa->responsavel_id === $usuario->id)>{{ $usuario->name }}</option>
            @endforeach
        </select>
    @endif
</x-propriedade>

@if ($examinador)
    <x-propriedade rotulo="Quem revisa"><span class="truncate">{{ $examinador->name }}</span></x-propriedade>
@endif

<x-propriedade rotulo="Prioridade" :vazio="$semPrioridade" :editavel="$podeTriar">
    @if ($semPrioridade)
        {{ $podeTriar ? 'Definir' : 'A definir' }}
    @else
        <span class="flex h-3 items-end gap-0.5" aria-hidden="true">
            @foreach ([5, 8.5, 12] as $i => $altura)
                <span class="w-[3px] rounded-[1px]" style="height: {{ $altura }}px; background: {{ $i < $barras ? 'rgb(var(--'.$corDasBarras.'))' : 'var(--rule-strong)' }}"></span>
            @endforeach
        </span>
        {{ \App\Models\Tarefa::PRIORIDADES[$tarefa->prioridade] }}
    @endif
    @if ($podeTriar)
        <select id="prioridade-{{ $tarefa->id }}" name="prioridade" aria-label="Prioridade" class="{{ $lista }}" @change="salvar('prioridade')">
            @foreach (\App\Models\Tarefa::PRIORIDADES as $chave => $label)
                <option value="{{ $chave }}" @selected($tarefa->prioridade === $chave)>{{ $label }}</option>
            @endforeach
        </select>
    @endif
</x-propriedade>

<x-propriedade rotulo="Sistema" :vazio="! $tarefa->sistema" editavel>
    <span class="truncate">{{ $tarefa->sistema?->nome ?? 'Escolher' }}</span>
    <select id="sistema_id-{{ $tarefa->id }}" name="sistema_id" aria-label="Sistema" class="{{ $lista }}" @change="salvar('sistema_id')">
        <option value="">Nenhum</option>
        @foreach ($sistemas->groupBy('natureza') as $natureza => $doGrupo)
            @if ($agruparSistemas) <optgroup label="{{ \App\Models\Sistema::NATUREZAS[$natureza] ?? $natureza }}"> @endif
            @foreach ($doGrupo as $sistema)
                <option value="{{ $sistema->id }}" @selected($tarefa->sistema_id === $sistema->id)>{{ $sistema->nome }}</option>
            @endforeach
            @if ($agruparSistemas) </optgroup> @endif
        @endforeach
    </select>
</x-propriedade>

<x-propriedade rotulo="Tipo" editavel dica="Operacional fecha direto, sem passar pelos portões.">
    <span x-text="@js(\App\Models\Tarefa::TIPOS)[tipo]">{{ \App\Models\Tarefa::TIPOS[$tarefa->tipo] ?? $tarefa->tipo }}</span>
    <select id="tipo-{{ $tarefa->id }}" name="tipo" x-model="tipo" aria-label="Tipo" class="{{ $lista }}" @change="setTimeout(() => salvar('tipo'), 50)">
        @foreach (\App\Models\Tarefa::TIPOS as $chave => $label)
            <option value="{{ $chave }}" @selected($tarefa->tipo === $chave)>{{ $label }}</option>
        @endforeach
    </select>
</x-propriedade>

{{-- O relato do bug (#204): quem e quando são obrigatórios. Ao trocar o tipo para
     Bug, os dois campos aparecem e o navegador pede o que falta antes de gravar. --}}
<div x-show="tipo === 'bug'" @if ($tarefa->tipo !== 'bug') x-cloak @endif data-relato-bug>
    <x-propriedade rotulo="Quem" editavel dica="Cliente, aluno ou academia que foi afetado">
        <input type="text" id="defeito_quem-{{ $tarefa->id }}" name="defeito_quem" maxlength="255" aria-label="Quem foi afetado"
               :required="tipo === 'bug'" value="{{ $tarefa->defeito_quem }}" placeholder="Cliente ou aluno"
               @keydown.enter.prevent="$el.blur()" @change="salvar('defeito_quem')"
               class="h-[30px] w-full min-w-0 truncate !border-0 !bg-transparent p-0 text-[13px] font-medium focus:!ring-0">
    </x-propriedade>
    <x-propriedade rotulo="Quando" editavel>
        <input type="datetime-local" id="defeito_quando-{{ $tarefa->id }}" name="defeito_quando" aria-label="Quando aconteceu"
               :required="tipo === 'bug'" value="{{ $tarefa->defeito_quando?->format('Y-m-d\TH:i') }}"
               @keydown.enter.prevent="$el.blur()" @blur="if ($el.value !== $el.defaultValue) salvar('defeito_quando')"
               class="h-[30px] w-full min-w-0 !border-0 !bg-transparent p-0 text-[13px] font-medium text-ink focus:!ring-0">
    </x-propriedade>
</div>

{{-- O prazo é da triagem OU do responsável, que combina a própria entrega. --}}
@if ($podePrazo || $tarefa->prazo)
    <x-propriedade rotulo="Prazo" :vazio="! $tarefa->prazo" :editavel="$podePrazo" dica="Com prazo, a tarefa aparece na Agenda.">
        {{ $tarefa->prazo?->format('d/m/Y') ?? 'Definir data' }}
        @if ($podePrazo)
            {{-- Invisível até receber o foco; aí mostra a data sendo escrita. O
                 ano pela metade ("0002") já é data válida para o navegador, e por
                 isso só grava ao digitar quando ele está completo. --}}
            <input type="date" id="prazo-{{ $tarefa->id }}" name="prazo" aria-label="Prazo"
                   value="{{ $tarefa->prazo?->format('Y-m-d') }}"
                   @click="$el.showPicker?.()"
                   @change="if ($el.value > '2000') salvar('prazo')"
                   @blur="if ($el.value !== $el.defaultValue) salvar('prazo')"
                   @keydown.enter.prevent="$el.blur()"
                   class="absolute inset-0 h-full w-full cursor-pointer px-2 py-0 text-[13px] opacity-0 focus:opacity-100">
        @endif
    </x-propriedade>
@endif

{{-- O que se combinou com o cliente (T-715). Fica à vista mesmo vazio: é aqui que
     se registra a promessa feita depois de a tarefa aberta. --}}
@if ($tarefa->tipo !== 'bug')
    <x-propriedade rotulo="Quem pediu" editavel>
        <input type="text" id="pedido_por-{{ $tarefa->id }}" name="pedido_por" maxlength="255" aria-label="Quem pediu"
               value="{{ $tarefa->pedido_por }}" placeholder="Informar" title="{{ $tarefa->pedido_por }}"
               @keydown.enter.prevent="$el.blur()" @change="salvar('pedido_por')"
               class="h-[30px] w-full min-w-0 truncate !border-0 !bg-transparent p-0 text-[13px] font-medium focus:!ring-0">
    </x-propriedade>
@endif

<x-propriedade rotulo="Com o cliente" :vazio="! $tarefa->combinado_para" editavel dica="Prazo combinado com o cliente">
    {{ $tarefa->combinado_para?->format('d/m/Y') ?? ($tarefa->pedido_por ? 'Sem prazo' : 'Informar prazo') }}
    <input type="date" id="combinado_para-{{ $tarefa->id }}" name="combinado_para" aria-label="Prazo combinado com o cliente"
           value="{{ $tarefa->combinado_para?->format('Y-m-d') }}"
           @click="$el.showPicker?.()"
           @change="if ($el.value > '2000') salvar('combinado_para')"
           @blur="if ($el.value !== $el.defaultValue) salvar('combinado_para')"
           @keydown.enter.prevent="$el.blur()"
           class="absolute inset-0 h-full w-full cursor-pointer px-2 py-0 text-[13px] opacity-0 focus:opacity-100">
</x-propriedade>

{{-- O link da conversa do T3 (T-942): para os outros, a linha nem existe. --}}
@if (auth()->user()?->veConversasDoT3())
    <x-propriedade rotulo="Conversa T3" editavel dica="Só você vê. O link vira o botão Abrir conversa.">
        <input type="url" id="conversa_t3-{{ $tarefa->id }}" name="conversa_t3" maxlength="255" aria-label="Link da conversa no T3"
               value="{{ $tarefa->conversa_t3 }}" placeholder="Colar o link" autocomplete="off"
               @keydown.enter.prevent="$el.blur()" @change="salvar('conversa_t3')"
               class="h-[30px] w-full min-w-0 truncate !border-0 !bg-transparent p-0 text-[13px] font-medium focus:!ring-0">
    </x-propriedade>
@endif

<x-propriedade rotulo="Nesta etapa" dica="{{ \App\Models\Tarefa::rotuloDaEtapa($tarefa->status) }} desde {{ $entrouEm->format('d/m/Y H:i') }}">
    <span class="font-normal text-ink-dim">{{ $tempoNaEtapa === 'agora' ? 'Desde agora' : 'Há '.$diasNaEtapa }}</span>
</x-propriedade>

@unless ($podeTriar)
    <p class="mt-3 text-[11.5px] leading-[1.45] text-ink-faint">
        {{ $podePrazo ? 'Prioridade e responsável são definidos na triagem. O prazo é seu.' : 'Prioridade, responsável e prazo são definidos na triagem.' }}
    </p>
@endunless
