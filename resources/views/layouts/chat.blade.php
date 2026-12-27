{{--
    O chat do canto (T-715). Fixo no canto inferior direito de qualquer tela e só
    minimiza: fechado é um botão "Chat" com o total de novas; aberto mostra a
    lista de conversas (uma por tarefa) e, dentro de uma, as mensagens.

    Irmão do shell, como o painel do sino: dentro do <aside> o `overflow` e o
    `transform` cortariam um painel fixo. Fica abaixo do sino (z-50) para o
    painel de notificações nunca ser coberto, e acima do conteúdo.

    A janela flutua sobre a tela sem véu atrás, então se separa pelo cabeçalho na
    cor da marca, pela borda e pela sombra: só com a linha fina, o branco dela se
    confundia com o dos painéis de baixo.

    No celular sobe acima da barra de abas (84px + entalhe), como o sino.
--}}
<div x-data="chatDoCanto" data-chat
     @keydown.escape.window="aberto && ! atualId && alternar()"
     @abrir-chat.window="abrirDe($event.detail)"
     class="fixed right-3 z-[45] bottom-3 max-md:bottom-[calc(84px+env(safe-area-inset-bottom))] flex flex-col items-end gap-2">

    <div x-show="aberto" x-cloak
         x-transition:enter="transition ease-out duration-150"
         x-transition:enter-start="opacity-0 translate-y-1"
         class="w-[360px] max-w-[calc(100vw-24px)] h-[520px] max-h-[calc(100vh-120px)] rounded-panel border border-brand bg-panel shadow-xl overflow-hidden flex flex-col">

        {{-- Lista de conversas --}}
        <template x-if="! atualId">
            <div class="flex flex-col min-h-0 h-full">
                <header class="h-[38px] shrink-0 flex items-center gap-2 px-4 bg-brand text-on-brand">
                    <h2 class="font-display text-[13.5px] font-semibold text-on-brand">Conversas das tarefas</h2>
                    <div class="ml-auto flex items-center gap-1">
                        <button type="button" @click="alternarSomDoSino()"
                                class="h-6 w-6 rounded-badge text-on-brand hover:opacity-70 transition flex items-center justify-center"
                                :title="sinoSom ? 'Desligar o som dos avisos' : 'Ligar o som dos avisos'"
                                :aria-label="sinoSom ? 'Desligar o som dos avisos' : 'Ligar o som dos avisos'"
                                :aria-pressed="sinoSom ? 'true' : 'false'">
                            <span x-show="sinoSom" class="h-3.5 w-3.5"><x-nav-icon name="speaker-wave" :peso="1.7" /></span>
                            <span x-show="! sinoSom" x-cloak class="h-3.5 w-3.5"><x-nav-icon name="speaker-x-mark" :peso="1.7" /></span>
                        </button>
                        <button type="button" @click="alternar()" aria-label="Minimizar o chat" title="Minimizar"
                                class="h-6 w-6 rounded-badge text-on-brand hover:opacity-70 transition flex items-center justify-center text-[16px] leading-none">–</button>
                    </div>
                </header>

                <div x-show="conversas.length > 0" class="shrink-0 flex items-center gap-1 border-b border-line px-3 py-1.5 text-[12px] font-medium">
                    <button type="button" @click="soNaoLidas = false" :aria-pressed="! soNaoLidas"
                            class="h-[26px] rounded-control px-2 transition" :class="soNaoLidas ? 'text-ink-mute hover:text-ink' : 'bg-chip text-ink'">Todas</button>
                    <button type="button" @click="soNaoLidas = true" :aria-pressed="soNaoLidas"
                            class="h-[26px] rounded-control px-2 transition" :class="soNaoLidas ? 'bg-chip text-ink' : 'text-ink-mute hover:text-ink'"
                            x-text="'Não lidas' + (naoLidas.length ? ' ' + naoLidas.length : '')"></button>
                    <button type="button" x-show="naoLidas.length" @click="marcarLidas()"
                            class="ml-auto h-[26px] text-brand-text transition hover:underline">Marcar todas como lidas</button>
                </div>

                <div class="flex-1 overflow-y-auto">
                    <p x-show="conversas.length && ! listadas.length" class="px-4 py-6 text-[12.5px] text-ink-faint">Você leu todas as conversas.</p>
                    <p x-show="conversas.length === 0" class="px-4 py-6 text-[12.5px] text-ink-faint">
                        Nenhuma conversa ainda. Quando alguém escrever numa tarefa sua, ela aparece aqui.
                    </p>
                    <template x-for="(c, i) in listadas" :key="c.tarefa_id">
                        <div>
                        <p x-show="c.encerrada && (i === 0 || ! listadas[i - 1]?.encerrada)"
                           class="px-4 pt-3 pb-1 font-mono text-[11px] caixa-frase tracking-caps text-ink-faint">Encerradas</p>
                        <button type="button" data-conversa @click="abrir(c.tarefa_id)"
                                class="w-full text-left px-4 py-2.5 border-b border-line hover:bg-panel-raised transition flex flex-col gap-0.5">
                            <span class="flex items-center gap-2">
                                <span class="font-mono text-[11px] caixa-frase tracking-caps text-ink-mute" x-text="'T-' + c.tarefa_id"></span>
                                <span x-show="c.pergunta_para_voce"
                                      class="font-mono text-[10.5px] caixa-frase tracking-caps rounded-badge px-1.5 py-px bg-pergunta-tint text-pergunta border border-pergunta-line">pergunta</span>
                                <span x-show="c.novas > 0" x-text="c.novas"
                                      class="ml-auto min-w-[18px] h-[18px] px-1 rounded-full bg-brand text-on-brand text-[10.5px] font-semibold flex items-center justify-center"></span>
                            </span>
                            <span class="text-[13px] font-medium text-ink truncate" x-text="c.titulo"></span>
                            <span class="text-[12px] text-ink-faint truncate" x-text="c.previa"></span>
                        </button>
                        </div>
                    </template>
                </div>
            </div>
        </template>

        {{-- Uma conversa --}}
        <template x-if="atualId">
            <div class="relative flex flex-col min-h-0 h-full">
                <header class="shrink-0 flex items-center gap-2 px-3 py-2 bg-brand text-on-brand">
                    <button type="button" @click="sairDaSala()" aria-label="Voltar para a lista" title="Lista"
                            class="h-6 w-6 rounded-badge text-on-brand hover:opacity-70 transition shrink-0">‹</button>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <span class="font-mono text-[11px] caixa-frase tracking-caps text-on-brand" x-text="'T-' + atualId"></span>
                            <span class="font-mono text-[11px] caixa-frase tracking-caps text-on-brand"
                                  x-text="atual?.tarefa.etapa_rotulo"></span>
                        </div>
                        <div class="text-[12.5px] font-medium text-on-brand truncate" x-text="atual?.tarefa.titulo"></div>
                        <div class="text-[11px] text-on-brand" x-show="presencaTexto()">
                            <span x-show="atual?.presenca?.some(p => p.online)" class="inline-block h-1.5 w-1.5 rounded-full bg-on-brand mr-1 align-middle"></span>
                            <span x-text="presencaTexto()"></span>
                        </div>
                    </div>
                    <a :href="'/tarefas?tarefa=' + atualId" class="shrink-0 font-mono text-[11px] caixa-frase tracking-caps text-on-brand hover:underline">Abrir tarefa</a>
                    <button type="button" @click="alternar()" aria-label="Minimizar o chat" title="Minimizar"
                            class="h-6 w-6 rounded-badge text-on-brand hover:opacity-70 transition shrink-0 text-[16px] leading-none">–</button>
                </header>

                <div x-show="atual?.tarefa.espera_de || atual?.tarefa.espera_voce"
                     class="shrink-0 px-3 py-1.5 text-[11.5px] bg-pergunta-tint text-pergunta border-b border-pergunta-line">
                    <span x-show="atual?.tarefa.espera_voce">Esperando a sua resposta</span>
                    <span x-show="! atual?.tarefa.espera_voce && atual?.tarefa.espera_de" x-text="'Aguardando resposta de ' + atual?.tarefa.espera_de"></span>
                    <span x-show="atual?.tarefa.rodadas > 0" x-text="' · ' + atual?.tarefa.rodadas + 'ª rodada'"></span>
                </div>

                {{-- Quem está na conversa. Os nomes e o botão levam à mesma tela de
                     pessoas: quem quer só conferir e quem quer chamar alguém
                     procuram no mesmo lugar. --}}
                <div class="shrink-0 border-b border-line flex items-center gap-2 px-3 py-1.5 text-[11.5px]">
                    <button type="button" @click="abrirPessoas()" title="Ver quem está na conversa"
                            class="flex-1 min-w-0 flex items-start gap-1.5 text-left text-ink-mute hover:text-ink transition">
                        <span class="h-3.5 w-3.5 mt-px shrink-0"><x-nav-icon name="users" :peso="1.7" /></span>
                        <span class="min-w-0 break-words" x-text="(atual?.participantes ?? []).join(', ')"></span>
                    </button>
                    <button type="button" x-show="podeAdicionar()" @click="abrirPessoas()"
                            class="shrink-0 h-[26px] rounded-control border border-btn-line px-2 flex items-center gap-1.5 font-semibold text-ink hover:bg-panel-raised transition">
                        <span class="h-3.5 w-3.5"><x-nav-icon name="user-plus" :peso="1.7" /></span>
                        Adicionar
                    </button>
                </div>

                <div x-ref="mensagens" class="flex-1 overflow-y-auto px-3 py-3 flex flex-col gap-1">
                    <template x-for="(m, i) in (atual?.mensagens ?? [])" :key="m.id">
                        <div class="flex flex-col" :class="m.minha ? 'items-end' : 'items-start'">
                            <div x-show="novoDia(i)" class="self-center my-2 font-mono text-[11px] caixa-frase tracking-caps text-ink-faint" x-text="dia(m.quando)"></div>
                            <div x-show="mostraNome(i) && ! m.minha" class="mt-1 text-[11px] font-semibold text-ink-dim" x-text="m.autor"></div>
                            <div class="max-w-[85%] rounded-panel px-2.5 py-1.5 text-[12.5px] leading-snug break-words"
                                 :class="[m.minha ? 'bg-brand-mute text-ink' : 'bg-panel-raised text-ink',
                                          m.pergunta ? 'border border-pergunta-line' : 'border border-transparent']">
                                <span x-show="m.pergunta" class="block font-mono text-[10.5px] caixa-frase tracking-caps text-pergunta mb-0.5">pergunta</span>
                                <span class="whitespace-pre-wrap" x-text="m.corpo"></span>
                                <span class="ml-2 inline-flex items-center gap-1 align-baseline font-mono text-[10px] text-ink-faint">
                                    <span x-show="m.editada">editada ·</span>
                                    <span x-text="hora(m.quando)"></span>
                                    <span x-show="m.minha" x-text="m.tique === 'enviada' ? '✓' : '✓✓'"
                                          :class="m.tique === 'lida' ? 'text-brand-text' : ''"
                                          :title="m.tique === 'lida' ? 'Lida' : (m.tique === 'entregue' ? 'Entregue' : 'Enviada')"></span>
                                </span>
                            </div>
                            <div x-show="m.minha && ! atual?.tarefa.somente_leitura" class="flex gap-2 mt-0.5 font-mono text-[10px] text-ink-faint">
                                <button type="button" @click="corrigir(m)" class="hover:text-ink">corrigir</button>
                                <button type="button" @click="apagar(m)" class="hover:text-ink">apagar</button>
                            </div>
                            <div x-show="m.nova" class="text-[11px] font-mono caixa-frase tracking-caps text-brand-text mt-0.5">nova</div>
                        </div>
                    </template>
                    <p x-show="atual && atual.mensagens.length === 0" class="text-[12.5px] text-ink-faint">Ainda não há mensagens nesta tarefa.</p>
                </div>

                <p x-show="atual?.tarefa.somente_leitura" class="shrink-0 border-t border-line p-2.5 text-[12px] text-ink-mute">
                    Só leitura: a tarefa está encerrada ou você não participa mais dela.
                </p>
                <form x-show="! atual?.tarefa.somente_leitura" @submit.prevent="enviar()" class="shrink-0 border-t border-line p-2.5 flex flex-col gap-1.5">
                    <p x-show="erro" x-text="erro" class="text-[11.5px] text-red-400"></p>

                    <p x-show="editando" class="flex items-center justify-between text-[11.5px] text-ink-mute">
                        Corrigindo sua mensagem
                        <button type="button" @click="cancelarCorrecao()" class="underline hover:text-ink">cancelar</button>
                    </p>

                    {{-- Perguntar é citar alguém com "@": a pessoa recebe o aviso e a
                         tarefa fica aguardando a resposta dela. Era um botão à parte,
                         que ninguém entendia para que servia. --}}
                    <div x-show="citaveis().length" role="listbox" aria-label="Perguntar a quem?"
                         class="rounded-ctl border border-line bg-panel-raised max-h-[168px] overflow-y-auto">
                        <template x-for="(p, i) in citaveis()" :key="p.id">
                            <button type="button" role="option" :aria-selected="i === citandoIndice"
                                    @mousedown.prevent="citar(p)" @mouseenter="citandoIndice = i"
                                    class="w-full text-left px-2 py-1.5 text-[12.5px] text-ink break-words"
                                    :class="i === citandoIndice ? 'bg-brand/15' : ''" x-text="p.nome"></button>
                        </template>
                    </div>
                    <p x-show="citada()" class="text-[11.5px] text-pergunta"
                       x-text="'A tarefa vai ficar aguardando a resposta de ' + citada()?.nome"></p>

                    <div class="flex items-end gap-2">
                        <textarea x-model="texto" x-ref="campo" rows="2" maxlength="4000"
                                  :placeholder="podePerguntar() ? 'Escreva uma mensagem. Use @ para perguntar a alguém' : 'Escreva uma mensagem'"
                                  @input="lerCitacao()" @click="lerCitacao()" @blur="citando = null"
                                  @keydown="teclaNoCampo($event)"
                                  class="flex-1 resize-none rounded-ctl border border-btn-line bg-canvas text-[12.5px] text-ink px-2 py-1.5 focus:outline-none focus:border-brand"></textarea>
                        <button type="submit" :disabled="enviando || ! texto.trim()"
                                class="h-[30px] rounded-control bg-brand px-3 text-[12.5px] font-semibold text-on-brand hover:bg-brand-bright disabled:opacity-50 transition"
                                x-text="editando ? 'Salvar' : (atual?.tarefa.espera_voce ? 'Responder' : 'Enviar')"></button>
                    </div>
                </form>

                {{-- Pessoas da conversa: cobre as mensagens em vez de se espremer
                     acima delas. Adicionar é um botão por pessoa, e não o clique no
                     nome, porque a pessoa recebe aviso e passa a ler tudo. --}}
                <div x-show="adicionando" x-cloak @keydown.escape.stop="fecharPessoas()"
                     class="absolute inset-0 bg-panel flex flex-col" role="dialog" aria-label="Pessoas na conversa">
                    <header class="shrink-0 flex items-center gap-2 px-3 py-2 bg-brand text-on-brand">
                        <button type="button" @click="fecharPessoas()" aria-label="Voltar para as mensagens" title="Voltar"
                                class="h-6 w-6 rounded-badge text-on-brand hover:opacity-70 transition shrink-0">‹</button>
                        <div class="min-w-0 flex-1">
                            <h3 class="font-display text-[13.5px] font-semibold text-on-brand">Pessoas na conversa</h3>
                            <div class="text-[11px] text-on-brand truncate" x-text="'T-' + atualId + ' · ' + (atual?.tarefa.titulo ?? '')"></div>
                        </div>
                    </header>

                    <div x-show="podeAdicionar()" class="shrink-0 px-3 pt-2.5 pb-2 flex flex-col gap-1.5">
                        <input type="search" x-ref="buscaPessoa" x-model="buscaPessoa" placeholder="Buscar pessoa pelo nome"
                               aria-label="Buscar pessoa pelo nome"
                               class="w-full h-[30px] rounded-ctl border border-btn-line bg-canvas text-[12.5px] text-ink px-2 focus:outline-none focus:border-brand">
                        <p class="text-[11.5px] text-ink-mute">Quem entra lê a conversa toda e recebe as próximas mensagens.</p>
                    </div>

                    <p x-show="erro" x-text="erro" role="alert" class="shrink-0 px-3 pb-2 text-[11.5px] text-red-400"></p>
                    <p x-show="adicionada" role="status"
                       class="shrink-0 mx-3 mb-2 rounded-ctl border border-good-line bg-good-tint text-good px-2 py-1.5 text-[12px]"
                       x-text="adicionada + ' entrou na conversa.'"></p>

                    <div class="flex-1 overflow-y-auto pb-2">
                        <div x-show="podeAdicionar()">
                            <p class="px-3 pt-1 pb-1 font-mono text-[11px] caixa-frase tracking-caps text-ink-faint">Adicionar</p>
                            <template x-for="p in pessoasFiltradas()" :key="p.id">
                                <div class="flex items-center gap-2.5 px-3 py-1.5">
                                    <span class="flex h-[26px] w-[26px] shrink-0 items-center justify-center rounded-full border border-btn-line font-mono text-[10.5px] font-semibold text-ink-mute"
                                          aria-hidden="true" x-text="iniciais(p.nome)"></span>
                                    <span class="flex-1 min-w-0 break-words text-[12.5px] text-ink" x-text="p.nome"></span>
                                    <button type="button" @click="adicionar(p)" :disabled="entrando !== null"
                                            :aria-label="'Adicionar ' + p.nome"
                                            class="shrink-0 h-[26px] rounded-control bg-brand px-2.5 text-[11.5px] font-semibold text-on-brand hover:bg-brand-bright disabled:opacity-50 transition"
                                            x-text="entrando === p.id ? 'Adicionando…' : 'Adicionar'"></button>
                                </div>
                            </template>
                            <p x-show="pessoasFiltradas().length === 0" class="px-3 py-1.5 text-[12.5px] text-ink-faint">Ninguém com esse nome fora da conversa.</p>
                        </div>

                        <p class="px-3 pt-3 pb-1 font-mono text-[11px] caixa-frase tracking-caps text-ink-faint"
                           x-text="'Já na conversa · ' + (atual?.participantes ?? []).length"></p>
                        <template x-for="nome in (atual?.participantes ?? [])">
                            <div class="flex items-center gap-2.5 px-3 py-1.5">
                                <span class="flex h-[26px] w-[26px] shrink-0 items-center justify-center rounded-full border border-btn-line font-mono text-[10.5px] font-semibold text-ink-mute"
                                      aria-hidden="true" x-text="iniciais(nome)"></span>
                                <span class="min-w-0 break-words text-[12.5px] text-ink" x-text="nome"></span>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </template>
    </div>

    <button type="button" x-show="! aberto" @click="alternar()"
            class="h-10 rounded-full border border-line bg-panel px-4 flex items-center gap-2 text-[13px] font-semibold text-ink hover:bg-panel-raised transition shadow-lg"
            :class="total > 0 ? 'border-brand' : ''" aria-label="Abrir as conversas das tarefas">
        Conversas
        <span x-show="total > 0" x-text="total"
              class="min-w-[18px] h-[18px] px-1 rounded-full bg-brand text-on-brand text-[10.5px] font-semibold flex items-center justify-center"></span>
    </button>
</div>
