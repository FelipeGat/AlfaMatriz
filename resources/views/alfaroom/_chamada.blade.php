{{-- O que as duas salas (de quem atende e do cliente) dividem: a biblioteca do LiveKit, o
     script da sala e o desenho dos quadros que o script monta. Os quadros nascem no
     JavaScript, fora do alcance do Tailwind, por isso o estilo deles mora aqui, com as
     variáveis do tema. Antes do app.js, que é módulo e roda depois: o `alpine:init` do
     script da sala precisa estar registrado quando o Alpine começar. --}}
<script src="{{ asset('js/livekit-client-2.24.1.umd.js') }}"></script>
<script src="{{ asset('js/alfaroom-chamada.js') }}?v={{ @filemtime(public_path('js/alfaroom-chamada.js')) }}"></script>
<style>
    .alfaroom-quadro { position: relative; overflow: hidden; border-radius: 8px; background: rgb(var(--panel-raised)); border: 1px solid var(--line); display: flex; align-items: center; justify-content: center; width: 150px; height: 96px; flex: 0 0 auto; transition: box-shadow .15s; }
    .alfaroom-quadro-grande { width: 100%; height: 100%; border: 0; border-radius: 0; background: transparent; }
    .alfaroom-quadro-grade { width: 100%; height: 100%; min-height: 0; }
    .alfaroom-grade { display: grid; gap: 10px; padding: 10px; width: 100%; height: 100%; box-sizing: border-box; grid-auto-rows: minmax(0, 1fr); }
    .alfaroom-quadro video { width: 100%; height: 100%; object-fit: cover; }
    .alfaroom-quadro video.alfaroom-tela, .alfaroom-quadro-grande video { object-fit: contain; }
    /* Quem está falando: o anel verde do desenho. Por dentro (inset), para não ser cortado pelo vizinho. */
    .alfaroom-falando { box-shadow: inset 0 0 0 2px rgb(var(--good)); }
    .alfaroom-quadro-grande.alfaroom-falando { box-shadow: none; }
    .alfaroom-iniciais { display: flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 999px; background: var(--nav-active); color: rgb(var(--brand-text)); font-weight: 600; font-size: 14px; }
    .alfaroom-quadro-grande .alfaroom-iniciais, .alfaroom-quadro-grade .alfaroom-iniciais { width: 72px; height: 72px; font-size: 22px; }
    .alfaroom-rotulo { position: absolute; left: 6px; bottom: 6px; max-width: calc(100% - 12px); overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 12px; padding: 2px 6px; border-radius: 6px; background: rgba(0, 0, 0, .5); color: #fff; }
    .alfaroom-quadro-grande .alfaroom-rotulo { left: 12px; top: 12px; bottom: auto; padding: 4px 8px; }
    .alfaroom-mudo { position: absolute; right: 6px; top: 6px; display: flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 999px; background: rgb(var(--crit)); color: #fff; }
    .alfaroom-mudo svg { width: 12px; height: 12px; }
    .alfaroom-quadro-grande .alfaroom-mudo { right: 12px; top: 12px; }
</style>
