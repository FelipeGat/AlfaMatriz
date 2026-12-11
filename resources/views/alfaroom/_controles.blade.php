{{-- Microfone, câmera, tela e chat: os mesmos botões antes de entrar (escolhe como entra) e
     dentro (liga e desliga). Desligado fica vermelho, como no desenho. Sem câmera na sala de
     áudio; sem "mostrar a tela" no celular, onde o navegador não deixa. --}}
@php $redondo = 'relative flex h-12 w-12 items-center justify-center rounded-full transition'; @endphp
<button type="button" @click="alternar('mic')" class="{{ $redondo }}"
        :class="mic ? 'bg-chip text-ink hover:bg-line' : 'bg-crit/85 text-white'"
        :aria-label="mic ? 'Fechar o microfone' : 'Abrir o microfone'" :aria-pressed="mic.toString()">
    <span class="h-5 w-5"><x-nav-icon name="microphone" :peso="1.8" /></span>
</button>
<template x-if="video">
    <button type="button" @click="alternar('cam')" class="{{ $redondo }}"
            :class="cam ? 'bg-chip text-ink hover:bg-line' : 'bg-crit/85 text-white'"
            :aria-label="cam ? 'Desligar a câmera' : 'Ligar a câmera'" :aria-pressed="cam.toString()">
        <span class="h-5 w-5"><x-nav-icon name="video-camera" :peso="1.8" /></span>
    </button>
</template>
<template x-if="podeTela && fase === 'dentro'">
    <button type="button" @click="alternar('tela')" class="{{ $redondo }}"
            :class="tela ? 'bg-brand text-on-brand' : 'bg-chip text-ink hover:bg-line'"
            :aria-label="tela ? 'Parar de mostrar a tela' : 'Mostrar minha tela'" :aria-pressed="tela.toString()">
        <span class="h-5 w-5"><x-nav-icon name="computer-desktop" :peso="1.8" /></span>
    </button>
</template>
<template x-if="fase === 'dentro'">
    <button type="button" @click="aba = 'chat'; $nextTick(() => $refs.chatCaixa?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }))" class="{{ $redondo }}"
            :class="aba === 'chat' ? 'bg-brand/25 text-ink' : 'bg-chip text-ink hover:bg-line'"
            :aria-label="naoLidas ? 'Chat, ' + naoLidas + ' mensagem nova' : 'Chat'">
        <span class="h-5 w-5"><x-nav-icon name="chat" :peso="1.8" /></span>
        <span x-show="naoLidas" x-cloak x-text="naoLidas" class="absolute -right-0.5 -top-0.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-warn px-1 text-[11px] font-semibold text-canvas"></span>
    </button>
</template>
