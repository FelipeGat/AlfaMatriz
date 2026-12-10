@php
    /**
     * A tarefa aberta: o conteúdo à esquerda, os dados e o próximo passo à
     * direita (desenho aprovado pelo dono em 03/12/2026, a partir de Linear,
     * Jira, Trello, ClickUp e Asana).
     *
     * Não há modo de edição nem Salvar: cada dado se muda onde é lido, e o envio
     * leva só o que mudou (`@formdata`). Mandar a tarefa inteira a cada clique
     * gravaria por cima do que outra pessoa mudou enquanto ela estava aberta.
     *
     * Criar tarefa é outra tela, em `_form`.
     *
     * Espera: $tarefa, $sistemas e $usuarios.
     */
    $usuario = auth()->user();
    $podeTriar = $usuario?->podeTriarTarefas() ?? false;
    $podePrazo = $tarefa->prazoPodeSerDefinidoPor($usuario);

    // O `optgroup` só entra quando há as duas famílias: rótulo de grupo sobre um
    // grupo só é moldura.
    $agruparSistemas = $sistemas->pluck('natureza')->unique()->count() > 1;

    $entrouEm = $tarefa->eventos->firstWhere('saiu_em', null)?->entrou_em ?? $tarefa->created_at;
    $tempoNaEtapa = \App\Models\Tarefa::duracaoCurta((int) $entrouEm->diffInSeconds(now()));

    // Quem não é da conversa só encontraria a recusa do chat: para essa pessoa o
    // botão não aparece.
    $chat = app(\App\Services\ChatDaTarefa::class);
    $podeVerAConversa = $chat->podeVer($tarefa, $usuario);
    // A triagem lê qualquer conversa, mas "novas" só diz algo a quem é dela.
    $novasNoChat = $chat->participa($tarefa, $usuario) ? $chat->novas($tarefa, $usuario) : 0;

    // O que o menu ⋯ oferece. Marcar duplicada é cancelar: vale para quem pode
    // mover esta tarefa. Arquivar é da triagem. Os dois, só em curso.
    $emCurso = ! in_array($tarefa->status, \App\Models\Tarefa::STATUS_TERMINAIS, true);
    $podeMarcarDuplicada = $emCurso && $tarefa->motivoParaNaoMover($usuario) === null;
    $podeArquivar = $emCurso && $podeTriar && ! $tarefa->estaArquivada();

    $podeSubtarefa = $tarefa->podeReceberSubtarefa();
    $acrescentar = 'inline-flex h-7 items-center gap-1.5 rounded-control bg-chip px-2.5 text-[12.5px] font-medium text-ink-dim cursor-pointer transition hover:text-ink';
@endphp

<form method="POST" data-parcial data-detalhe
      action="{{ route('tarefas.update', $tarefa) }}"
      class="flex flex-col"
      {{-- `bloqueada` é estado de tela porque travar e destravar acontecem com a
           tarefa aberta: quem o atualiza é o `aplicar` do quadro. --}}
      x-data="{
          confirmandoExclusao: false,
          {{-- Volta a false só na recusa: no sucesso o modal inteiro é trocado. --}}
          excluindo: false,
          menu: false,
          {{-- O painel que o menu ⋯ abriu: 'bloquear', 'duplicada' ou 'arquivar'. --}}
          acao: '',
          {{-- O campo de item novo do checklist. --}}
          listando: false,
          {{-- O texto em edição: 'titulo', 'resumo' ou nenhum. --}}
          campo: '',
          {{-- Os campos que o próximo envio leva. --}}
          mudou: [],
          bloqueada: {{ $tarefa->estaBloqueada() ? 'true' : 'false' }},
          tipo: @js($tarefa->tipo),
          aoClicarNoTexto(campo) {
              if (! String(getSelection())) this.editar(campo)
          },
          editar(campo) {
              this.campo = campo
              this.$nextTick(() => {
                  const el = this.$root.elements[campo]
                  this.ajustar(el)
                  el.focus()
                  el.setSelectionRange(el.value.length, el.value.length)
              })
          },
          ajustar(el) {
              el.style.height = 'auto'
              el.style.height = (el.scrollHeight + 2) + 'px'
          },
          desistir(el) {
              el.value = el.defaultValue
              this.campo = ''
          },
          gravarTexto(el) {
              if (! el.isConnected || this.mudou.includes(el.name)) return
              if (el.name === 'titulo' && ! el.value.trim()) el.value = el.defaultValue
              if (el.value === el.defaultValue) {
                  if (this.campo === el.name) this.campo = ''
                  return
              }
              this.salvar(el.name)
          },
          salvar(nome) {
              if (! this.mudou.includes(nome)) this.mudou.push(nome)
              this.$root.requestSubmit()
          },
          {{-- Deu certo, esta tela já foi trocada pela nova. Chegar aqui é recusa:
               as listas voltam ao que está gravado, e o texto escrito fica. --}}
          terminou() {
              if (! this.$root.isConnected) return
              this.mudou.forEach((nome) => {
                  const el = this.$root.elements[nome]
                  if (el.tagName === 'SELECT') [...el.options].forEach((o) => o.selected = o.defaultSelected)
                  if (el.tagName === 'TEXTAREA') this.campo = nome
              })
              this.tipo = this.$root.elements['tipo'].value
              this.mudou = []
          },
          abrirAcao(nome) {
              this.menu = false
              // Escolher de novo fecha: é a saída de quem abriu sem querer.
              this.acao = this.acao === nome ? '' : nome
              this.$nextTick(() => {
                  this.$root.closest('.overflow-y-auto').scrollTop = 0
                  this.$root.querySelector('[data-acao=' + nome + ']')?.querySelector('input, select, textarea')?.focus()
              })
          },
      }"
      @formdata="[...$event.formData.keys()].forEach((nome) => {
          if (! ['_token', '_method', 'no_lugar', ...mudou].includes(nome)) $event.formData.delete(nome)
      })"
      @envio-terminou="terminou()"
      @exclusao-terminou.window="if ($event.detail === {{ $tarefa->id }}) excluindo = false">
    @csrf
    @method('PUT')
    <input type="hidden" name="no_lugar" value="1">

    @include('tarefas._cabecalho-da-tarefa')

    {{-- No celular a ordem é a da leitura: o que é, os dados, o resto. No
         computador os dados vão para a direita e ocupam as duas linhas. --}}
    <div class="grid lg:grid-cols-[minmax(0,1fr)_292px] lg:grid-rows-[auto_1fr]">
        <div class="flex min-w-0 flex-col gap-4 px-4 pt-5 sm:px-6 lg:pr-7">
            {{-- Travar exige o motivo, então o menu abre o campo em vez de enviar.
                 O `required` acompanha o estado porque o Destravar usa este mesmo
                 envio, e campo obrigatório escondido barraria o clique. --}}
            <div x-show="acao === 'bloquear' && ! bloqueada" x-cloak data-acao="bloquear" class="flex items-end gap-2">
                <div class="min-w-0 flex-1">
                    <label for="bloqueio-{{ $tarefa->id }}" class="mb-[5px] block text-[12px] font-medium text-ink-dim">
                        O que está travando?
                    </label>
                    <textarea id="bloqueio-{{ $tarefa->id }}" name="motivo" form="bloquear-tarefa-{{ $tarefa->id }}"
                              rows="2" :required="! bloqueada" placeholder="Esperando quem, o quê…"
                              class="block w-full resize-y rounded-control border-line bg-input px-2.5 py-2 text-[12.5px] leading-[1.45] text-ink"></textarea>
                </div>
                <button type="submit" form="bloquear-tarefa-{{ $tarefa->id }}"
                        class="h-[34px] shrink-0 rounded-control border px-3 text-[12.5px] font-semibold transition hover:bg-chip"
                        style="border-color: var(--warn-line); color: rgb(var(--warn))">
                    Bloquear tarefa
                </button>
            </div>

            @include('tarefas._arquivo', ['tarefa' => $tarefa])

            {{-- Por que a tarefa está parada, antes do resto. `contents` para o
                 invólucro vazio não contar como filho do flex. --}}
            <div class="contents" data-pedaco="avisos-{{ $tarefa->id }}">
                @include('tarefas._avisos-da-tarefa', ['tarefa' => $tarefa])
            </div>

            @include('tarefas._duplicidade', ['tarefa' => $tarefa])
            @include('tarefas._descricao', ['tarefa' => $tarefa])
            @include('tarefas._parecidas', ['tarefa' => $tarefa])
        </div>

        <aside class="mt-5 border-y border-rule bg-canvas px-4 py-[18px] sm:px-6 lg:col-start-2 lg:row-span-2 lg:row-start-1 lg:mt-0 lg:border-y-0 lg:border-l lg:px-[18px]">
            <div class="contents" data-pedaco="passo-{{ $tarefa->id }}">
                @include('tarefas._proximo-passo', ['tarefa' => $tarefa])
            </div>

            @include('tarefas._propriedades')
        </aside>

        <div class="flex min-w-0 flex-col gap-6 px-4 pb-6 pt-[18px] sm:px-6 lg:pr-7">
            {{-- O que ainda não existe não ocupa a tela: entra por aqui, e a seção
                 de cada um aparece quando tem o que mostrar. --}}
            <div class="flex flex-wrap gap-2">
                <button type="button" class="{{ $acrescentar }}"
                        @click="listando = true; $nextTick(() => document.getElementById('novo-item-campo-{{ $tarefa->id }}').focus())">
                    <span class="h-3.5 w-3.5"><x-nav-icon name="check-circle" :peso="1.7" /></span> Checklist
                </button>

                <label for="anexo-campo-{{ $tarefa->id }}" class="{{ $acrescentar }}"
                       title="Imagem, PDF, log ou planilha. Print cola com Ctrl+V, com a tarefa aberta.">
                    <span class="h-3.5 w-3.5"><x-nav-icon name="paperclip" :peso="1.7" /></span> Anexo
                </label>

                @if ($podeSubtarefa)
                    <button type="button" class="{{ $acrescentar }}" title="Nova subtarefa"
                            @click="$dispatch('nova-subtarefa', {{ $tarefa->id }})">
                        <span class="h-3.5 w-3.5"><x-nav-icon name="subtarefa" :peso="1.7" /></span> Subtarefa
                    </button>
                @endif
            </div>

            @include('tarefas._entrega', ['tarefa' => $tarefa])

            <div class="contents" data-pedaco="checklist-{{ $tarefa->id }}">
                @include('tarefas._checklist', ['tarefa' => $tarefa])
            </div>

            @include('tarefas._subtarefas', ['tarefa' => $tarefa])
            @include('tarefas._codigo', ['tarefa' => $tarefa])
            @include('tarefas._anexos', ['tarefa' => $tarefa])

            <div class="contents" data-pedaco="historico-{{ $tarefa->id }}">
                @include('tarefas._historico-da-tarefa', ['tarefa' => $tarefa])
            </div>
        </div>
    </div>
</form>
