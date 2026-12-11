{{--
    O tutorial das novidades (T-715): a tela escura com um destaque por vez, do
    começo ao fim. Os passos moram em `resources/js/tutorial-passos.js`.

    Abre sozinho uma vez por pessoa, em qualquer tela, e pelo "?" do quadro.

    Espera: $abrirTutorial (a pessoa ainda não viu).
--}}
<div x-data="tutorial({ abrir: @js($abrirTutorial), quadro: @js(route('tarefas.index')), visto: @js(route('tutorial.visto')) })"
     @abrir-tutorial.window="abertura()" x-show="aberto" x-cloak data-tutorial>
    {{-- A sombra é o escuro em volta: o destaque é o buraco no meio dela. --}}
    <div x-ref="destaque" aria-hidden="true" class="pointer-events-none fixed z-[80] rounded-control"
         style="box-shadow: 0 0 0 2px rgb(var(--brand)), 0 0 0 200vmax rgb(0 0 0 / 0.6)"></div>

    <section x-ref="cartao" role="dialog" aria-modal="true" aria-labelledby="tutorial-titulo" aria-describedby="tutorial-texto"
             class="fixed z-[81] w-[320px] max-w-[calc(100vw-24px)] rounded-panel border border-line bg-panel p-4 shadow-xl">
        <h2 id="tutorial-titulo" class="font-display text-[15px] font-semibold text-ink"
            x-text="passo ? passo.titulo : (n < 0 ? 'O quadro de tarefas mudou' : 'Pronto, você viu tudo')"></h2>
        <p id="tutorial-texto" class="mt-1.5 text-[13px] leading-[1.5] text-ink-dim"
           x-text="passo ? passo.texto : (n < 0 ? 'Veja como cada coisa funciona agora: o quadro, a nova tarefa, a tarefa aberta e as conversas. Nada do que você clicar aqui muda as tarefas.' : 'Para ver de novo, use o “?” do quadro.')"></p>
        <p x-show="passo?.clique" class="mt-2 text-[13px] font-semibold text-brand-text">Clique no destaque para continuar.</p>

        <div x-show="passo" class="mt-4 h-1 rounded-full bg-chip" aria-hidden="true">
            <div class="h-1 rounded-full bg-brand" :style="{ width: (n + 1) / total * 100 + '%' }"></div>
        </div>

        <div class="mt-3 flex items-center justify-end gap-2">
            <button type="button" @click="sair()" x-show="n < total" x-text="passo ? 'Sair' : 'Agora não'"
                    class="h-[34px] rounded-control px-3 text-[12.5px] font-medium text-ink-dim transition hover:bg-chip hover:text-ink"></button>
            <button type="button" x-ref="avancar" @click="avancar()"
                    x-text="passo ? 'Avançar' : (n < 0 ? 'Começar' : 'Entendi')"
                    class="h-[34px] rounded-control bg-brand px-3 text-[12.5px] font-semibold text-on-brand transition hover:bg-brand-bright"></button>
        </div>
    </section>
</div>
