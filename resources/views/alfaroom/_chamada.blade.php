{{-- O que as duas salas (de quem atende e do cliente) dividem: a biblioteca do LiveKit, o
     script da chamada e o desenho dos quadros que o script monta. Os quadros nascem no
     JavaScript, fora do alcance do Tailwind, por isso o estilo deles mora aqui, com as
     variáveis do tema. Antes do app.js, que é módulo e roda depois: o `alpine:init` do
     script da chamada precisa estar registrado quando o Alpine começar. --}}
<script src="{{ asset('js/livekit-client-2.24.1.umd.js') }}"></script>
<script src="{{ asset('js/alfaroom-chamada.js') }}?v={{ @filemtime(public_path('js/alfaroom-chamada.js')) }}"></script>
<style>
    .alfaroom-quadro { position: relative; overflow: hidden; border-radius: 8px; background: rgb(var(--panel-raised)); border: 1px solid var(--line); display: flex; align-items: center; justify-content: center; width: 150px; height: 96px; flex: 0 0 auto; }
    .alfaroom-quadro-grande { width: 100%; height: 100%; border: 0; border-radius: 0; background: transparent; }
    .alfaroom-quadro video { width: 100%; height: 100%; object-fit: cover; }
    .alfaroom-quadro-grande video { object-fit: contain; }
    .alfaroom-iniciais { display: flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 999px; background: var(--nav-active); color: rgb(var(--brand-text)); font-weight: 600; font-size: 14px; }
    .alfaroom-quadro-grande .alfaroom-iniciais { width: 88px; height: 88px; font-size: 28px; }
    .alfaroom-rotulo { position: absolute; left: 6px; bottom: 6px; max-width: calc(100% - 12px); overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 12px; padding: 2px 6px; border-radius: 6px; background: rgba(0, 0, 0, .5); color: #fff; }
    .alfaroom-quadro-grande .alfaroom-rotulo { left: 12px; top: 12px; bottom: auto; padding: 4px 8px; }
</style>
