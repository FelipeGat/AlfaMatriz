<x-app-layout>
    <x-slot name="titulo">Histórico de tarefas</x-slot>
    <x-slot name="contexto">
        {{ $tarefas->total() < $totalNoHistorico
            ? $tarefas->total().' de '.$totalNoHistorico.' tarefas no histórico'
            : $tarefas->total().' tarefas no histórico' }}
    </x-slot>

    <div class="flex flex-col gap-4">
        @include('tarefas._abas', ['ativa' => 'historico'])

        {{-- Aqui o recorte ganha um campo a mais que o quadro: concluída e
             cancelada são as duas únicas linhas possíveis, e separar uma da
             outra é a primeira pergunta de quem audita. --}}
        @include('tarefas._filtros', [
            'filtros' => $filtros,
            'sistemas' => $sistemas,
            'usuarios' => $usuarios,
            'comDesfecho' => true,
        ])

    {{--
        O quadro é só o trabalho em curso: tarefa encerrada sai de lá e passa a
        viver aqui (AC-082, AC-096). Esta tela é o caminho de auditoria — a
        listagem inteira, sem nenhum recorte por período (AC-097) — e também a
        porta de volta: reabrir uma concluída só era possível pelo menu do card
        no quadro, e sem a coluna Concluída esse caminho deixaria de existir
        (AC-131).
    --}}
    <x-tabela titulo="Histórico completo" :sub="$filtros['data'] === '' ? 'sem recorte de período' : \App\Support\FiltroDeData::rotulo($filtros)" min="1040px">
        <thead>
            <tr class="bg-head border-b border-line font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint">
                <th class="px-4 py-2.5 font-semibold">Tarefa</th>
                <th class="px-4 py-2.5 font-semibold">Sistema</th>
                <th class="px-4 py-2.5 font-semibold">Responsável</th>
                <th class="px-4 py-2.5 font-semibold">Prioridade</th>
                <th class="px-4 py-2.5 font-semibold">Desfecho / versão</th>
                <th class="px-4 py-2.5 font-semibold text-right">Ciclo</th>
                <th class="px-4 py-2.5 font-semibold">Encerrada em</th>
                <th class="px-4 py-2.5 font-semibold text-right">Ação</th>
            </tr>
        </thead>

        <tbody>
            @forelse ($tarefas as $tarefa)
                {{-- A linha inteira é a porta do histórico completo (AC-293):
                     quem audita clica na TAREFA, não num alvo pequeno dentro
                     dela. Os controles que já agem por conta própria — o
                     Reabrir — seguram o clique com `@click.stop` (AC-294). --}}
                <tr x-data @click="$dispatch('open-modal', 'historico-tarefa-{{ $tarefa->id }}')"
                    class="border-b border-rule hover:bg-chip transition cursor-pointer">
                    {{-- Título e resumo na mesma célula, como no card: quem
                         audita precisa saber o QUE era a tarefa, não só o nome. --}}
                    <td class="px-4 py-3">
                        {{-- Número e selo de operacional acompanham o título
                             como no card. O número, porque tarefa encerrada é
                             justamente a que se cita por ele — em release note e
                             em conversa de suporte —, e é aqui que se procura o
                             que já saiu do quadro. O selo, porque sem ele uma
                             tarefa encerrada sem nenhum relatório de teste
                             pareceria falha de processo, e não o processo
                             dela. --}}
                        <p class="text-[13.5px] text-ink">
                            <span class="font-mono text-[11.5px] font-semibold text-ink-dim">{{ $tarefa->codigo() }}</span>
                            {{ $tarefa->titulo }}
                            @if ($tarefa->tipo === 'operacional')
                                <x-badge class="ml-1 align-middle">Operacional</x-badge>
                            @endif
                        </p>
                        {{-- Duas linhas, como as tarjas do card: o resumo vai
                             a 500 caracteres, e sem corte uma tarefa de resumo
                             longo faria a linha da tabela ter três vezes a
                             altura da vizinha — numa tela que existe para
                             varrer o histórico de cima a baixo. O `title`
                             entrega o resto sem custar altura, e o texto
                             inteiro está a um clique, no modal que esta linha
                             abre. --}}
                        @if (filled($tarefa->resumo))
                            <p class="mt-0.5 text-[12px] leading-snug text-ink-mute line-clamp-2"
                               title="{{ $tarefa->resumo }}">{{ $tarefa->resumo }}</p>
                        @endif

                        @php
                            // O rótulo anuncia o que há para ler — conversa,
                            // anexo ou os dois. Era um botão com modal próprio;
                            // agora é só o anúncio: a linha inteira abre o
                            // histórico completo, e um segundo alvo clicável
                            // dentro dela disputaria o mesmo gesto.
                            $totalComentarios = $tarefa->comentarios->count();
                            $totalAnexos = $tarefa->anexos->count();

                            $oQueHa = collect([
                                $totalComentarios > 0
                                    ? $totalComentarios.' '.($totalComentarios === 1 ? 'comentário' : 'comentários')
                                    : null,
                                $totalAnexos > 0
                                    ? $totalAnexos.' '.($totalAnexos === 1 ? 'anexo' : 'anexos')
                                    : null,
                            ])->filter();
                        @endphp

                        @if ($oQueHa->isNotEmpty())
                            <p class="mt-1 font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint">
                                {{ $oQueHa->implode(' · ') }}
                            </p>
                        @endif
                    </td>
                    <td class="px-4 py-3 font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint">
                        {{ $tarefa->sistema?->nome ?? 'Sem sistema' }}
                    </td>
                    <td class="px-4 py-3 text-[13px] text-ink-dim">{{ $tarefa->responsavel?->name ?? 'Sem responsável' }}</td>
                    <td class="px-4 py-3">
                        {{-- Mesma escala de tons do card, agora de uma fonte só
                             (AC-126): copiada, ela já divergiu uma vez. --}}
                        <x-badge :tom="\App\Models\Tarefa::TOM_DA_PRIORIDADE[$tarefa->prioridade] ?? 'neutro'">
                            {{ \App\Models\Tarefa::PRIORIDADES[$tarefa->prioridade] ?? $tarefa->prioridade }}
                        </x-badge>
                    </td>
                    <td class="px-4 py-3">
                        <x-badge :tom="$tarefa->status === 'concluida' ? 'bom' : 'critico'">
                            {{ \App\Models\Tarefa::STATUS[$tarefa->status] ?? $tarefa->status }}
                        </x-badge>

                        {{-- A versão é o que liga a tarefa à tag que subiu, e é
                             ela que responde "desde quando o cliente tem isso"
                             — a pergunta que chega pelo suporte e que sem ela
                             só se responde procurando no histórico do git. --}}
                        @if (filled($tarefa->versao_producao))
                            <p class="mt-1 font-mono text-[11.5px] text-ink-mute">{{ $tarefa->versao_producao }}</p>
                        @endif
                    </td>
                    {{-- O número que justifica cronometrar cada etapa: quanto a
                         tarefa levou da criação até encerrar (AC-133). --}}
                    <td class="px-4 py-3 text-right font-sans tabular text-[13px] text-ink-dim whitespace-nowrap"
                        title="Da criação em {{ $tarefa->created_at->format('d/m/Y H:i') }} até o encerramento">
                        {{ ($ciclo = $tarefa->duracaoDoCiclo()) === null ? '—' : \App\Models\Tarefa::duracaoCurta($ciclo) }}
                    </td>
                    <td class="px-4 py-3 font-sans tabular text-[13px] text-ink-dim whitespace-nowrap">
                        {{-- A mesma data do filtro "Encerradas": com o
                             `updated_at`, editar depois mudava o dia. --}}
                        {{ $tarefa->encerradaEm()?->format('d/m/Y') }}
                        <span class="text-ink-faint">{{ $tarefa->encerradaEm()?->format('H:i') }}</span>
                    </td>
                    <td class="px-4 py-3 text-right whitespace-nowrap">
                        {{--
                            As duas terminais voltam, e cada uma para o lugar
                            que faz sentido: a concluída volta para a bancada
                            — passando pelo pedido de motivo, porque reabrir é
                            reprovar o que está em produção, e quem recebe o
                            card não é necessariamente quem clicou aqui; a
                            cancelada volta para a FILA, sem dono, porque
                            desistir dela foi uma decisão e retomá-la é uma nova
                            — provavelmente com outra pessoa e outra prioridade.

                            Cancelada era terminal de verdade, e a única saída
                            era recadastrar a tarefa do zero: um clique de
                            engano custava o histórico inteiro e o cronômetro
                            junto, que é exatamente o que este quadro existe
                            para guardar.
                        --}}
                        @php
                            // Reabrir é mover: quem não pode mover a tarefa
                            // também não a tira do histórico (AC-205).
                            $podeReabrir = ! $tarefa->motivoParaNaoMover(auth()->user())
                                && in_array($tarefa->status, \App\Models\Tarefa::STATUS_TERMINAIS, true);
                        @endphp

                        @if ($podeReabrir && $tarefa->status === 'concluida')
                            {{-- O clique não envia: abre o pedido de motivo. O
                                 submit direto era como o card chegava à bancada
                                 sem ninguém saber por que voltou. --}}
                            <button type="button"
                                    @click.stop="$dispatch('open-modal', 'reabrir-tarefa-{{ $tarefa->id }}')"
                                    title="Volta para {{ \App\Models\Tarefa::STATUS['em_desenvolvimento'] }}"
                                    class="h-[28px] px-2.5 rounded-control border border-btn-line
                                           font-medium text-[12px] text-ink-dim hover:text-brand hover:border-brand transition">
                                Reabrir
                            </button>
                        @elseif ($podeReabrir)
                            <form method="POST" action="{{ route('tarefas.mover', $tarefa) }}" @click.stop>
                                @csrf
                                <input type="hidden" name="status" value="aberta">
                                <input type="hidden" name="de_status" value="cancelada">
                                <button type="submit"
                                        title="Volta para {{ \App\Models\Tarefa::STATUS['aberta'] }}"
                                        class="h-[28px] px-2.5 rounded-control border border-btn-line
                                               font-medium text-[12px] text-ink-dim hover:text-brand hover:border-brand transition">
                                    Reabrir
                                </button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    {{-- Histórico vazio e busca sem resultado são duas coisas
                         diferentes: a primeira não tem o que fazer, a segunda
                         se resolve mudando o recorte. --}}
                    <td colspan="8" class="px-4 py-8 text-center text-[13px] text-ink-mute">
                        {{ $totalNoHistorico > 0
                            ? 'Nenhuma tarefa encontrada com esse recorte.'
                            : 'Nenhuma tarefa concluída ou cancelada ainda.' }}
                    </td>
                </tr>
            @endforelse
        </tbody>

        <x-slot name="rodape">
            <span>{{ $tarefas->count() }} de {{ $tarefas->total() }} tarefas no histórico</span>
            @if ($tarefas->hasPages())
                <span>· página {{ $tarefas->currentPage() }} de {{ $tarefas->lastPage() }}</span>
            @endif
            {{ $tarefas->links() }}
        </x-slot>
    </x-tabela>
    </div>

    {{-- O histórico completo de cada linha (US-082): linha do tempo, relatórios
         de teste, checklist, anexos e conversa — tudo somente leitura, no
         mesmo modal. Ele existe para TODA linha, e não só para quem tem
         comentário ou anexo como antes: a linha do tempo sempre existe, e é
         justamente a tarefa "vazia" que só ela explica. As demais seções só
         aparecem quando têm o que dizer (AC-300) — seção vazia é peso sem
         leitura. --}}
    @foreach ($tarefas as $tarefa)
        <x-modal name="historico-tarefa-{{ $tarefa->id }}" maxWidth="lg">
            <div class="px-6 pt-6 pb-4 flex flex-col gap-5">
                <div>
                    <h3 class="font-display font-semibold text-ink text-lg">
                        <span class="font-mono text-[12px] font-semibold text-ink-dim">{{ $tarefa->codigo() }}</span>
                        {{ $tarefa->titulo }}
                    </h3>
                    @if (filled($tarefa->resumo))
                        <p class="mt-0.5 text-[12.5px] leading-snug text-ink-mute">{{ $tarefa->resumo }}</p>
                    @endif
                </div>

                @include('tarefas._linha-do-tempo', ['tarefa' => $tarefa])

                {{-- As entregas para a revisão (#210), todas: no histórico
                     a tarefa já saiu dos portões, e o que interessa é o
                     registro inteiro — o que foi entregue a cada subida. --}}
                @if ($tarefa->entregas->isNotEmpty())
                    <div>
                        <div class="flex items-center gap-2 mb-2.5">
                            <h4 class="flex-1 font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint">Entregas para a revisão</h4>
                        </div>
                        <ul class="flex flex-col gap-2.5">
                            @foreach ($tarefa->entregas as $entrega)
                                <li>
                                    <p class="flex items-center gap-2">
                                        <span class="font-mono text-[11.5px] font-semibold text-ink-dim">{{ $entrega->numero }}ª</span>
                                        @if ($entrega->autor)
                                            <span class="text-[11.5px] text-ink-mute">por {{ $entrega->autor->name }}</span>
                                        @endif
                                        <span class="font-sans tabular text-[11.5px] text-ink-faint">{{ $entrega->created_at->format('d/m/Y H:i') }}</span>
                                    </p>
                                    @include('tarefas._entrega-campos', ['entrega' => $entrega])
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($tarefa->relatoriosTeste->isNotEmpty())
                    <div>
                        <div class="flex items-center gap-2 mb-2.5">
                            <h4 class="flex-1 font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint">Relatórios de teste</h4>
                        </div>
                        <ul class="flex flex-col gap-2">
                            @foreach ($tarefa->relatoriosTeste->sortBy('created_at') as $relatorio)
                                <li>
                                    <p class="flex items-center gap-2">
                                        <x-badge :tom="$relatorio->aprovado ? 'bom' : 'critico'">
                                            {{ $relatorio->aprovado ? 'Aprovado' : 'Reprovado' }}
                                        </x-badge>
                                        {{-- Quem testou é a assinatura do veredito (AC-304).
                                             Relatório antigo não tem autor — e não inventa um. --}}
                                        @if ($relatorio->autor)
                                            <span class="text-[11.5px] text-ink-mute">por {{ $relatorio->autor->name }}</span>
                                        @endif
                                        <span class="font-sans tabular text-[11.5px] text-ink-faint">{{ $relatorio->created_at->format('d/m/Y H:i') }}</span>
                                    </p>
                                    @if (filled($relatorio->notas))
                                        <p class="mt-0.5 text-[12px] leading-snug text-ink-mute">{{ $relatorio->notas }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- Listagem própria, e não a `_checklist`: aquela é o modo de
                     edição e vive presa ao Alpine do quadro. Aqui o checklist
                     é registro — o que ficou feito e o que não ficou. --}}
                @if ($tarefa->itens->isNotEmpty())
                    @php $progresso = $tarefa->progressoDoChecklist(); @endphp
                    <div>
                        <div class="flex items-center gap-2 mb-2.5">
                            <h4 class="font-mono text-[11.5px] caixa-frase tracking-caps text-ink-faint">Checklist</h4>
                            <span class="font-sans tabular text-[10.5px] text-ink-mute">
                                {{ $progresso['feitos'] }}/{{ $progresso['total'] }}
                            </span>
                        </div>
                        <ul class="flex flex-col gap-1.5">
                            @foreach ($tarefa->itens->sortBy('ordem') as $item)
                                <li class="flex items-start gap-2 text-[12.5px]">
                                    <span class="mt-[5px] h-[7px] w-[7px] rounded-full shrink-0"
                                          style="background: rgb(var(--{{ $item->feito ? 'good' : 'line' }}))"></span>
                                    <span class="{{ $item->feito ? 'text-ink-faint line-through' : 'text-ink' }}">{{ $item->texto }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($tarefa->anexos->isNotEmpty())
                    @include('tarefas._anexos', ['tarefa' => $tarefa, 'somenteLeitura' => true])
                @endif

                @if ($tarefa->comentarios->isNotEmpty())
                    @include('tarefas._comentarios', ['tarefa' => $tarefa, 'somenteLeitura' => true])
                @endif
            </div>
            <div class="px-6 pb-6 flex justify-end">
                <x-secondary-button x-on:click="$dispatch('close')">Fechar</x-secondary-button>
            </div>
        </x-modal>

        {{-- O pedido de motivo da reabertura. É a mesma regra dos portões
             (`ehRetornoParaBancada`): a volta carimba de onde veio e por quê,
             e o texto pedido aqui vira a tarja do card na bancada. Modal, e
             não painel no card, porque no histórico não há card — só a linha
             da tabela. --}}
        @if ($tarefa->status === 'concluida' && ! $tarefa->motivoParaNaoMover(auth()->user()))
            <x-modal name="reabrir-tarefa-{{ $tarefa->id }}" maxWidth="md" focusable>
                <form method="POST" action="{{ route('tarefas.mover', $tarefa) }}"
                      x-data="{ motivo: '', enviando: false }" @submit="enviando = true"
                      class="px-6 pt-6 pb-6 flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="status" value="em_desenvolvimento">
                    <input type="hidden" name="de_status" value="concluida">

                    <div>
                        <h3 class="font-display font-semibold text-ink text-lg">
                            Reabrindo
                            <span class="font-mono text-[12px] font-semibold text-ink-dim">{{ $tarefa->codigo() }}</span>
                            {{ $tarefa->titulo }}
                        </h3>
                        {{-- Por que o texto está sendo pedido — sem a causa, a
                             pessoa escreve qualquer coisa para passar, como no
                             painel de motivo do quadro. --}}
                        <p class="mt-1 text-[12.5px] leading-snug text-ink-mute">
                            {{ $tarefa->passaPelosPortoes()
                                ? 'O código desta tarefa está em produção. Diga o que apareceu — é o que quem recebe o card lê antes de mexer, e a tarefa refaz revisão e staging antes de subir de novo.'
                                : 'Diga por que ela está voltando — sem isso, o card chega em Em andamento sem ninguém saber o que reabriu.' }}
                        </p>
                    </div>

                    <textarea name="motivo" rows="3" x-model="motivo"
                              placeholder="{{ $tarefa->passaPelosPortoes() ? 'O que apareceu em produção…' : 'Por que está voltando…' }}"
                              class="block w-full px-[9px] py-[7px] rounded-[5px] bg-input text-ink
                                     text-[12px] leading-[1.45] resize-y focus:ring-0"
                              style="border: 1px solid rgb(var(--warn) / 0.4)"></textarea>

                    <div class="flex items-center gap-2">
                        <p class="flex-1 font-mono text-[10.5px] caixa-frase tracking-caps"
                           :style="motivo.trim() ? 'color: rgb(var(--ink-faint))' : 'color: rgb(var(--warn))'">
                            Obrigatório</p>
                        <x-secondary-button type="button" x-on:click="$dispatch('close')">Cancelar</x-secondary-button>
                        <button type="submit" :disabled="! motivo.trim() || enviando"
                                class="h-[30px] px-2.5 rounded-[5px] text-[12px] font-semibold whitespace-nowrap
                                       transition disabled:cursor-not-allowed"
                                :style="(! motivo.trim() || enviando)
                                    ? 'background: rgb(var(--line)); color: rgb(var(--ink-faint))'
                                    : 'background: rgb(var(--warn)); color: rgb(var(--on-brand))'"
                                x-text="enviando ? 'Enviando…' : 'Reabrir tarefa'"></button>
                    </div>
                </form>
            </x-modal>
        @endif
    @endforeach
</x-app-layout>
