{{-- Microfone, câmera e tela: os mesmos botões antes de entrar (escolhe como entra) e
     dentro (liga e desliga). Desligado fica vermelho, como no desenho. --}}
@php $redondo = 'flex h-12 w-12 items-center justify-center rounded-full transition'; @endphp
<button type="button" @click="alternar('mic')" class="{{ $redondo }}"
        :class="mic ? 'bg-chip text-ink hover:bg-line' : 'bg-crit/85 text-white'"
        :aria-label="mic ? 'Desligar o microfone' : 'Ligar o microfone'" :aria-pressed="mic.toString()">
    <span class="h-5 w-5"><x-nav-icon name="microphone" :peso="1.8" /></span>
</button>
<button type="button" @click="alternar('cam')" class="{{ $redondo }}"
        :class="cam ? 'bg-chip text-ink hover:bg-line' : 'bg-crit/85 text-white'"
        :aria-label="cam ? 'Desligar a câmera' : 'Ligar a câmera'" :aria-pressed="cam.toString()">
    <span class="h-5 w-5"><x-nav-icon name="video-camera" :peso="1.8" /></span>
</button>
<template x-if="podeTela && fase === 'dentro'">
    <button type="button" @click="alternar('tela')" class="{{ $redondo }}"
            :class="tela ? 'bg-brand text-on-brand' : 'bg-chip text-ink hover:bg-line'"
            :aria-label="tela ? 'Parar de mostrar a tela' : 'Mostrar minha tela'" :aria-pressed="tela.toString()">
        <span class="h-5 w-5"><x-nav-icon name="computer-desktop" :peso="1.8" /></span>
    </button>
</template>
