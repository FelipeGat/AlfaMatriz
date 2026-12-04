@php
    /**
     * O que falta para esta tarefa andar, no alto da coluna da direita: escolher
     * quem faz (na fila) ou dar o veredito (no staging e em produção).
     *
     * Nas outras etapas não há um gesto que valha para todo mundo, e o cartão
     * não aparece: cartão com frase e sem botão seria só mais uma linha.
     *
     * Travada ou arquivada, o teste não é o assunto, e o aviso no alto da tarefa
     * já está dizendo o que é.
     *
     * O veredito é registrado sem mover o card, pelos envios de
     * `_checklist-envios` (US-084). As frases nascem aqui, inteiras: quebradas no
     * meio do HTML, a busca por texto e o leitor de tela veriam duas metades. E
     * trocam de ambiente porque reprovar no staging atrasa a entrega, enquanto
     * reprovar em produção significa que o defeito está com o cliente agora.
     *
     * Espera: $tarefa e $usuarios.
     */
    $noPortao = $tarefa->passaPelosPortoes()
        && in_array($tarefa->status, \App\Models\Tarefa::PORTOES_DE_VEREDITO, true)
        && ! $tarefa->estaBloqueada();

    $semDono = $tarefa->status === 'aberta' && ! $tarefa->responsavel_id && ! $tarefa->estaArquivada()
        && (auth()->user()?->podeTriarTarefas() ?? false);

    $botao = 'relative flex h-8 flex-1 items-center justify-center rounded-control text-[12.5px] font-semibold transition';
@endphp

@if ($semDono)
    <div class="mb-4 rounded-lg border border-line bg-panel p-[13px]">
        <p class="text-[13.5px] font-semibold text-ink">Escolher quem faz</p>
        <p class="mt-[3px] text-[12px] leading-[1.45] text-ink-mute">A tarefa está na fila, sem responsável.</p>

        {{-- A lista do navegador por cima do botão, sem `name`: quem viaja é o
             campo Responsável logo abaixo, que recebe a escolha daqui. --}}
        <div class="{{ $botao }} mt-[11px] bg-brand text-on-brand hover:bg-brand-bright focus-within:ring-2 focus-within:ring-brand">
            Escolher responsável
            <select aria-label="Escolher responsável" class="absolute inset-0 h-full w-full cursor-pointer opacity-0"
                    @change="$root.elements['responsavel_id'].value = $el.value; salvar('responsavel_id')">
                <option value="">—</option>
                @foreach ($usuarios as $usuario)
                    <option value="{{ $usuario->id }}">{{ $usuario->name }}</option>
                @endforeach
            </select>
        </div>
    </div>
@elseif ($noPortao)
    @php
        $noAr = $tarefa->status === 'em_producao';
        $teste = $tarefa->testeDestaPassagem();
        $emQueVersao = $tarefa->versao_producao ? ' em '.$tarefa->versao_producao : '';

        // O apontado da passagem, e não o interlocutor que a conversa
        // reescreve — o mesmo nome que a faixa do card mostra.
        $examinador = $tarefa->apontadoDestaPassagem() ?? $tarefa->interlocutor;
        $podeValidar = $tarefa->motivoParaNaoValidar(auth()->user()) === null;
        $souEu = $examinador && $examinador->id === auth()->id();

        $esperando = $noAr
            ? 'No ar'.$emQueVersao.match (true) {
                $souEu => ', esperando a sua conferência',
                (bool) $examinador => ', aguardando a conferência de '.$examinador->name,
                default => ', aguardando alguém conferir',
            }
            : match (true) {
                $souEu => 'No staging, esperando o seu teste',
                (bool) $examinador => 'No staging, aguardando o teste de '.$examinador->name,
                default => 'Esperando alguém testar no staging',
            };

        $veredito = $noAr
            ? 'Produção '.($teste?->aprovado ? 'aprovada' : 'reprovada')
            : 'Staging '.($teste?->aprovado ? 'aprovado' : 'reprovado');

        // Reprovado usa a cor do RETORNO, porque é o que a reprovação produz:
        // a tarefa volta. Esperando, o cartão fica neutro.
        $tom = $teste === null ? null : ($teste->aprovado ? 'good' : 'retorno');
    @endphp

    <div x-data="{ reprovando: false }" class="mb-4 rounded-lg border bg-panel p-[13px] {{ $tom ? '' : 'border-line' }}"
         @if ($tom) style="border-color: var(--{{ $tom }}-line)" @endif>
        <p class="text-[13.5px] font-semibold" style="color: rgb(var(--{{ $tom ?? 'ink' }}))">
            {{ $teste ? $veredito : ($noAr ? 'Conferir em produção' : 'Testar no staging') }}
        </p>
        <p class="mt-[3px] text-[12px] leading-[1.45] text-ink-mute">
            {{ $teste
                ? 'por '.($teste->autor?->name ?? 'alguém').' em '.$teste->created_at->format('d/m/Y H:i')
                : $esperando }}
        </p>

        {{-- As notas por extenso: é aqui que quem faz vem LER o que falhou. --}}
        @if ($teste && ! $teste->aprovado && filled($teste->notas))
            <p class="mt-2 text-[12.5px] leading-[1.45] text-ink whitespace-pre-wrap break-words">{{ $teste->notas }}</p>
        @endif

        {{-- Só quem foi indicado vê os botões; os outros leem de quem é a vez. --}}
        @if ($podeValidar)
            <div class="mt-[11px] flex gap-2" x-show="! reprovando">
                <button type="button" @click="reprovando = true; $nextTick(() => $refs.notas.focus())"
                        class="{{ $botao }} border border-btn-line text-ink hover:bg-chip">Reprovar</button>
                {{-- Já aprovada, só resta mudar de ideia. --}}
                @unless ($teste?->aprovado)
                    <button type="submit" form="testar-aprovar-{{ $tarefa->id }}"
                            class="{{ $botao }} bg-brand text-on-brand hover:bg-brand-bright">Aprovar</button>
                @endunless
            </div>

            {{-- Reprovar exige dizer o quê (o motor recusa sem notas). --}}
            <div x-show="reprovando" x-cloak class="mt-[11px]">
                <label for="teste-notas-{{ $tarefa->id }}" class="mb-[5px] block text-[12px] font-medium text-ink-dim">O que reprovou?</label>
                <textarea id="teste-notas-{{ $tarefa->id }}" name="notas" form="testar-reprovar-{{ $tarefa->id }}" x-ref="notas"
                          rows="3" required placeholder="{{ $noAr ? 'O que falhou em produção…' : 'O que falhou no staging…' }}"
                          class="block w-full resize-y rounded-control border-line bg-input px-2.5 py-2 text-[12.5px] leading-[1.45] text-ink"></textarea>
                <div class="mt-2 flex gap-2">
                    <button type="button" @click="reprovando = false"
                            class="{{ $botao }} border border-btn-line text-ink-dim hover:text-ink">Voltar</button>
                    <button type="submit" form="testar-reprovar-{{ $tarefa->id }}"
                            class="{{ $botao }} border hover:bg-chip"
                            style="border-color: var(--retorno-line); color: rgb(var(--retorno))">Reprovar teste</button>
                </div>
            </div>
        @endif
    </div>
@endif
