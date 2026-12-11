{{-- O chat da sala (dono, 10/12/2026): passa pela própria sala e some quando ela acaba — nada
     fica guardado, e quem entra no meio não vê o de antes. Texto só por x-text: o que o outro
     escreve nunca vira HTML. --}}
<div class="flex min-h-0 flex-1 flex-col" x-ref="chatCaixa">
    <div x-ref="chat" class="flex min-h-[180px] flex-1 flex-col gap-2.5 overflow-y-auto px-3.5 py-3">
        <template x-if="fase !== 'dentro'">
            <p class="m-auto text-center text-[12.5px] text-ink-mute">O chat abre quando você entrar.</p>
        </template>
        <template x-for="m in mensagens" :key="m.id">
            <div :class="m.sistema ? 'self-center' : (m.eu ? 'self-end items-end' : 'self-start items-start')" class="flex max-w-[85%] flex-col gap-0.5">
                <template x-if="m.sistema">
                    <span class="text-[11.5px] text-ink-mute" x-text="m.texto"></span>
                </template>
                <template x-if="!m.sistema">
                    <div class="flex flex-col gap-0.5" :class="m.eu ? 'items-end' : 'items-start'">
                        <span class="whitespace-pre-wrap break-words rounded-[10px] px-3 py-2 text-[13.5px] leading-snug text-ink"
                              :class="m.eu ? 'rounded-br-[2px] bg-brand/20' : 'rounded-bl-[2px] bg-chip'" x-text="m.texto"></span>
                        <span class="text-[11px] text-ink-mute" x-text="m.de + ' · ' + m.hora"></span>
                    </div>
                </template>
            </div>
        </template>
    </div>
    <form @submit.prevent="enviar()" class="flex gap-2 border-t border-line p-3">
        <label class="sr-only" for="chat-texto">Mensagem</label>
        <input id="chat-texto" type="text" x-model="texto" maxlength="1000" :disabled="fase !== 'dentro'" autocomplete="off" placeholder="Escreva uma mensagem"
               class="min-w-0 flex-1 rounded-control border border-btn-line bg-canvas px-2.5 py-2 text-[13.5px] text-ink disabled:opacity-60">
        <button :disabled="fase !== 'dentro' || !texto.trim()" class="inline-flex h-[36px] items-center rounded-control bg-brand px-3.5 text-[13px] font-semibold text-on-brand hover:bg-brand-bright disabled:opacity-50">Enviar</button>
    </form>
    <p class="px-3 pb-3 text-[11.5px] text-ink-mute">As mensagens somem quando a chamada acaba.</p>
</div>
