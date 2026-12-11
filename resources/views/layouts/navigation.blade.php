@php
    /**
     * O menu é ESTRUTURA, não superfície: faixa de borda a borda, sem raio,
     * marcada por régua e barra. Por isso ele não usa os tokens de card.
     *
     * `pattern` aceita lista para que a tela filha mantenha o pai aceso — a
     * tela de cliente acende "Revendas e clientes", o extrato acende Caixa.
     *
     * `params` deixa o item apontar para um recorte: a revenda cai direto na
     * carteira de clientes dela, que é o trabalho dela. Sem isso, ela abria a
     * aba de revendas com uma linha só — a dela.
     *
     * O estado recolhido vem da classe `rail-fechado` no <html>, posta antes
     * da primeira pintura. Nada aqui depende do Alpine para se posicionar:
     * se dependesse, a marca nasceria num lugar e saltaria para outro.
     */
    // Precisa vir ANTES do array: o item de revendas usa `$escopo` para
    // decidir para qual aba apontar.
    $escopo = Auth::user()?->temEscopoDeRevenda() ?? false;

    $grupos = [
        // O dia de cada pessoa (docs/specs/secretario-executivo): recurso
        // próprio (`secretario`), dado sempre da própria conta — desde
        // 17/10/2026 em todos os perfis de pessoas. No topo porque é a primeira
        // tela do dia, e na ordem do uso. "Minha agenda", e não "Agenda": a
        // Agenda do time mora em Desenvolvimento. A Memória saiu do menu (Felipe,
        // 17/10/2026: a tela confundia); as perguntas pelo chat continuam.
        //
        // A Central de IA mora aqui também (Felipe, 17/10/2026): é por ela que
        // se fala com o Secretário e com os agentes. O recurso continua o dela
        // (`central_ia`): só quem tem o perfil Central de IA a vê.
        'Secretário' => [
            // Meu Dia e Suporte WhatsApp moram no Secretário (Felipe, 22/10/2026).
            ['route' => 'secretario.meu-dia', 'recurso' => 'secretario', 'pattern' => 'secretario.meu-dia', 'label' => 'Meu Dia', 'icon' => 'sun', 'matriz' => true],
            ['route' => 'central-ia.index', 'recurso' => 'central_ia', 'pattern' => 'central-ia.*', 'label' => 'Central de IA', 'icon' => 'chat', 'matriz' => true],
            ['route' => 'secretario.acompanhamentos', 'recurso' => 'secretario', 'pattern' => ['secretario.acompanhamentos', 'secretario.acompanhamentos.*'], 'label' => 'Acompanhamentos', 'icon' => 'bell', 'matriz' => true],
            ['route' => 'secretario.agenda', 'recurso' => 'secretario', 'pattern' => 'secretario.agenda', 'label' => 'Minha agenda', 'icon' => 'calendar', 'matriz' => true],
            ['route' => 'secretario.reunioes.index', 'recurso' => 'secretario', 'pattern' => 'secretario.reunioes.*', 'label' => 'Reuniões', 'icon' => 'speaker-wave', 'matriz' => true],
            ['route' => 'secretario.emails.index', 'recurso' => 'secretario', 'pattern' => 'secretario.emails.*', 'label' => 'Mensagens', 'icon' => 'balao', 'matriz' => true],
            ['route' => 'suporte.conversas', 'recurso' => 'suporte', 'pattern' => 'suporte.*', 'label' => 'Suporte WhatsApp', 'icon' => 'balao', 'matriz' => true],
            // Menu reorganizado pelo Felipe em 19/10/2026: Documentos veio do Comercial para cá;
            // Configurações foi para Sistema.
            // Pastas espelhadas do OneDrive (documentos-espelhados): sem recurso de
            // permissão — o acesso é pela pasta —, então só aparece para quem tem uma.
            ['route' => 'documentos.index', 'pattern' => 'documentos.*', 'label' => 'Documentos', 'icon' => 'document', 'matriz' => true,
                'so_se' => fn () => \App\Models\DocumentoPasta::alguma(Auth::user())],
        ],
        // AlfaRoom (decisão do dono, 10/12/2026): suporte e treinamento dentro
        // do Matriz, no lugar de WhatsApp + AnyDesk. Logo abaixo do Secretário,
        // onde mora o Suporte WhatsApp, como no desenho. Acesso remoto e
        // chamada; o treinamento na agenda entra depois. Chama-se Room desde a
        // segunda rodada (dono, 10/12/2026), e a chamada virou Salas: as da
        // equipe e as com cliente.
        'Room' => [
            ['route' => 'alfaroom.chamadas', 'recurso' => 'chamadas', 'pattern' => 'alfaroom.chamadas*', 'label' => 'Salas', 'icon' => 'video-camera', 'matriz' => true],
            ['route' => 'alfaroom.acesso-remoto', 'recurso' => 'acesso_remoto', 'pattern' => 'alfaroom.acesso-remoto', 'label' => 'Acesso remoto', 'icon' => 'computer-desktop', 'matriz' => true],
        ],
        'Painéis' => [
            ['route' => 'centro-controle', 'recurso' => 'dashboard', 'pattern' => 'centro-controle', 'label' => 'Centro de Controle', 'icon' => 'bolt', 'matriz' => true],
            ['route' => 'dashboard', 'recurso' => 'dashboard', 'pattern' => 'dashboard', 'label' => 'Financeiro', 'icon' => 'trending-up', 'matriz' => true],
            // `dashboard_comercial`, como a rota: gateado por `dashboard`, o
            // perfil comercial tinha o painel como casa e nenhuma porta no
            // menu levando até ela.
            ['route' => 'comercial', 'recurso' => 'dashboard_comercial', 'pattern' => 'comercial', 'label' => 'Comercial', 'icon' => 'clipboard', 'matriz' => true],
            // Nos Painéis, e não num grupo próprio: relatório é leitura de
            // gestão, mesma família das três telas acima. As quatro seções
            // moram dentro da tela (`?secao=`), não no menu.
            ['route' => 'relatorios.index', 'recurso' => 'relatorios', 'pattern' => 'relatorios.*', 'label' => 'Relatórios', 'icon' => 'chart-bar', 'matriz' => true],
        ],
        'Comercial' => [
            ['route' => 'leads.index', 'recurso' => 'leads', 'pattern' => 'leads.*', 'label' => 'Funil de Vendas', 'icon' => 'view-grid'],
            ['route' => 'revendas.index', 'recurso' => 'revendas', 'pattern' => ['revendas.*', 'clientes.*'], 'label' => 'Revendas e clientes', 'icon' => 'building', 'params' => $escopo ? ['aba' => 'clientes'] : []],
            ['route' => 'produtos.index', 'recurso' => 'sistemas', 'pattern' => ['produtos.*', 'sistemas.*', 'precos.*'], 'label' => 'Produtos', 'icon' => 'cube-outline', 'matriz' => true],
            ['route' => 'faturamento.index', 'recurso' => 'faturamento', 'pattern' => 'faturamento.*', 'label' => 'Faturamento', 'icon' => 'repeat'],
            // Projetos (19/10/2026): veio de Desenvolvimento, com duas pastas dentro —
            // Projetos Alfa Soluções (a pasta da VixCard saiu em 31/10/2026). A rota segue
            // `vixcard.projetos` porque o nome vem de quando a tela era da conta VixCard.
            ['route' => 'vixcard.projetos', 'recurso' => 'tarefas', 'pattern' => 'vixcard.*', 'label' => 'Projetos', 'icon' => 'tag', 'matriz' => true],
            // Orçamentos (orcamentos-vixcard): recurso fora do admin.
            ['route' => 'orcamentos.index', 'recurso' => 'orcamentos', 'pattern' => 'orcamentos.*', 'label' => 'Orçamentos', 'icon' => 'document', 'matriz' => true],
        ],
        'Financeiro' => [
            ['route' => 'cobrancas.index', 'recurso' => 'cobrancas', 'pattern' => 'cobrancas.*', 'label' => 'Receitas', 'icon' => 'trending-up'],
            ['route' => 'contas-pagar.index', 'recurso' => 'contas_pagar', 'pattern' => ['contas-pagar.*', 'contas-fixas-pagar.*'], 'label' => 'Despesas', 'icon' => 'trending-down', 'matriz' => true],
            ['route' => 'contas-financeiras.index', 'recurso' => 'financeiro', 'pattern' => 'contas-financeiras.*', 'label' => 'Caixa', 'icon' => 'banknotes', 'matriz' => true],
            // Boleto da revenda e baixa automática (cobranca-revendas-boleto): recurso próprio,
            // fora do "tudo do administrador" — só quem recebeu o perfil vê.
            ['route' => 'cobranca-revendas.index', 'recurso' => 'cobranca_revendas', 'pattern' => 'cobranca-revendas.*', 'label' => 'Cobrança de revendas', 'icon' => 'currency', 'matriz' => true],
        ],
        'Desenvolvimento' => [
            ['route' => 'tarefas.index', 'recurso' => 'tarefas', 'pattern' => 'tarefas.*', 'label' => 'Tarefas', 'icon' => 'view-grid', 'matriz' => true],
            // Logo abaixo de Tarefas, e não num grupo "Pessoal" próprio: o
            // desenho (§19) previa o grupo pessoal, com Agenda e Notas. Decisão
            // do dono do produto em 18/09/2026 é que a Agenda mora aqui — o que
            // ela mostra é o prazo do quadro e a hora marcada para tocá-lo, e
            // quem abre uma pensa na outra.
            //
            // `recurso` PRÓPRIO mesmo assim (`agenda`, e não `tarefas`): a tela
            // mostra nome, horário e pauta de reunião do time, e o perfil de
            // exibição — o monitor da parede — lê o quadro sem nunca ter
            // negociado isso. Estar no mesmo grupo não é estar na mesma porta.
            ['route' => 'agenda.index', 'recurso' => 'agenda', 'pattern' => 'agenda.*', 'label' => 'Agenda', 'icon' => 'calendar', 'matriz' => true],
            // Ao lado de Tarefas porque é dali que o conteúdo nasce: o quadro
            // produz a versão, a aba anuncia; o vigia abre Bug, a aba mostra o
            // erro. `matriz` como o resto do grupo — o AC-094 fixa que revenda
            // não vê Desenvolvimento no menu. `recurso` próprio desde a aba
            // Erros (#224): a tela mostra o log cru dos sistemas, e o perfil de
            // exibição não o lê — a mesma régua da Agenda.
            ['route' => 'manutencao.index', 'recurso' => 'manutencao', 'pattern' => 'manutencao.*', 'label' => 'Manutenção e atualizações', 'icon' => 'wrench', 'matriz' => true],
            // As telas do AlfaMonitor (#394): item PRÓPRIO, e não aba da
            // Manutenção, por decisão do dono em 17/10/2026 — sete telas não
            // cabem numa aba. Logo abaixo da Manutenção porque é de lá que a
            // vitrine dos alertas saiu. `recurso` próprio (`monitor`).
            ['route' => 'monitor.geral', 'recurso' => 'monitor', 'pattern' => 'monitor.*', 'label' => 'Monitor', 'icon' => 'signal', 'matriz' => true],
        ],
        'Sistema' => [
            ['route' => 'cadastros-auxiliares.index', 'recurso' => 'financeiro', 'pattern' => ['cadastros-auxiliares.*', 'centros-custo.*', 'fornecedores.*', 'categorias.*', 'subcategorias.*', 'contas.*'], 'label' => 'Cadastros', 'icon' => 'tag', 'matriz' => true],
            ['route' => 'usuarios.index', 'recurso' => 'usuarios', 'pattern' => ['usuarios.*', 'perfis.*'], 'label' => 'Usuários e permissões', 'icon' => 'users', 'matriz' => true],
            ['route' => 'auditoria.index', 'recurso' => 'auditoria', 'pattern' => 'auditoria.*', 'label' => 'Auditoria', 'icon' => 'eye', 'matriz' => true],
            // As configurações do Secretário (19/10/2026: saíram do grupo Secretário).
            ['route' => 'secretario.configuracoes', 'recurso' => 'secretario', 'pattern' => 'secretario.configuracoes', 'label' => 'Configurações', 'icon' => 'settings', 'matriz' => true],
        ],
    ];

    // O menu só oferece porta que abre. Dois filtros, por motivos diferentes:
    //
    // `matriz` tira do usuário de revenda o que é gestão da Alfa, mesmo que ele
    // tenha permissão de sobra (revenda com perfil administrativo existe).
    //
    // `recurso` tira o que a permissão dele não alcança — sem isso, o perfil
    // `revenda`, que só enxerga revendas e clientes, via Funil de Vendas,
    // Faturamento e Receitas no menu e tomava 403 nos três. Item que leva a
    // 403 é pior que item ausente: quem clica conclui que o sistema quebrou.
    $usuario = Auth::user();
    $grupos = collect($grupos)
        ->map(fn ($links) => collect($links)
            ->filter(fn ($link) => ! $escopo || empty($link['matriz']))
            ->filter(fn ($link) => empty($link['so_se']) || ($link['so_se'])())
            ->filter(fn ($link) => empty($link['recurso'])
                || $usuario?->canPermissao($link['recurso'], 'ler'))
            ->values()->all())
        ->filter(fn ($links) => ! empty($links))
        ->all();
@endphp

{{--
    Abaixo de 1024px a sidebar sai do fluxo e vira gaveta — por isso todo o
    comportamento de rail é `lg:`. A gaveta é sempre larga: recolher só faz
    sentido quando há conteúdo ao lado disputando espaço.

    Abaixo de 768px a gaveta é a aba "Mais" da barra do celular
    (layouts/abas-celular): ocupa a tela inteira e os grupos viram as listas
    agrupadas do iPhone — cartão arredondado, linha de 44px, seta à direita.
    É o mesmo menu, com as mesmas portas filtradas, só vestido de outro jeito.
--}}
<aside
    class="fixed inset-y-0 left-0 z-40 shrink-0 flex flex-col bg-panel border-r border-line
           w-sidebar rail:lg:w-rail max-md:w-full max-md:bg-canvas max-md:border-r-0
           transform -translate-x-full transition-transform duration-200 ease-in-out
           lg:sticky lg:top-0 lg:h-screen lg:translate-x-0 lg:transition-[width] lg:duration-rail lg:ease-out
           overflow-hidden"
    :class="gavetaAberta && '!translate-x-0'"
    @keydown.escape.window="gavetaAberta = false"
>
    {{-- Header: ícone sempre; wordmark só com o menu aberto --}}
    <div class="h-topbar shrink-0 flex items-center gap-2.5 border-b border-line px-4
                rail:lg:px-0 rail:lg:justify-center
                max-md:h-auto max-md:border-b-0 max-md:pt-[calc(14px+env(safe-area-inset-top))] max-md:pb-1">
        {{-- A marca leva para CASA, e casa não é a mesma para todo mundo: o
             destino era o Centro de Controle para quem não fosse revenda, e
             quem não tem `dashboard` — o perfil comercial — clicava no logo
             para tomar 403. `telaInicial()` é quem sabe a resposta, e já a dava
             ao login e ao desvio de quem entra. --}}
        <a href="{{ Auth::user()->telaInicial() }}" class="flex items-center gap-2.5 min-w-0">
            <img src="/icon-matriz-solid.svg" alt="" class="h-7 w-7 shrink-0">
            <img src="/alfamatriz.png" alt="AlfaMatriz" class="h-[15px] w-auto shrink-0 rail:lg:hidden">
        </a>

        <button type="button" @click="gavetaAberta = false"
                class="ml-auto lg:hidden max-md:hidden h-7 w-7 text-ink-mute hover:text-ink transition"
                aria-label="Fechar menu">
            <span class="block h-4 w-4"><x-nav-icon name="x-mark" /></span>
        </button>
    </div>

    <nav id="menu-principal" class="flex-1 overflow-y-auto py-2 max-md:pb-4">
        <h2 class="md:hidden px-4 pt-1 pb-2 font-display text-[28px] font-semibold leading-tight text-ink">Mais</h2>
        @foreach ($grupos as $nomeGrupo => $links)
            {{--
                Recolhido, o rótulo do grupo some e uma régua toma o lugar
                dele — menos antes do primeiro grupo, que não separa nada.
                A régua é um div de 1px com fundo: `border-top` em elemento de
                altura zero não pinta.
            --}}
            @unless ($loop->first)
                <div class="hidden rail:lg:block h-px mx-[9px] my-[11px] bg-rule-strong"></div>
            @endunless

            {{-- O rótulo do grupo ganha um respiro maior acima que abaixo: ele
                 pertence ao que vem depois, não ao que veio antes. --}}
            <button type="button" @click="alternarGrupoMenu(@js($nomeGrupo))"
                    :aria-expanded="((!railAberto && !gavetaAberta) || !gruposMenuFechados.includes(@js($nomeGrupo))).toString()"
                    aria-controls="menu-grupo-{{ $loop->index }}"
                    class="flex w-full items-center justify-between px-[14px] pt-3 pb-1 font-mono text-[9.5px] font-semibold uppercase tracking-caps-max text-ink-faint hover:text-ink rail:lg:hidden
                           max-md:px-8 max-md:pt-5 max-md:pb-1.5 max-md:text-[11px]">
                <span>{{ $nomeGrupo }}</span>
                <span class="h-3 w-3 transition-transform" :class="gruposMenuFechados.includes(@js($nomeGrupo)) && '-rotate-90'"><x-nav-icon name="chevron-down" /></span>
            </button>
            <div id="menu-grupo-{{ $loop->index }}"
                 class="max-md:mx-4 max-md:overflow-hidden max-md:rounded-xl max-md:border max-md:border-line max-md:bg-panel"
                 :class="gruposMenuFechados.includes(@js($nomeGrupo)) && 'hidden rail:lg:block'">

            @foreach ($links as $link)
                @php $ativo = request()->routeIs(...(array) $link['pattern']); @endphp
                <a href="{{ route($link['route'], $link['params'] ?? []) }}"
                   @class([
                       // Peso 500 no item inteiro: o menu é lido de relance e
                       // 400 some contra o fundo escuro. O item ativo não
                       // precisa de peso extra — ele já tem fundo, cor de
                       // marca e a barra de 3px o separando dos outros.
                       'group flex items-center gap-3 h-item text-[13.5px] font-medium transition-colors border-l-[3px] px-[13px]',
                       // Expandido, o item respira: com os rótulos ao lado, a
                       // fileira colada vira um bloco de texto e a pessoa
                       // perde a linha ao correr o olho. Recolhido o gap sai —
                       // no rail o que separa os ícones é a régua de grupo, e
                       // espaço extra ali só alonga a coluna à toa.
                       'my-[3px] rail:lg:my-0',
                       // Recolhido, o item centraliza — e cede 3px à direita
                       // para compensar a barra de marca da esquerda, senão o
                       // ícone fica fora do eixo do rail.
                       'rail:lg:justify-center rail:lg:pl-0 rail:lg:pr-[3px]',
                       // A linha da lista do iPhone: 44px, texto de 16px, régua
                       // entre as linhas e nenhuma depois da última.
                       'max-md:my-0 max-md:h-11 max-md:border-l-0 max-md:px-4 max-md:text-[16px] max-md:font-normal max-md:border-b max-md:border-b-rule max-md:last:border-b-0',
                       'bg-nav-active text-brand-text border-brand' => $ativo,
                       'text-ink-dim border-transparent hover:bg-chip hover:text-ink' => ! $ativo,
                   ])
                   @if ($ativo) aria-current="page" @endif
                   title="{{ $link['label'] }}">
                    {{-- O traço acompanha o texto: ícone em 1.5 ao lado de um
                         rótulo em 500 fica visivelmente mais leve que ele. --}}
                    <span @class([
                        'h-[18px] w-[18px] shrink-0',
                        'text-brand-text' => $ativo,
                        'text-ink-mute group-hover:text-ink-dim' => ! $ativo,
                    ])><x-nav-icon :name="$link['icon']" :peso="1.7" /></span>
                    <span class="truncate rail:lg:hidden">{{ $link['label'] }}</span>
                    <span class="md:hidden ml-auto h-4 w-4 shrink-0 text-ink-faint"><x-nav-icon name="chevron-right" :peso="2" /></span>
                </a>
            @endforeach
            </div>
        @endforeach
    </nav>

    <div class="shrink-0 flex items-center gap-2.5 border-t border-line px-[14px] py-3
                rail:lg:flex-col rail:lg:px-2 rail:lg:gap-2
                max-md:px-5 max-md:pb-[calc(96px+env(safe-area-inset-bottom))]">
        {{--
            O avatar abre um menu em vez de ir direto ao perfil: dali saem
            ações de conta que não merecem lugar fixo no rodapé, e é onde a
            pessoa procura por elas.

            O menu é teletransportado para o <body> porque a sidebar tem
            `overflow-hidden` (a transição do rail depende disso) e o cortaria
            — no rail recolhido, de 60px, ele sumiria quase inteiro.
        --}}
        <div x-data="{ menuConta: false }" class="min-w-0 flex-1 rail:lg:flex-none">
            <button type="button" @click="menuConta = ! menuConta"
                    class="flex items-center gap-2.5 min-w-0 w-full group"
                    :aria-expanded="menuConta.toString()"
                    aria-haspopup="menu"
                    title="Conta de {{ Auth::user()->name }}">
                <span class="h-[30px] w-[30px] shrink-0 rounded-full bg-brand/20 text-brand-text flex items-center justify-center font-sans tabular text-[11.5px] font-semibold">
                    {{ Str::of(Auth::user()->name)->substr(0, 1)->upper() }}
                </span>
                <span class="min-w-0 truncate text-[12.5px] text-ink-dim group-hover:text-ink transition rail:lg:hidden">
                    {{ Auth::user()->name }}
                </span>
            </button>

            <template x-teleport="body">
                <div x-show="menuConta" x-cloak
                     @click.outside="menuConta = false"
                     @keydown.escape.window="menuConta = false"
                     x-transition:enter="transition ease-out duration-150"
                     x-transition:enter-start="opacity-0 translate-y-1"
                     x-transition:enter-end="opacity-100 translate-y-0"
                     class="fixed z-50 w-[228px] rounded-panel border border-line bg-panel overflow-hidden max-md:!bottom-[calc(150px+env(safe-area-inset-bottom))]"
                     style="left: 12px; bottom: 62px"
                     role="menu">
                    {{-- Quem está logado: no rail recolhido o nome some do
                         rodapé, e esta é a única resposta na tela. --}}
                    <div class="px-3 py-2.5 border-b border-rule">
                        <p class="text-[13px] font-medium text-ink truncate">{{ Auth::user()->name }}</p>
                        <p class="font-mono text-[11px] text-ink-faint truncate">{{ Auth::user()->email }}</p>
                    </div>

                    <a href="{{ route('profile.edit') }}" role="menuitem"
                       class="flex items-center gap-2.5 px-3 py-2.5 text-[13px] text-ink-dim hover:bg-chip hover:text-ink transition">
                        <span class="h-4 w-4 shrink-0"><x-nav-icon name="settings" :peso="1.7" /></span>
                        Configurações
                    </a>

                    <form method="POST" action="{{ route('logout') }}" class="border-t border-rule">
                        @csrf
                        <button type="submit" role="menuitem"
                                class="flex w-full items-center gap-2.5 px-3 py-2.5 text-[13px] text-ink-dim hover:bg-crit-tint hover:text-crit transition"
                                aria-label="Sair da conta">
                            <span class="h-4 w-4 shrink-0"><x-nav-icon name="logout" :peso="1.7" /></span>
                            Sair
                        </button>
                    </form>
                </div>
            </template>
        </div>

        {{--
            O sino. O PAINEL não mora aqui — ele é irmão do <aside>, no
            `app.blade.php`, e o motivo está em duas propriedades deste
            elemento: `overflow-hidden`, que corta qualquer filho passando da
            borda, e o `transform` da gaveta, que faz o aside virar bloco
            contido e impede até `position: fixed` de escapar dele.

            O estado é o `sinoAberto` do `shell`, que é ancestral dos dois.
        --}}
        {{-- Abrir o sino RECONHECE o que chegou (`abrirSino` apaga o card e o
             pulso); fechar é só fechar. O `naoLidas` e o pulso são reativos: o
             poll do shell os move sem recarregar a página. --}}
        <button type="button" @click="sinoAberto ? (sinoAberto = false) : abrirSino()"
                class="relative h-[30px] w-[30px] shrink-0 rounded-ctl text-ink-mute hover:text-ink hover:bg-chip transition flex items-center justify-center"
                :class="(sinoAberto || sinoAviso) && 'bg-chip text-ink'"
                aria-label="Notificações">
            {{-- O anel que pulsa quando algo acabou de chegar. `animate-ping`
                 escala e some em laço — puxa o olho sem piscar a tela toda. Só
                 com movimento permitido: quem pediu menos animação vê o sino
                 tingido e a bolinha, sem o pulso. --}}
            <span x-show="sinoAviso" x-cloak
                  class="pointer-events-none absolute inset-0 rounded-ctl ring-2 ring-crit/70 motion-safe:animate-ping"></span>

            <span class="relative h-[18px] w-[18px]" :class="sinoAviso && 'text-crit'"><x-nav-icon name="bell" :peso="1.7" /></span>

            <span x-show="naoLidas > 0" x-cloak x-text="naoLidas"
                  aria-live="polite"
                  class="absolute -top-1 -right-1 min-w-[15px] h-[15px] px-1 rounded-full bg-crit text-white
                         font-sans tabular text-[9px] font-semibold leading-[15px] text-center"></span>
        </button>

        <button type="button" @click="alternarTema()"
                class="h-[30px] w-[30px] shrink-0 rounded-ctl text-ink-mute hover:text-ink hover:bg-chip transition flex items-center justify-center"
                :aria-label="tema === 'claro' ? 'Usar tema escuro' : 'Usar tema claro'">
            <span class="h-[18px] w-[18px]" x-show="tema === 'escuro'"><x-nav-icon name="sun" :peso="1.7" /></span>
            <span class="h-[18px] w-[18px]" x-show="tema === 'claro'" x-cloak><x-nav-icon name="moon" :peso="1.7" /></span>
        </button>

    </div>
</aside>
