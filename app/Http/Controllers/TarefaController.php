<?php

namespace App\Http\Controllers;

use App\Models\Compromisso;
use App\Models\Notificacao;
use App\Models\Sistema;
use App\Models\Tarefa;
use App\Models\TarefaAnexo;
use App\Models\TarefaComentario;
use App\Models\TarefaItem;
use App\Models\TarefaRelatorioTeste;
use App\Models\User;
use App\Services\ArquivoDeTarefas;
use App\Services\DuplicidadeDeTarefas;
use App\Services\FluxoTarefaService;
use App\Services\MiniaturaDeAnexo;
use App\Services\OQueEsperaVoce;
use App\Services\TarefaService;
use App\Support\FiltroDeData;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TarefaController extends Controller
{
    /**
     * As regiões do modal que cada ação redesenha, por `data-pedaco`.
     *
     * A lista é curta de propósito. Trocar uma região é redesenhá-la por baixo
     * de quem talvez esteja escrevendo nela, então cada ação devolve só o que
     * ela mesma mexeu: marcar um item do checklist não toca na conversa, e é
     * isso que deixa uma correção de comentário em curso sobreviver ao clique.
     *
     * `avisos` são os três banners do topo (pergunta, retorno, bloqueio), que
     * mudam sem a tarefa sair da etapa; `-envios` são os formulários escondidos
     * que a lista alcança pelo atributo `form`, e que precisam acompanhar quem
     * nasce e quem some.
     */
    private const PEDACOS_DO_CHECKLIST = ['checklist', 'checklist-envios'];

    private const PEDACOS_DA_CONVERSA = ['conversa', 'conversa-envios'];

    private const PEDACOS_DA_VEZ = ['avisos', 'passo', 'conversa', 'conversa-envios'];

    private const PEDACOS_DO_BLOQUEIO = ['avisos', 'passo'];

    private const PEDACOS_DO_TESTE = ['avisos', 'passo', 'historico'];

    /** O que a tarefa aberta lê: ao abrir e a cada pedaço redesenhado. */
    private const RELACOES_DA_TAREFA_ABERTA = [
        'sistema', 'responsavel', 'interlocutor', 'criadoPor', 'eventos.apontado', 'eventos.autor', 'comentarios.autor',
        'itens', 'perguntaPara', 'anexos.autor', 'subtarefas', 'pai', 'arquivadaPor', 'entregas.autor', 'referenciasGit',
        'relatoriosTeste.autor',
    ];

    public function index(Request $request)
    {
        $this->bloquearVisaoDaMatriz();

        // A assinatura é lida ANTES do quadro, e a ordem é o que importa: se
        // alguém gravar entre as duas leituras, a página nasce com a assinatura
        // velha e a primeira pergunta traz o quadro de novo. Ao contrário, ela
        // nasceria afirmando já ter o que não tem — e a mudança só apareceria
        // na gravação seguinte.
        $assinatura = $this->assinaturaDoQuadro();

        $rascunhoDoCompromisso = $this->rascunhoDoCompromisso($request);

        // O botão "O que espera você" do topo (#300): aqui só a CONTAGEM. As
        // listas vêm de `espera.listas` ao clicar — embutidas, "Minhas
        // tarefas" poria na página títulos que o filtro do quadro escondeu.
        // Só na tela, e não no `dadosDoQuadro`: a atualização automática não
        // redesenha o topo.
        $servicoDeEspera = app(OQueEsperaVoce::class);
        $espera = $servicoDeEspera->podeVer($request->user())
            ? ['pendentes' => $servicoDeEspera->pendencias($request->user())->count()]
            : null;

        // `?tarefa=N` chega com o detalhe aberto — o link do "O que espera
        // você" e o "ver no quadro" da Agenda. Só tarefa que existe: o modal
        // que falha recarrega a página, e um id inválido recarregaria para
        // sempre.
        $abrirTarefa = $request->user()->podeMexerNoQuadro() && $request->integer('tarefa') > 0
            ? Tarefa::whereKey($request->integer('tarefa'))->value('id')
            : null;

        return view('tarefas.index', $this->dadosDoQuadro($request)
            + compact('assinatura', 'rascunhoDoCompromisso', 'espera', 'abrirTarefa'));
    }

    /**
     * O "Virar tarefa" da Agenda chega aqui (`?de_compromisso=ID`) e abre o
     * formulário de Nova tarefa já escrito com o compromisso (#204).
     *
     * Antes o botão criava direto, com tipo Desenvolvimento por omissão. Com o
     * tipo obrigatório, quem converte precisa escolher — e, se for Bug, dar o
     * relato —, e isso é o formulário inteiro, não um select a mais na Agenda.
     * O vínculo viaja no `compromisso_id` escondido e é gravado no `store`.
     *
     * Compromisso já vinculado não abre nada: o vínculo é de um para um, e o
     * formulário prometeria uma conversão que o `store` não faria.
     */
    /**
     * As duas portas que a rota antiga da Agenda pedia: mexer na agenda (o
     * vínculo grava no compromisso) e incluir no quadro (nasce um card).
     */
    private function podeVirarCompromisso(Request $request): bool
    {
        $usuario = $request->user();

        return (bool) $usuario?->canPermissao('tarefas', 'incluir')
            && $usuario->canPermissao('agenda', 'editar');
    }

    private function rascunhoDoCompromisso(Request $request): ?array
    {
        $id = $request->integer('de_compromisso');

        if ($id <= 0 || ! $this->podeVirarCompromisso($request)) {
            return null;
        }

        $compromisso = Compromisso::whereNull('tarefa_id')->find($id);

        if (! $compromisso) {
            return null;
        }

        return [
            'compromisso' => $compromisso->id,
            'titulo' => $compromisso->titulo,
            'resumo' => Str::limit((string) $compromisso->descricao, 500, ''),
            'prazo' => Carbon::parse($compromisso->data)->toDateString(),
        ];
    }

    /**
     * O quadro que mudou na mão de OUTRA pessoa.
     *
     * O quadro é de time: a mesma tarefa passa por três pessoas no mesmo dia, e
     * até aqui a tela só via o que a PRÓPRIA pessoa fazia. Quem a deixava
     * aberta trabalhava sobre o retrato do momento em que abriu — movia um card
     * que já tinha sido movido e recebia "Alguém já moveu esta tarefa", que é a
     * recusa certa dita tarde demais (ver `mover`).
     *
     * O que viaja na pergunta é a ASSINATURA, não o quadro. Sem esse atalho,
     * perguntar de trinta em trinta segundos significaria montar e mandar os
     * ~900 KB do quadro por pessoa e por pergunta — o mesmo peso que fez as
     * ações do modal pararem de devolver o quadro inteiro (ver
     * `respostaParcial`). Com ele, o caso comum — nada mudou — são cinco
     * contagens e duas chaves de resposta.
     *
     * Só leitura, e por isso `permissao:tarefas` sem `editar`: quem enxerga o
     * quadro pode vê-lo atualizar.
     */
    public function atualizacoes(Request $request)
    {
        $this->bloquearVisaoDaMatriz();

        $assinatura = $this->assinaturaDoQuadro();

        if ($assinatura === $this->textoDaQuery($request, 'assinatura')) {
            return response()->json(['quadro' => null, 'assinatura' => $assinatura]);
        }

        // O quadro do RECORTE de quem pergunta: a query string viaja junto no
        // `fetch`, como já acontece nas ações parciais. Sem ela, a atualização
        // automática desfaria sozinha o filtro que estava na tela.
        //
        // A assinatura devolvida é a de cima, lida antes do quadro, pela mesma
        // razão do `index`: quem grava no meio da montagem tem de aparecer na
        // pergunta seguinte, não ser dado como já visto.
        return response()->json([
            'quadro' => view('tarefas._quadro', $this->dadosDoQuadro($request))->render(),
            'assinatura' => $assinatura,
        ]);
    }

    /**
     * A impressão digital do quadro em curso.
     *
     * Ela existe para "mudou alguma coisa?" custar cinco contagens em vez do
     * quadro inteiro. Cada tabela entra com três marcas, e as três são
     * necessárias: `count` vê o que foi apagado, `max(id)` vê o que nasceu,
     * `max(updated_at)` vê o que foi editado no lugar — um comentário corrigido
     * não muda nem a contagem nem o maior id, e a tarja de pergunta do card é
     * justamente texto de comentário.
     *
     * Os filhos entram porque nenhum deles carimba a tarefa (nenhum declara
     * `$touches`): o "3/5" do checklist, a contagem de anexos e a conversa
     * mudam com a linha de `tarefas` intacta.
     *
     * Ela mede o quadro INTEIRO, sem os filtros de quem pergunta, porque os
     * chips do cabeçalho e o "X de Y" também medem o quadro inteiro — mudança
     * fora do recorte muda o que está na tela. O preço é um redesenho a mais
     * quando a mudança não aparece em card nenhum.
     *
     * Fica de fora o que muda com o RELÓGIO e não com o dado: o chip de tempo
     * na etapa envelhece sozinho e não é motivo para redesenhar. Ele acerta na
     * primeira mudança de verdade, e é o mesmo acerto de quem recarrega.
     *
     * Limite conhecido: `updated_at` tem precisão de segundo, então duas
     * gravações no MESMO segundo — com a leitura caindo exatamente entre elas —
     * dão a mesma marca. A janela é de fração de segundo e se corrige sozinha:
     * qualquer mudança seguinte, de qualquer tipo, muda a assinatura.
     */
    private function assinaturaDoQuadro(): string
    {
        $emCurso = collect(Tarefa::STATUS)->reject(
            fn ($label, $status) => in_array($status, Tarefa::STATUS_TERMINAIS, true)
        )->keys();

        // `toBase()` e não `DB::table('tarefas')`: a tarefa é apagada em modo
        // suave, e a consulta crua contaria as excluídas — o quadro voltaria a
        // mudar de assinatura para sempre depois da primeira exclusão. O
        // `toBase` aplica os escopos e só então desce ao construtor de consulta,
        // que é o que permite as três agregações numa viagem só.
        $doQuadro = fn () => Tarefa::whereIn('status', $emCurso)->toBase();

        $marcas = [$this->marcasDe($doQuadro())];

        // A assinatura olha as tabelas que mudam SEM tocar a linha da
        // tarefa: o par mora numa tabela à parte, e sem ele o quadro aberto de
        // outra pessoa nunca descobriria o selo novo — a assinatura continuaria
        // a mesma. A coluna que amarra é `tarefa_id`, como nas outras quatro.
        foreach (['tarefa_itens', 'tarefa_comentarios', 'tarefa_anexos', 'tarefa_eventos'] as $tabela) {
            $marcas[] = $this->marcasDe(
                DB::table($tabela)->whereIn('tarefa_id', $doQuadro()->select('id'))
            );
        }

        return md5(implode('|', $marcas));
    }

    /**
     * As três marcas de uma tabela, numa consulta só.
     *
     * Agregação pura, sem `GROUP BY`: é o que a mantém válida no MySQL do
     * staging, que roda com `ONLY_FULL_GROUP_BY`.
     *
     * `max()` de tabela vazia volta nulo, e o nulo faz parte da assinatura —
     * quadro sem tarefa nenhuma tem impressão digital como qualquer outro.
     */
    private function marcasDe(\Illuminate\Database\Query\Builder $consulta): string
    {
        $linha = $consulta
            ->selectRaw('count(*) as quantas, max(id) as maior, max(updated_at) as ultima')
            ->first();

        return $linha->quantas.':'.$linha->maior.':'.$linha->ultima;
    }

    /**
     * Tudo que o quadro precisa para ser desenhado, do cabeçalho aos cards.
     *
     * Está fora do `index` porque o quadro é redesenhado em DOIS momentos: ao
     * abrir a tela e a cada ação parcial, quando `_quadro` volta sozinho no
     * JSON para ser trocado sem recarregar a página (ver `respostaParcial`).
     * Deixar a montagem dentro do `index` obrigaria a segunda a recalcular os
     * mesmos números por conta — e a divergir do quadro de verdade no primeiro
     * contador que mudasse de regra.
     *
     * @return array<string, mixed>
     */
    private function dadosDoQuadro(Request $request): array
    {
        // O quadro é o trabalho EM CURSO: concluída e cancelada não têm coluna
        // (AC-082, AC-096) — encerrou, sai do quadro e passa a viver no
        // histórico (`historico()`), de onde também se reabre. Isso aposenta o
        // antigo recorte de 30 dias: não há mais o que recortar.
        //
        // A largura é o argumento mais fraco dos dois, e ficou mais fraco ainda
        // com a chegada de Em produção: as etapas em curso já são sete. O que
        // sustenta a regra é o outro — uma coluna existe para dizer quem está
        // segurando a tarefa, e ninguém segura o que já acabou.
        $emCurso = collect(Tarefa::STATUS)->reject(
            fn ($label, $status) => in_array($status, Tarefa::STATUS_TERMINAIS, true)
        );

        $filtros = $this->filtros($request);

        // `eventos` entra no eager load porque o card lê a etapa atual de cada
        // tarefa para o chip de tempo — sem isso é uma consulta por card.
        // `comentarios` porque o card mostra a pergunta em aberto e conta a
        // conversa; `anexos` porque ele conta os anexos; `itens` pelo "3/5".
        // `perguntaPara` entra porque a tarja de pergunta nomeia quem deve a
        // resposta — sem ele, cada card com conversa aberta faz a própria
        // consulta pelo nome. `criadoPor` pela linha "Criada por" do card,
        // pela mesma conta.
        //
        // Sem os AUTORES de comentário e de anexo: quem os nomeava era o modal,
        // e ele saiu daqui — agora é buscado no clique, com o próprio eager
        // load (ver `modal()`). Carregá-los aqui era trazer duas relações
        // inteiras por card para não imprimir nenhuma delas.
        // `subtarefas` entra com SELECT curto: o card só precisa contar quantas
        // são e quantas encerraram, e trazer título e detalhes de cada filha
        // multiplicaria o peso do quadro pela árvore inteira.
        $tarefas = Tarefa::with(['sistema', 'responsavel', 'interlocutor', 'criadoPor', 'eventos.apontado', 'comentarios', 'itens', 'perguntaPara', 'anexos',
            'subtarefas:id,tarefa_pai_id,status',
            // A mãe entra com SELECT curto: o card da filha só imprime o número
            // e o título dela, e trazer a linha inteira multiplicaria o peso do
            // quadro pela árvore.
            'pai:id,titulo'])
            ->whereIn('status', $emCurso->keys())
            // A aba Arquivadas (#208) é este mesmo quadro com o arquivo no
            // lugar do trabalho em curso: cada card na coluna de onde saiu, e
            // o modal, a conversa e os filtros de sempre — sem uma segunda
            // tela para manter igual a esta.
            ->when($filtros['situacao'] === 'arquivadas',
                fn ($q) => $q->arquivadas(),
                fn ($q) => $q->foraDoArquivo())
            ->tap(fn ($q) => $this->aplicarFiltros($q, $filtros))
            ->orderByDesc('created_at')
            ->get();

        $colunas = $emCurso->mapWithKeys(fn ($label, $status) => [
            $status => $this->ordenarColuna($tarefas->where('status', $status)->values()),
        ]);

        // A contagem da coluna é a do RECORTE, não a do quadro inteiro: com
        // filtro ligado, um selo dizendo 12 sobre três cards visíveis mediria
        // outra coisa que não o que está na tela.
        $etapas = $emCurso->map(function ($label, $status) use ($colunas, $filtros) {
            $daEtapa = $colunas[$status];

            // O WIP conta só o que ANDA: vaga ocupada por tarefa travada não é
            // trabalho em curso, e somá-la faria o limite acusar excesso
            // justamente quando o time está impedido de produzir.
            $andando = $daEtapa->reject->estaBloqueada()->count();
            // No arquivo não há trabalho andando: o limite ali acusaria
            // excesso de um time que nem está mexendo nessas tarefas.
            $limite = $filtros['situacao'] === 'arquivadas' ? null : (Tarefa::LIMITE_DE_WIP[$status] ?? null);

            return [
                'chave' => $status,
                'label' => $label,
                'cor' => Tarefa::corDaEtapa($status),
                'quantidade' => $daEtapa->count(),
                'andando' => $andando,
                'limite' => $limite,
                'acimaDoLimite' => $limite !== null && $andando > $limite,
                // Quantas ainda não foram triadas. A coluna Aberta é a fila de
                // triagem, mas o número aparece onde houver: tarefa sem
                // prioridade no meio do fluxo é a que ninguém vai priorizar.
                'aguardandoTriagem' => $daEtapa->where('prioridade', 'nao_definida')->count(),
            ];
        })->values()->all();

        // Quantas tarefas o quadro teria sem filtro nenhum: é o denominador do
        // "X de Y" do cabeçalho, o aviso de que há trabalho fora do recorte.
        $totalNoQuadro = Tarefa::whereIn('status', $emCurso->keys())
            ->when($filtros['situacao'] === 'arquivadas',
                fn ($q) => $q->arquivadas(),
                fn ($q) => $q->foraDoArquivo())
            ->count();

        // O contador da faixa de bloqueio. Ele mede o RECORTE, como os das
        // colunas: com filtro ligado, um número falando do quadro inteiro
        // apontaria para cards que não estão na tela.
        $totalBloqueadas = $tarefas->filter->estaBloqueada()->count();

        // Quantas esperam por VOCÊ. Diferente dos outros contadores, este mede
        // o quadro INTEIRO e não o recorte: ele é caixa de entrada, e uma caixa
        // de entrada que esconde mensagens porque há um filtro de sistema
        // ligado deixa de ser caixa de entrada. É também por isso que clicar
        // nele filtra em vez de rolar até o card.
        $esperandoVoce = Tarefa::whereIn('status', $emCurso->keys())
            ->foraDoArquivo()
            ->esperandoRespostaDe(auth()->id())
            ->count();

        $raias = $this->raias($request, $tarefas, $emCurso, $filtros);

        $chips = $this->chipsDoQuadro($request, $emCurso, $filtros, $esperandoVoce);

        $comoTabela = $this->raiaViraTabela($request, $raias, $filtros);

        $recortes = $this->filtrosAtivos($filtros);

        // Os endereços do cabeçalho do quadro saem daqui, e não de
        // `request()->fullUrlWithQuery()` dentro da partial (ver `linkDoQuadro`).
        $linkDoQuadro = fn (array $trocas) => $this->linkDoQuadro($request, $trocas);

        return compact(
            'tarefas', 'colunas', 'etapas', 'filtros', 'totalNoQuadro', 'totalBloqueadas',
            'esperandoVoce', 'chips', 'raias', 'comoTabela', 'recortes', 'linkDoQuadro',
        ) + $this->listasDeFiltro();
    }

    /**
     * O endereço do QUADRO com o recorte trocado.
     *
     * `request()->fullUrlWithQuery()` é o natural para isto e estava errado
     * aqui: ele parte da URL da REQUISIÇÃO CORRENTE, e o `_quadro` é desenhado
     * em três requisições diferentes. Ao abrir a tela ela é o próprio quadro e
     * tudo funciona; na resposta parcial de uma ação ela é a rota da AÇÃO, e o
     * ✕ da pílula de recorte nascia apontando para `/tarefas/5/mover` — clicar
     * depois de mover um card devolvia 405, porque a rota só aceita POST. Na
     * atualização automática ela é `/tarefas/atualizacoes`, e o mesmo clique
     * despejava o JSON do endpoint na tela.
     *
     * A base passa a ser a tela; o recorte continua viajando na query string,
     * que é o que chega no `fetch` das ações (`form.action + location.search`).
     * A `assinatura` fica de fora: ela é do transporte da atualização
     * automática, não do recorte, e seguiria colada em todo link do cabeçalho.
     *
     * @param  array<string, mixed>  $trocas
     */
    private function linkDoQuadro(Request $request, array $trocas): string
    {
        // Tirar o filtro de data leva as duas pontas do intervalo junto.
        $fora = array_key_exists('data', $trocas) ? ['assinatura', 'data_de', 'data_ate'] : ['assinatura'];

        return route('tarefas.index', array_merge(
            Arr::except($request->query(), $fora),
            $trocas,
        ));
    }

    /**
     * Os chips do cabeçalho do quadro.
     *
     * Eles são o que sobrou das duas faixas verticais de solto: aquelas faziam
     * duas coisas ao mesmo tempo — receber o card arrastado e mostrar as
     * contagens — e gastavam 132px de largura para isso, numa tela de seis
     * colunas onde largura é o recurso escasso. O gesto foi para os botões do
     * card; a contagem virou cabeçalho, que já existia.
     *
     * Cada chip é também um filtro, e clicar no que já está ligado desliga: sem
     * isso a única saída de um recorte seria o "Limpar" lá dos filtros, longe
     * de onde a pessoa clicou.
     *
     * As contagens são do QUADRO INTEIRO, não do recorte. Elas são fila de
     * trabalho: uma fila que encolhe porque há um filtro de sistema ligado
     * deixa de responder "quanto falta".
     *
     * @param  Collection<string, string>  $emCurso
     * @param  array<string, string>  $filtros
     * @return list<array<string, string>>
     */
    private function chipsDoQuadro(Request $request, $emCurso, array $filtros, int $esperandoVoce): array
    {
        $noQuadro = fn () => Tarefa::whereIn('status', $emCurso->keys())->foraDoArquivo();

        $chips = [
            // Primeiro e em destaque: é a caixa de entrada da pessoa. Sem ele,
            // saber que há uma pergunta dependia de olhar a coluna certa.
            [
                'chave' => 'esperando_mim', 'total' => $esperandoVoce,
                'label' => $esperandoVoce.' p/ você', 'icone' => 'duvida', 'cor' => 'pergunta',
                'title' => 'Perguntas esperando resposta sua',
                'fundo' => 'rgb(var(--pergunta) / 0.12)', 'fundoAtivo' => 'rgb(var(--pergunta) / 0.26)',
                'borda' => 'rgb(var(--pergunta) / 0.45)',
            ],
            [
                'chave' => 'travadas', 'total' => $noQuadro()->whereNotNull('bloqueado_em')->count(),
                'label' => null, 'icone' => 'cadeado-fechado', 'cor' => 'bloqueio',
                'title' => 'Tarefas travadas esperando alguém',
                'fundo' => 'var(--bloqueio-tint)', 'fundoAtivo' => 'rgb(var(--bloqueio) / 0.24)',
                'borda' => 'var(--bloqueio-line)',
            ],
            [
                // Já não é uma coluna, é um recorte de Em staging: a fila do
                // admin virou "quem já passou no teste e espera a tag"
                // (`scopeValidadaNoStaging`). O chip é o que sobrou dela como
                // sinal, e continua respondendo a mesma pergunta.
                'chave' => 'prontas', 'total' => $noQuadro()->validadaNoStaging()->count(),
                'label' => null, 'icone' => 'seta-cima', 'cor' => 'good',
                'title' => 'Fila do admin: validadas no staging, esperando a tag subir',
                'fundo' => 'var(--good-tint)', 'fundoAtivo' => 'rgb(var(--good) / 0.24)',
                'borda' => 'var(--good-line)',
            ],
            // As candidatas a arquivar (#208): paradas há um mês, ou há quinze
            // dias travadas ou esperando resposta. Só para quem triaga, que é
            // quem arquiva — e é sugestão, nunca arquivamento automático.
            // Neutro de propósito: não é alarme, é arrumação.
            ...(auth()->user()?->podeTriarTarefas() ? [[
                'chave' => 'para_arquivar', 'total' => Tarefa::candidatasAoArquivo()->count(),
                'label' => null, 'icone' => 'arquivo', 'cor' => 'ink-mute',
                'title' => 'Paradas há '.Tarefa::DIAS_ATE_SUGERIR_ARQUIVO.' dias (ou '
                    .Tarefa::DIAS_ATE_SUGERIR_ARQUIVO_SE_ESPERANDO.' travadas ou esperando resposta): candidatas a arquivar',
                'fundo' => 'var(--chip)', 'fundoAtivo' => 'var(--line)',
                'borda' => 'var(--btn-line)',
            ]] : []),
            // O único que não filtra o quadro: o que foi concluído hoje já saiu
            // dele. Ele leva ao Histórico, que é onde essas tarefas passaram a
            // viver — e por isso não tem estado "ligado".
            [
                'chave' => 'hoje', 'total' => $this->concluidasHoje(),
                'label' => null, 'icone' => 'check-circle', 'cor' => 'good',
                'title' => 'Foram para produção hoje · clique para abrir o histórico',
                'fundo' => 'var(--good-tint)', 'fundoAtivo' => 'var(--good-tint)',
                'borda' => 'var(--good-line)',
                'rota' => 'historico',
            ],
        ];

        $chips = array_map(function (array $chip) use ($request, $filtros) {
            $ligado = ($filtros['situacao'] ?? '') === $chip['chave'];

            return [
                'label' => $chip['label'] ?? $chip['total'].' '.match ($chip['chave']) {
                    'travadas' => 'travadas',
                    'prontas' => 'p/ subir',
                    'para_arquivar' => 'p/ arquivar',
                    'hoje' => 'hoje',
                },
                'icone' => $chip['icone'],
                'cor' => $chip['cor'],
                'title' => $ligado ? 'Mostrando só este recorte — clique para ver o quadro inteiro' : $chip['title'],
                'fundo' => $ligado ? $chip['fundoAtivo'] : $chip['fundo'],
                'borda' => $chip['borda'],
                'total' => $chip['total'],
                'ligado' => $ligado,
                'href' => ($chip['rota'] ?? null) === 'historico'
                    ? route('tarefas.historico')
                    : $this->linkDoQuadro($request, ['situacao' => $ligado ? null : $chip['chave']]),
            ];
        }, $chips);

        // Zerado some (decisão do dono em 03/12/2026, que troca a anterior de mostrar
        // sempre): ocupava o cabeçalho sem dizer nada. O ligado fica mesmo em zero,
        // porque é por ele que se volta ao quadro inteiro.
        return array_values(array_filter(
            $chips,
            fn (array $chip) => $chip['total'] > 0 || $chip['ligado'],
        ));
    }

    /**
     * Quantas foram para produção HOJE.
     *
     * "Hoje" e não "nas últimas 24h": o número é lido junto com a data do dia,
     * e uma janela deslizante faria o mesmo chip dizer valores diferentes de
     * manhã e à tarde sem nada ter acontecido.
     */
    private function concluidasHoje(): int
    {
        return Tarefa::where('status', 'concluida')
            ->whereHas('eventos', fn ($evento) => $evento
                ->where('para_status', 'concluida')
                ->whereDate('entrou_em', today()))
            ->count();
    }

    /**
     * O modal de UMA tarefa, buscado no clique.
     *
     * O quadro imprimia o modal de edição de todas as tarefas de uma vez, com
     * o formulário, a lista de conferência, os anexos e a conversa inteira de
     * cada uma — cerca de 45 KB por card. Medido em 14/08/2026, a tela pesava
     * 382 KB com cinco tarefas e 5,5 MB com cento e vinte: um custo que crescia
     * com o trabalho acumulado do time e era pago inteiro a cada abertura, para
     * mostrar no máximo um modal.
     *
     * Devolve a MESMA partial `_modais` de antes, com uma tarefa só. Reusá-la é
     * o que impede o modal buscado no clique de divergir do que o quadro
     * desenhava: um segundo molde seria uma cópia a manter, e a primeira
     * diferença apareceria como campo que some ao reabrir a tarefa.
     */
    public function modal(Request $request, Tarefa $tarefa)
    {
        $this->bloquearVisaoDaMatriz();

        $tarefa = Tarefa::with(self::RELACOES_DA_TAREFA_ABERTA)
            ->findOrFail($tarefa->id);

        return response()->view('tarefas._modais', [
            'tarefas' => collect([$tarefa]),
        ] + $this->listasDeFiltro());
    }

    /**
     * O texto que o painel de envio à revisão põe no "PR e commits" (#211).
     *
     * Uma viagem ao servidor quando o painel abre, e não um atributo em cada
     * card: o painel nasce do arrasto, do menu do card e do modal, e só a
     * rota serve os três pelo mesmo caminho. Embutir no card pediria carregar
     * as referências de TODAS as tarefas do quadro para usar a de uma, numa
     * tela que já foi medida e emagrecida (ver `modal`).
     */
    public function prCommitsSugeridos(Tarefa $tarefa)
    {
        $this->bloquearVisaoDaMatriz();

        return response()->json(['texto' => $tarefa->sugestaoDePrCommits()]);
    }

    public function store(Request $request, TarefaService $tarefas)
    {
        $this->bloquearVisaoDaMatriz();

        // O formulário de tarefa nova pergunta quem pediu e o que se combinou com
        // o cliente (T-715), e quem foi perguntado responde. O campo vai no envio
        // mesmo vazio, e é ele que diz que a pergunta foi feita: a subtarefa, o
        // vigia de logs e o agente não a recebem, e para eles nada disto é exigido.
        $perguntou = $request->has('pedido_por');

        $request->validate([
            'pedido_por' => [Rule::requiredIf($perguntou && $request->input('tipo') !== 'bug')],
            'combinado' => [Rule::requiredIf($perguntou), 'nullable', 'in:nao,sim'],
            'combinado_para' => 'required_if:combinado,sim',
            'resumo' => [Rule::requiredIf($perguntou)],
            'sistema_id' => [Rule::requiredIf($perguntou && in_array($request->input('tipo'), Tarefa::TIPOS_COM_PORTOES, true))],
        ], [
            'pedido_por.required' => 'Diga quem pediu a tarefa.',
            'combinado.required' => 'Diga se há prazo combinado com o cliente.',
            'combinado_para.required_if' => 'Informe a data combinada com o cliente.',
            'resumo.required' => 'Explique o que precisa ser feito.',
            'sistema_id.required' => 'Escolha o sistema.',
        ]);

        $data = $request->validate([
            'titulo' => 'required|string|max:255',
            // Sem regra aqui, o resumo digitado no modal era descartado em
            // silêncio: `validate()` devolve só o que validou, e o que não tem
            // regra não chega ao `create`. `max:500` acompanha a coluna, que é
            // `varchar(500)` — e o `maxlength` do textarea.
            'resumo' => 'nullable|string|max:500',
            // Obrigatório desde o segundo ajuste da #204 — mas a recusa é do
            // `TarefaService`, e não um `required` aqui: o `criar_tarefa` do MCP
            // precisa dizer a mesma frase, e a mensagem padrão do Laravel ("The
            // tipo field is required") não diz quais tipos existem.
            'tipo' => 'nullable|in:'.implode(',', array_keys(Tarefa::TIPOS)),
            // O relato do Bug (#204). Só o formato aqui: quem e quando são
            // exigidos pelo `TarefaService`, que fala a mesma frase para o MCP.
            ...TarefaService::REGRAS_DO_RELATO,
            'sistema_id' => 'nullable|exists:sistemas,id',
            'responsavel_id' => 'nullable|exists:users,id',
            // Nunca obrigatória: quem não triaga não tem o campo, e exigi-la
            // aqui faria a tela funcionar e a rota dizer não. (A criação rápida
            // do pé da coluna também não a mandava; hoje ela só abre este
            // formulário com o título preenchido — #204.)
            'prioridade' => 'nullable|in:'.implode(',', array_keys(Tarefa::PRIORIDADES)),
            // Prazo: da triagem OU do RESPONSÁVEL da tarefa, que combina a
            // própria data de entrega. `semTriagemDeQuemNaoTriaga` descarta o de
            // quem não é nenhum dos dois, mesmo em envio forjado. `nullable`
            // porque apagar o prazo é legítimo — a data combinada pode cair.
            'prazo' => 'nullable|date',
            ...TarefaService::REGRAS_DO_COMBINADO,
            // A criação rápida do pé da coluna DECLARA onde nasce — hoje pelo
            // campo escondido do formulário completo, que ela abre. Sem isso, o
            // `booted` decidia pela presença de responsável e o card criado no
            // Backlog aparecia em Aberta — o controle prometia um lugar e
            // entregava outro. Só as duas colunas de fila são destino válido:
            // criar direto em Em revisão pularia o trabalho.
            'status' => 'nullable|in:aberta,backlog',

            // O checklist entra JUNTO com a tarefa, pelo mesmo argumento dos
            // anexos logo abaixo: os passos costumam estar na cabeça de quem
            // abre a tarefa, e "salve primeiro, liste depois" é o segundo
            // gesto que se deixa para depois. `nullable` no item porque o
            // campo de novo item viaja no array mesmo vazio.
            'itens' => 'nullable|array',
            'itens.*' => 'nullable|string|max:255',

            // O vínculo entra JUNTO pelo mesmo argumento do checklist e dos
            // anexos: quase toda tarefa nasce ao lado de outra — o defeito que
            // voltou, o pedido que se desdobrou —, e a tarefa irmã está na
            // cabeça de quem abre, não de quem reabre meia hora depois.
            //
            // `string` e não `exists:tarefas,id` porque o que chega é o que se
            // digitou ("#412", "412 — Corrigir importação"): quem extrai o
            // número é `idDaTarefaDigitada`, e a tarefa inexistente é ignorada
            // em silêncio aqui — recusar a CRIAÇÃO inteira por causa de um
            // número errado custaria o título, o checklist e os anexos já
            // preenchidos, que é caro demais para um vínculo que a pessoa pode
            // refazer com a tarefa aberta.
            // A mãe da subtarefa, quando o formulário veio da seção de uma
            // tarefa. `exists` e não só `integer`: o campo é escondido, e
            // escondido não quer dizer confiável.
            'tarefa_pai_id' => 'nullable|exists:tarefas,id',

            // O compromisso da Agenda que esta tarefa converte (#204): o
            // "Virar tarefa" abre este formulário em vez de criar direto.
            'compromisso_id' => 'nullable|exists:compromissos,id',

            // A prova entra JUNTO com a tarefa (AC-234). Até aqui ela só entrava
            // depois, com a tarefa aberta — e quem abre uma tarefa a partir de
            // um print acabava descrevendo por escrito o que já tinha na tela,
            // porque o segundo gesto é fácil de deixar para depois.
            ...$this->regrasDeAnexo(obrigatorio: false),
        ], $this->recadosDeAnexo());

        // Conta VixCard: só produto, mãe e compromisso dela (acesso-vixcard, FR-002).
        \App\Models\Scopes\EscopoVixcard::conferir($data, exigeSistema: true);

        if ($perguntou) {
            // No bug, quem foi afetado já foi dito no relato: não se pergunta duas vezes.
            $data['pedido_por'] = ($data['tipo'] ?? null) === 'bug' ? ($data['defeito_quem'] ?? null) : $data['pedido_por'];
            // Data escrita e depois trocada por "sem prazo" não é combinado.
            $data['combinado_para'] = $request->input('combinado') === 'sim' ? $data['combinado_para'] : null;
        }

        // Fora do `$data` antes de qualquer outra coisa: ele vira `where()` na
        // busca por reenvio e `create()` logo em seguida, e nenhum dos dois sabe
        // o que fazer com um arquivo — o primeiro compararia `UploadedFile` com
        // coluna e o segundo tentaria gravá-lo numa tarefa.
        $arquivos = Arr::pull($data, 'anexos', []);

        // O checklist sai pelo mesmo motivo: item não é coluna de `tarefas`, e
        // tanto o `where()` do reenvio quanto o `create()` tropeçariam no array.
        $itens = Arr::pull($data, 'itens', []);

        // A mãe sai do `$data` pelo mesmo motivo, e por mais um: ela não é
        // `fillable`. Ficasse ali, o `create()` a ignoraria em silêncio e a
        // subtarefa nasceria solta — e a trava de reenvio compararia uma coluna
        // que o formulário comum nem manda.
        $paiId = Arr::pull($data, 'tarefa_pai_id');

        // O compromisso também não é coluna de `tarefas`: o vínculo mora nele.
        $compromissoId = Arr::pull($data, 'compromisso_id');

        // O que vem depois da validação — padrões, régua de triagem, trava de
        // reenvio, checklist, mãe e aviso — mora no `TarefaService`: a tarefa
        // também nasce pelo servidor MCP, e as duas portas precisam gerar o
        // mesmo card. Null é o clique duplo, e não há nada a gravar de novo.
        //
        // Os arquivos entram só quando a tarefa nasceu, pelo mesmo motivo: no
        // clique duplo os dois envios carregam os mesmos anexos, e gravá-los
        // fora da trava deixaria o print duplicado na tarefa preservada.
        $tarefa = $tarefas->criar($data, $request->user(), $itens, $paiId);

        if ($tarefa) {
            $this->gravarAnexos($arquivos, $tarefa);

            // Só o compromisso ainda solto: se outra conversão chegou antes, o
            // vínculo de um para um fica com ela, e esta tarefa nasce sem ele.
            if ($compromissoId && $this->podeVirarCompromisso($request)) {
                Compromisso::whereKey($compromissoId)->whereNull('tarefa_id')
                    ->update(['tarefa_id' => $tarefa->id]);
            }
        }

        return $this->voltarParaOQuadro($request, 'Tarefa criada.', fecharModal: 'nova-tarefa', mudouOConjunto: true, limparModal: true);
    }

    /**
     * As raias do quadro: o mesmo quadro, quebrado em faixas.
     *
     * Uma raia não é um filtro — o filtro esconde, a raia mostra tudo separado.
     * A pergunta que ela responde é de distribuição ("quem está com o quê",
     * "onde cada sistema está travado"), e essa pergunta some quando se olha
     * coluna por coluna com todo mundo misturado.
     *
     * `nenhuma` devolve uma faixa só, sem título: é o quadro de sempre, e a
     * tela não precisa perguntar se há raias para saber o que desenhar dentro
     * de cada coluna. `agrupado` é o que a tela lê para decidir entre empilhar
     * faixas e desenhar o quadro plano — ele é falso também quando o filtro
     * fixa a dimensão da própria raia (AC-353), com o `modo` preservado.
     *
     * @param  Collection<int, Tarefa>  $tarefas
     * @param  Collection<string, string>  $emCurso
     * @param  array<string, string>  $filtros
     * @return array{modo: string, agrupado: bool, faixas: array<int, array<string, mixed>>}
     */
    /**
     * A raia com filtro deixa de ser grade e vira tabela.
     *
     * Raia é uma grade de DUAS dimensões: pessoas na vertical, seis etapas na
     * horizontal. Sem filtro ela se paga — é o retrato do time. Com filtro, não:
     * o recorte esvazia as células e o custo de layout de cada faixa continua
     * inteiro (6 × 272px de largura, 180px de altura mínima), então sobra rolar
     * nos dois eixos atrás de meia dúzia de tarefas espalhadas em célula vazia.
     *
     * Encolher a coluna vazia não resolve: o que sobra é a dimensão a mais, não
     * a largura dela. A tabela tira uma — a etapa vira coluna do registro.
     *
     * `?vista=quadro` devolve a grade sem tirar o filtro: trocar o layout de
     * alguém sem deixar como voltar é decidir por ela (AC-256).
     *
     * @param  array<string, mixed>  $raias
     * @param  array<string, string>  $filtros
     */
    private function raiaViraTabela(Request $request, array $raias, array $filtros): bool
    {
        // Raia que o filtro esvaziou (`agrupado` falso) também não vira tabela:
        // a tabela existe para tirar a dimensão a mais, e ali ela já saiu — o
        // que se desenha é o quadro plano de sempre (AC-353).
        if (! $raias['agrupado']) {
            return false;
        }

        if ($this->textoDaQuery($request, 'vista') === 'quadro') {
            return false;
        }

        // Qualquer recorte conta, inclusive a busca: procurar uma tarefa
        // específica é justamente quando a grade mais atrapalha. Prioridade é
        // lista, e lista vazia é a mesma coisa que o texto vazio dos demais.
        return collect($filtros)->contains(fn ($valor) => $valor !== '' && $valor !== []);
    }

    private function raias(Request $request, $tarefas, $emCurso, array $filtros): array
    {
        $modo = $this->textoDaQuery($request, 'raias');
        $modo = in_array($modo, ['responsavel', 'sistema'], true) ? $modo : 'nenhuma';

        // O filtro que aponta a dimensão da PRÓPRIA raia esvazia o agrupamento:
        // com um responsável escolhido, a raia por responsável teria uma faixa
        // só, cujo cabeçalho repetiria o que o filtro acabou de dizer (AC-353).
        // Nesse caso o quadro volta a ser plano — mas o MODO fica: é ele que
        // mantém o controle segmentado marcado e viaja no campo escondido do
        // formulário, para as faixas voltarem quando o recorte abrir de novo.
        // "Nenhum" (`sem`) também fixa: a faixa única seria "Sem responsável".
        $fixadaPeloFiltro = ($modo === 'responsavel' && $filtros['responsavel'] !== '')
            || ($modo === 'sistema' && $filtros['sistema'] !== '');

        if ($modo === 'nenhuma' || $fixadaPeloFiltro) {
            // A VOLTA do quadro fixado é a pílula do recorte (AC-355): tirar
            // a da pessoa/do sistema devolve as faixas. Por isso não há campo
            // próprio aqui — quem anuncia e desmonta o recorte é uma coisa só.
            return ['modo' => $modo, 'agrupado' => false, 'faixas' => [[
                'chave' => 'todas',
                'titulo' => null,
                'colunas' => $emCurso->mapWithKeys(fn ($label, $status) => [
                    $status => $this->ordenarColuna($tarefas->where('status', $status)->values()),
                ]),
                'sobrecarga' => false,
            ]]];
        }

        // "Sem responsável"/"Sem sistema" é raia de verdade, e a ÚLTIMA: ela é
        // uma pergunta em aberto ("de quem isto vai ser?"), não um grupo — e no
        // meio da lista ela se leria como só mais uma pessoa.
        $agrupadas = $tarefas->groupBy(fn (Tarefa $tarefa) => $modo === 'responsavel'
            ? ($tarefa->responsavel?->name ?? "\u{FFFF}Sem responsável")
            : ($tarefa->sistema?->nome ?? "\u{FFFF}Sem sistema"))
            ->sortKeys();

        $faixas = $agrupadas->map(function ($daFaixa, $titulo) use ($emCurso, $modo) {
            $colunas = $emCurso->mapWithKeys(fn ($label, $status) => [
                $status => $this->ordenarColuna($daFaixa->where('status', $status)->values()),
            ]);

            return [
                'chave' => $titulo,
                'titulo' => ltrim($titulo, "\u{FFFF}"),
                // O endereço da faixa: o valor que o filtro da MESMA dimensão
                // recebe para mostrar só ela. É o que faz do cabeçalho uma
                // porta — clicar nele aplica o filtro e cai no quadro plano do
                // AC-353. `sem` é o mesmo "Nenhum" que o select de filtro usa.
                'filtro' => (string) ($modo === 'responsavel'
                    ? ($daFaixa->first()->responsavel_id ?? 'sem')
                    : ($daFaixa->first()->sistema_id ?? 'sem')),
                'colunas' => $colunas,
                // Mais de duas em andamento é o selo de quem pegou trabalho
                // demais. Vale só nas raias de pessoa: sistema com cinco
                // tarefas andando é projeto grande, não sobrecarga de ninguém.
                'sobrecarga' => $modo === 'responsavel'
                    && $colunas['em_desenvolvimento']->reject->estaBloqueada()->count() > 2,
            ];
        })->values()->all();

        return ['modo' => $modo, 'agrupado' => true, 'faixas' => $faixas];
    }

    /**
     * Os filtros ligados, nomeados — as pílulas do cabeçalho do quadro.
     *
     * O select guarda o valor, mas não o ANUNCIA: com pessoa+sistema ligados
     * a tela só contava "X de Y tarefas", e descobrir O QUÊ exigia correr os
     * selects um a um (pedido do dono em 16/08/2026). Cada pílula tira só o
     * próprio filtro — no quadro fixado da raia (AC-353), tirar a pílula da
     * pessoa É a volta às faixas.
     *
     * `situacao` fica de fora: os chips de contagem do cabeçalho já são o
     * estado dela — acendem quando ligada — e uma pílula repetiria o aviso.
     *
     * Os nomes vêm por id, não da lista de tarefas: o recorte pode estar
     * VAZIO e ainda assim precisa ser nomeado. O fallback cobre id inventado
     * na URL — o filtro não acha nada, mas a pílula continua oferecendo a
     * saída.
     *
     * @param  array<string, string|list<string>>  $filtros
     * @return list<array{parametro: string, rotulo: string, valor?: ?list<string>}>
     */
    private function filtrosAtivos(array $filtros): array
    {
        $rotulos = [
            'busca' => fn (string $valor) => '“'.$valor.'”',
            'sistema' => fn (string $valor) => $valor === 'sem'
                ? 'Sem sistema'
                : (Sistema::find($valor)?->nome ?? 'este sistema'),
            'responsavel' => fn (string $valor) => $valor === 'sem'
                ? 'Sem responsável'
                : (User::find($valor)?->name ?? 'este responsável'),
            'tipo' => fn (string $valor) => Tarefa::TIPOS[$valor] ?? $valor,
            'origem' => fn (string $valor) => Tarefa::ORIGENS[$valor] ?? $valor,
            'data' => fn () => FiltroDeData::rotulo($filtros),
        ];

        $pilulas = collect($rotulos)
            ->filter(fn ($rotulo, $campo) => ($filtros[$campo] ?? '') !== '')
            ->map(fn ($rotulo, $campo) => ['parametro' => $campo, 'rotulo' => $rotulo($filtros[$campo])])
            ->values();

        // Prioridade aceita mais de uma ao mesmo tempo, então é uma pílula POR
        // PRIORIDADE ligada, e não uma para o campo: o ✕ de cada uma tira só
        // ela. `valor` é o que sobra do campo depois do clique — nulo quando
        // não sobra nada, para o parâmetro sair da URL em vez de ficar vazio.
        foreach ($filtros['prioridade'] as $valor) {
            $restantes = array_values(array_diff($filtros['prioridade'], [$valor]));

            $pilulas->push([
                'parametro' => 'prioridade',
                'rotulo' => 'Prioridade '.mb_strtolower(Tarefa::PRIORIDADES[$valor] ?? $valor),
                'valor' => $restantes === [] ? null : $restantes,
            ]);
        }

        return $pilulas->all();
    }


    public function update(Request $request, Tarefa $tarefa, TarefaService $tarefas)
    {
        $this->bloquearVisaoDaMatriz();

        // A tarefa aberta manda só o dado que mudou, e continua aberta.
        $noLugar = $request->boolean('no_lugar');

        $data = $request->validate([
            'titulo' => ($noLugar ? 'sometimes|' : '').'required|string|max:255',
            // Chave AUSENTE no envio mantém o resumo gravado (é o caso de
            // qualquer formulário que não tenha o campo); chave presente e
            // vazia o apaga, que é o que quem limpou o textarea pediu — o
            // `ConvertEmptyStringsToNull` faz o '' virar null antes daqui.
            'resumo' => 'nullable|string|max:500',
            'tipo' => 'nullable|in:'.implode(',', array_keys(Tarefa::TIPOS)),
            // O relato do Bug (#204). Só o formato aqui: quem e quando são
            // exigidos pelo `TarefaService`, que fala a mesma frase para o MCP.
            ...TarefaService::REGRAS_DO_RELATO,
            'sistema_id' => 'nullable|exists:sistemas,id',
            'responsavel_id' => 'nullable|exists:users,id',
            // Nunca obrigatória: quem não triaga não tem o campo, e exigi-la
            // aqui faria a tela funcionar e a rota dizer não. (A criação rápida
            // do pé da coluna também não a mandava; hoje ela só abre este
            // formulário com o título preenchido — #204.)
            'prioridade' => 'nullable|in:'.implode(',', array_keys(Tarefa::PRIORIDADES)),
            // Prazo: da triagem OU do RESPONSÁVEL da tarefa, que combina a
            // própria data de entrega. `semTriagemDeQuemNaoTriaga` descarta o de
            // quem não é nenhum dos dois, mesmo em envio forjado. `nullable`
            // porque apagar o prazo é legítimo — a data combinada pode cair.
            'prazo' => 'nullable|date',
            ...TarefaService::REGRAS_DO_COMBINADO,
            // Quem não vê o link não recebe nem a recusa: ela contaria que o campo existe.
            ...($request->user()->veConversasDoT3() ? TarefaService::REGRAS_DA_CONVERSA_T3 : []),
            'comentario' => 'nullable|string|max:4000',
        ], ['conversa_t3.*' => TarefaService::RECUSA_DA_CONVERSA_T3]);

        // O comentário viaja no mesmo envio do cadastro (US-049): um botão só
        // no modal, e nada de decidir entre "Salvar" e "Comentar" para o que,
        // para quem edita, é uma passada só na tarefa. Campo em branco não
        // publica nada — é o caso comum de quem abriu o modal só para trocar o
        // responsável.
        // Conta VixCard: não leva a tarefa para fora dos produtos dela (FR-002).
        \App\Models\Scopes\EscopoVixcard::conferir($data);

        $comentario = trim($data['comentario'] ?? '');
        unset($data['comentario']);

        // O que a edição FAZ — manter o que a triagem decidiu, gravar, mover
        // junto com o responsável e avisar quem ganhou a tarefa — mora no
        // `TarefaService`: o servidor MCP também edita, e as duas portas
        // precisam dar no mesmo card.
        $etapaNova = $tarefas->atualizar($tarefa, $data, $request->user());

        if ($comentario !== '' && ! $this->reenvioDoMesmoComentario($tarefa, $comentario)) {
            $tarefas->comentar($tarefa, $comentario, $request->user());
        }

        // Sem "Tarefa atualizada" a cada clique: o dado novo já está na tela. O
        // que não se vê dali é a tarefa ter mudado de coluna.
        if ($noLugar) {
            return $this->voltarParaOQuadro(
                $request,
                $etapaNova ? 'Movida para '.Tarefa::STATUS[$etapaNova].'.' : null,
                tarefa: $tarefa,
                regioes: ['formulario'],
            );
        }

        $aviso = ['Tarefa atualizada.'];

        if ($etapaNova) {
            $aviso[] = 'Movida para '.Tarefa::STATUS[$etapaNova].'.';
        }

        if ($comentario !== '') {
            $aviso[] = 'Comentário publicado.';
        }

        return $this->voltarParaOQuadro(
            $request,
            implode(' ', $aviso),
            fecharModal: 'editar-tarefa-'.$tarefa->id,
            tarefa: $tarefa,
            // A conversa volta porque o Salvar PUBLICA o comentário escrito no
            // campo: sem ela, reabrir a tarefa não mostraria a frase que acabou
            // de ser gravada.
            regioes: self::PEDACOS_DA_VEZ,
        );
    }

    /**
     * O mesmo comentário, do mesmo autor, publicado há instantes.
     *
     * Salvar é um clique só na intenção, mas o clique duplo manda dois envios
     * — e o cadastro aguenta ser regravado igual, enquanto o comentário é
     * linha nova a cada vez. O botão se tranca no primeiro envio
     * (`_form.blade.php`), e isto é a rede embaixo dele: vale quando o JS não
     * roda e quando o "voltar" do navegador reenvia o formulário.
     *
     * A janela é curta de propósito. Ela existe para desfazer um acidente de
     * um segundo, não para proibir alguém de repetir a mesma frase mais tarde
     * — e repetir a mesma frase no MESMO minuto é sempre o acidente.
     */
    private function reenvioDoMesmoComentario(Tarefa $tarefa, string $corpo): bool
    {
        return $tarefa->comentarios()
            ->where('autor_id', auth()->id())
            ->where('corpo', $corpo)
            ->where('created_at', '>=', now()->subMinute())
            ->exists();
    }

    public function mover(Request $request, Tarefa $tarefa, FluxoTarefaService $fluxo)
    {
        $this->bloquearVisaoDaMatriz();

        // Autorização, e não regra de fluxo: o `FluxoTarefaService` responde
        // por onde a tarefa PODE andar, e não tem — nem deve ter — noção de
        // quem está pedindo. A recusa sai com o motivo dito, porque "não
        // permitido" sem dizer de quem é a tarefa manda a pessoa adivinhar.
        if ($impedimento = $tarefa->motivoParaNaoMover(auth()->user())) {
            return $this->voltarParaOQuadro($request, $impedimento, 'critico');
        }

        // Duas pessoas movendo o mesmo card: o segundo envio ganhava em
        // silêncio, e quem moveu primeiro só descobria ao recarregar — se
        // recarregasse. O formulário manda a etapa que o card TINHA na tela, e
        // a divergência vira recusa em vez de sobrescrita.
        //
        // A conferência é opcional (`nullable`) porque nem todo caminho tem
        // como saber a etapa de origem — e uma guarda que recusa envio sem o
        // campo transformaria concorrência, que é rara, em falha comum.
        $deStatus = $request->input('de_status');

        if ($deStatus && $deStatus !== $tarefa->status) {
            return $this->voltarParaOQuadro($request, 'Alguém já moveu esta tarefa para '
                .Tarefa::rotuloDaEtapa($tarefa->status).'. Confira o quadro antes de mover de novo.', 'critico');
        }

        // As notas seguem opcionais AQUI de propósito, mesmo depois de o
        // `required` do textarea (`_mover.blade.php`) se revelar a única trava
        // de verdade: quem manda uma conclusão sem elas não passa mais, mas é o
        // motor do fluxo que recusa, e com a frase que explica o porquê. Um
        // `required` nesta lista responderia "o campo notas é obrigatório" a
        // quem tentou concluir uma tarefa que sequer chegou em Em testes.
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', array_keys(Tarefa::STATUS)),
            'de_status' => 'nullable|string',
            'motivo' => 'nullable|string',
            'relatorio_aprovado' => 'nullable|boolean',
            'relatorio_notas' => 'nullable|string',
            'versao_producao' => 'nullable|string|max:60',
            // Quem revisa / quem testa (US-087): opcional, e só as entradas
            // nos portões de exame o usam — o motor ignora no resto.
            'interlocutor_id' => 'nullable|exists:users,id',
            // A entrega para a revisão (#210). Opcionais AQUI pelo mesmo
            // motivo das notas: quem cobra é o motor, com a frase que diz o
            // que falta — e só na passagem da bancada para a revisão.
            'o_que_foi_feito' => 'nullable|string|max:5000',
            'como_testar' => 'nullable|string|max:5000',
            'pr_commits' => 'nullable|string|max:2000',
            // A coluna de destino inteira, quando o arrasto mirou um lugar
            // nela (`ordemDoVao`, no quadro). Mudar de etapa e escolher o
            // lugar na fila eram dois gestos, e o segundo só existia DENTRO da
            // coluna: quem arrastava do Backlog para o terceiro lugar de Em
            // andamento via o card cair onde a régua automática mandasse.
            // Viaja no mesmo envio do movimento porque é o mesmo gesto — dois
            // envios fariam o quadro assentar na ordem automática e só depois
            // pular para a escolhida.
            'ordem' => 'nullable|array',
            'ordem.*' => 'integer',
            // As imagens da devolução para correção. SÓ figura, ao contrário
            // do anexo da tarefa aberta: o painel pede o print do que
            // reprovou, e log e planilha continuam entrando pela tarefa, onde
            // há espaço para dizer do que se trata. Os tetos são os mesmos
            // dos anexos (`regrasDeAnexo`) — quem manda neles é o PHP de
            // produção, não o formulário.
            'anexos' => 'nullable|array|max:3',
            'anexos.*' => 'required|file|mimes:'.implode(',', TarefaAnexo::EXTENSOES_DE_IMAGEM).'|max:12288',
        ], [
            'anexos.*.mimes' => 'A devolução aceita imagem — JPG, PNG, GIF ou WebP.',
            'anexos.*.max' => 'Cada imagem precisa ter até 12 MB.',
            'anexos.max' => 'Até três imagens por devolução.',
        ]);

        // Encerrar deixou de ser a mesma permissão que mover: quem confere no
        // ar registra o veredito, e quem organiza o quadro é que dá a tarefa por
        // entregue. A frase mora no modelo, ao lado do impedimento de mover,
        // porque o menu do card já deixa de OFERECER o destino com base nela —
        // e as duas respostas não podem divergir.
        //
        // Depois do `validate()` porque depende do destino pedido, e não da
        // tarefa: mover esta tarefa continua permitido, encerrá-la é que não.
        //
        // O MAPA responde primeiro. Quem tenta encerrar de uma etapa que não
        // chega a Concluída está errando o caminho, não a permissão, e ouvir
        // "só quem faz triagem encerra" no lugar de "transição inválida"
        // mandaria a pessoa pedir um acesso que não resolveria nada.
        if ($data['status'] === 'concluida'
            && in_array('concluida', FluxoTarefaService::transicoesDe($tarefa), true)
            && ($impedimento = $tarefa->motivoParaNaoConcluir(auth()->user()))) {
            return $this->voltarParaOQuadro($request, $impedimento, 'critico');
        }

        // A confirmação de "Em staging → Em produção" carrega o carimbo da
        // validação (ASM-033): registra o relatório antes de checar a transição,
        // para que a validação feita agora já libere o mesmo movimento. O
        // relatório se prende sozinho ao evento AINDA ABERTO, que neste instante
        // é o do staging — é dessa passagem que ele fala.
        //
        // Mudou de destino junto com o portão: ele guardava a entrada na fila do
        // admin, e agora guarda a subida da tag. O texto é opcional e o carimbo
        // não — o que precisa estar registrado antes de o código ir para o ar é
        // que alguém validou, e a nota é o detalhe de como.
        //
        // Com testador apontado no staging, o carimbo de quem move não entra:
        // é o veredito DELE que libera a subida. Se ele já aprovou pelo botão,
        // o movimento segue sem o carimbo — gravá-lo passaria por cima do
        // veredito dele, porque vale o relatório mais recente. Se não aprovou,
        // a recusa diz quem falta, em vez do genérico "valide o staging".
        $carimboDeOutro = $data['status'] === 'em_producao' && $request->has('relatorio_aprovado')
            ? $tarefa->motivoParaNaoValidar($request->user())
            : null;

        if ($carimboDeOutro && ! $tarefa->testeDestaPassagem()?->aprovado) {
            return $this->voltarParaOQuadro($request, $carimboDeOutro, 'critico');
        }

        if ($data['status'] === 'em_producao' && $request->has('relatorio_aprovado') && ! $carimboDeOutro) {
            TarefaRelatorioTeste::create([
                'tarefa_id' => $tarefa->id,
                // Quem carimbou. O carimbo do painel é a validação de quem
                // move afirmando ter testado — e agora que o relatório tem
                // assinatura, deixá-la vazia aqui faria só o teste registrado
                // pelo card dizer quem foi.
                'user_id' => auth()->id(),
                'aprovado' => $request->boolean('relatorio_aprovado'),
                'notas' => $data['relatorio_notas'] ?? null,
            ]);

            // O mesmo aviso do botão de testar (AC-307): o veredito é o mesmo
            // fato pelas duas portas, e o responsável não deveria descobri-lo
            // só quando ele entra pela outra.
            $fluxo->avisarTesteRegistrado($tarefa, $request->user(), $request->boolean('relatorio_aprovado'));
        }

        try {
            // Quem faz triagem move livre (US-079): o mapa do fluxo não o
            // recusa. As exigências de chegada continuam no motor, valendo
            // para todos — livre é sobre a ordem das etapas, não sobre a
            // informação que cada chegada registra.
            $fluxo->mover($tarefa, $data['status'], [
                'motivo' => $data['motivo'] ?? null,
                'versao_producao' => $data['versao_producao'] ?? null,
                'interlocutor_id' => $data['interlocutor_id'] ?? null,
                'o_que_foi_feito' => $data['o_que_foi_feito'] ?? null,
                'como_testar' => $data['como_testar'] ?? null,
                'pr_commits' => $data['pr_commits'] ?? null,
            ], livre: (bool) $request->user()?->podeTriarTarefas());
        } catch (\RuntimeException $e) {
            return $this->voltarParaOQuadro($request, $e->getMessage(), 'critico');
        }

        // A posição na coluna de destino, DEPOIS de o motor aceitar: gravada
        // antes, uma transição recusada deixaria a coluna reordenada por um
        // movimento que não aconteceu. O motor zera a `ordem` de quem muda de
        // etapa (`FluxoTarefaService::mover`), então o que se grava aqui é a
        // primeira posição que este card tem na coluna nova.
        //
        // A capacidade é a mesma de posicionar pela rota própria: mover é de
        // quem toca a tarefa, mas ORGANIZAR a fila alheia é de quem triaga.
        if (! empty($data['ordem']) && auth()->user()?->podeTriarTarefas()) {
            $this->regravarOrdemDaColuna($data['status'], $data['ordem']);
        }

        // A imagem da devolução só toca o disco DEPOIS de o motor aceitar o
        // movimento: gravada antes, a recusa — transição inválida, motivo
        // vazio — deixaria no disco o print de uma devolução que não
        // aconteceu, e anexo órfão não dá erro nenhum até virar disco cheio.
        if ($request->hasFile('anexos')) {
            $anexados = $this->gravarAnexos($request->file('anexos'), $tarefa);

            // O vínculo é o que faz o banner de retorno mostrar ESTAS imagens
            // ao lado do motivo. Só quando o movimento carimbou retorno: num
            // movimento comum não há tarja a que prendê-las, e elas ficam o
            // que já são — anexos da tarefa.
            if ($tarefa->temRetorno()) {
                $tarefa->forceFill(['retorno_anexo_ids' => $anexados->pluck('id')->all()])->save();
            }
        }

        // Volta para a tela de onde veio, e não para o quadro cru: com filtro
        // ligado, mover um card devolvia o quadro inteiro e o recorte se
        // perdia a cada arrasto. O mesmo vale para o "Reabrir" do histórico,
        // que agora não abandona a página nem a busca em que se estava.
        //
        // Sem aviso no sucesso: o card aparecendo na coluna nova já é a
        // confirmação, e o toast só repetia o que a tela acabou de mostrar,
        // a cada arrasto. As recusas continuam falando — são elas que
        // explicam o card que NÃO andou.
        return $this->voltarParaOQuadro(
            $request,
            mudouOConjunto: in_array($data['status'], Tarefa::STATUS_TERMINAIS, true),
        );
    }

    /**
     * Registra o veredito de um portão de exame — staging ou produção — sem
     * mover o card.
     *
     * Não passa por `motivoParaNaoMover` de propósito, como perguntar e
     * bloquear: quem testa normalmente NÃO é o responsável pela tarefa, e
     * travar o registro não impediria o teste — impediria de REGISTRÁ-LO, e o
     * quadro passaria a depender de quem move relatar o teste dos outros.
     *
     * É por aqui, e só por aqui, que o carimbo da produção entra: o painel da
     * conclusão não o oferece, senão quem encerra carimbaria por si mesmo.
     */
    public function testar(Request $request, Tarefa $tarefa, FluxoTarefaService $fluxo)
    {
        $this->bloquearVisaoDaMatriz();

        $data = $request->validate([
            'aprovado' => 'required|boolean',
            'notas' => 'nullable|string|max:2000',
        ]);

        try {
            $fluxo->registrarVeredito(
                $tarefa,
                $request->user(),
                $request->boolean('aprovado'),
                $data['notas'] ?? null,
            );
        } catch (\RuntimeException $e) {
            return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DO_TESTE, $e->getMessage(), 'critico');
        }

        return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DO_TESTE,
            $tarefa->status === 'em_producao' ? 'Validação em produção registrada.' : 'Teste do staging registrado.');
    }

    /**
     * Trava a tarefa sem tirá-la da etapa, ou destrava.
     *
     * Uma rota só para os dois sentidos porque, para quem usa, é um botão só
     * que alterna — e dois caminhos separados abririam a chance de destravar o
     * que já está solto, ou travar duas vezes, sem nada a ganhar.
     */
    public function bloquear(Request $request, Tarefa $tarefa, FluxoTarefaService $fluxo)
    {
        $this->bloquearVisaoDaMatriz();

        $data = $request->validate([
            'motivo' => 'nullable|string|max:2000',
        ]);

        try {
            $tarefa->estaBloqueada()
                ? $fluxo->destravar($tarefa)
                : $fluxo->bloquear($tarefa, $data['motivo'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DO_BLOQUEIO, $e->getMessage(), 'critico');
        }

        // Travar não move a tarefa, então quem travou continua olhando para
        // ela: este é o único caminho de bloqueio, valha ele o botão da tarja
        // no card ou o do rodapé do modal.
        return $this->voltarParaATarefa(
            $request,
            $tarefa->id,
            self::PEDACOS_DO_BLOQUEIO,
            $tarefa->fresh()->estaBloqueada() ? 'Tarefa bloqueada.' : 'Tarefa destravada.',
        );
    }

    /**
     * Pergunta ao outro lado da revisão, ou responde a bola que está com você.
     *
     * Uma rota só para os dois sentidos pelo mesmo motivo do bloqueio: na tela
     * é uma tarja com um botão que alterna conforme de quem é a vez, e dois
     * caminhos separados abririam a chance de responder o que ninguém perguntou.
     *
     * Perguntar e responder NÃO passam por `motivoParaNaoMover`: travar isso não
     * impede ninguém de trabalhar no que não foi pedido — impede de REGISTRAR, e
     * o quadro passa a mentir. Quem responde já é conferido pelo ponteiro.
     */
    public function conversar(Request $request, Tarefa $tarefa, FluxoTarefaService $fluxo)
    {
        $this->bloquearVisaoDaMatriz();

        $data = $request->validate([
            'corpo' => 'nullable|string|max:2000',
            // A escolha de a quem passar a vez; vazio, o motor usa o outro
            // lado. Desde a T-323 a escolha vence o lado em qualquer etapa.
            'pergunta_para_id' => 'nullable|exists:users,id',
        ]);

        $usuario = auth()->user();

        try {
            $tarefa->esperaRespostaDe($usuario)
                ? $fluxo->responder($tarefa, $usuario, $data['corpo'] ?? null)
                : $fluxo->perguntar($tarefa, $usuario, $data['corpo'] ?? null, $data['pergunta_para_id'] ?? null);
        } catch (\RuntimeException $e) {
            // A recusa também volta pelo caminho parcial: com o modal aberto e
            // sem recarga, um `back()` cru trocaria a tela inteira por causa de
            // um erro — e a frase que explica a recusa é justamente o que a
            // pessoa precisa ler sem perder de vista onde estava.
            return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DA_VEZ, $e->getMessage(), 'critico');
        }

        return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DA_VEZ);
    }

    /**
     * Apaga a tarefa. Não é cancelar.
     *
     * Cancelar encerra com motivo e fica auditável no histórico — é a decisão
     * de não fazer, registrada. Excluir tira o registro da existência: serve
     * para a tarefa que nunca deveria ter sido aberta (duplicada, aberta na
     * conta errada, teste), e não para a que foi descartada.
     *
     * Só de quem triaga, e mesmo assim atrás de dois passos na tela: é a única
     * ação do quadro que não tem desfazer.
     */
    public function destroy(Request $request, Tarefa $tarefa, TarefaService $tarefas)
    {
        $this->bloquearVisaoDaMatriz();

        // Quem pode, o que impede e quem é avisado moram no `TarefaService`,
        // junto das outras regras que o servidor MCP também usa.
        try {
            $tarefas->excluir($tarefa, $request->user());
        } catch (\RuntimeException $e) {
            return $this->voltarParaOQuadro($request, $e->getMessage(), 'critico');
        }

        return $this->voltarParaOQuadro($request, 'Tarefa excluída.', mudouOConjunto: true);
    }

    /**
     * As tarefas em curso parecidas com o que se está digitando (#205).
     *
     * Devolve o aviso já desenhado, e não JSON: é a mesma partial que a tela
     * mostra, e montar a frase no JavaScript seria um segundo molde a manter.
     * Vazio quando não há nada parecido — e aí o aviso some.
     */
    public function parecidas(Request $request, DuplicidadeDeTarefas $duplicidade)
    {
        $this->bloquearVisaoDaMatriz();

        $dados = $request->validate([
            'titulo' => 'nullable|string|max:255',
            'resumo' => 'nullable|string|max:500',
            'sistema_id' => 'nullable|integer',
        ]);

        return response()->view('tarefas._parecidas-ao-criar-lista', [
            'parecidas' => $duplicidade->parecidas(
                (string) ($dados['titulo'] ?? ''),
                $dados['resumo'] ?? null,
                isset($dados['sistema_id']) ? (int) $dados['sistema_id'] : null,
            ),
        ]);
    }

    /**
     * Cancela a tarefa como duplicada de outra, com o vínculo gravado (#205).
     *
     * Rota própria, e não um destino de `mover`: o cancelamento comum pede um
     * motivo em texto livre, e aqui o motivo É o número da original — que
     * precisa virar vínculo, não frase.
     */
    public function marcarDuplicada(Request $request, Tarefa $tarefa, DuplicidadeDeTarefas $duplicidade)
    {
        $this->bloquearVisaoDaMatriz();

        $dados = $request->validate(['original' => 'required|string|max:20']);

        $original = Tarefa::find((int) ltrim(trim($dados['original']), '#'));

        try {
            if (! $original) {
                throw new \RuntimeException('Não há tarefa '.$dados['original'].'.');
            }

            $duplicidade->marcar($tarefa, $original, $request->user());
        } catch (\RuntimeException $e) {
            return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DA_VEZ, $e->getMessage(), 'critico');
        }

        return $this->voltarParaOQuadro(
            $request,
            'Tarefa cancelada como duplicada de '.$original->codigo().'.',
            fecharModal: 'editar-tarefa-'.$tarefa->id,
            mudouOConjunto: true,
        );
    }

    /**
     * Arquiva a tarefa (#208): sai do quadro com o motivo, guardando a etapa.
     *
     * Rota própria, e não um destino de `mover`, pelo mesmo motivo do
     * bloqueio: arquivar não muda a etapa. Fecha o modal e redesenha o quadro
     * — o card sai da tela, como quando a tarefa encerra.
     */
    public function arquivar(Request $request, Tarefa $tarefa, ArquivoDeTarefas $arquivo)
    {
        $this->bloquearVisaoDaMatriz();

        $dados = $request->validate([
            'motivo' => 'nullable|string|max:20',
            'nota' => 'nullable|string|max:2000',
        ]);

        try {
            $arquivo->arquivar($tarefa, $dados['motivo'] ?? null, $dados['nota'] ?? null, $request->user());
        } catch (\RuntimeException $e) {
            return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DA_VEZ, $e->getMessage(), 'critico');
        }

        return $this->voltarParaOQuadro(
            $request,
            'Tarefa arquivada.',
            fecharModal: 'editar-tarefa-'.$tarefa->id,
            mudouOConjunto: true,
        );
    }

    /**
     * Devolve a arquivada ao quadro, na coluna de onde saiu. Pedida de dentro
     * da aba Arquivadas, onde o card também sai da tela.
     */
    public function desarquivar(Request $request, Tarefa $tarefa, ArquivoDeTarefas $arquivo)
    {
        $this->bloquearVisaoDaMatriz();

        try {
            $arquivo->desarquivar($tarefa, $request->user());
        } catch (\RuntimeException $e) {
            return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DA_VEZ, $e->getMessage(), 'critico');
        }

        return $this->voltarParaOQuadro(
            $request,
            'Tarefa desarquivada: voltou para '.Tarefa::rotuloDaEtapa($tarefa->status).'.',
            fecharModal: 'editar-tarefa-'.$tarefa->id,
            mudouOConjunto: true,
        );
    }

    /**
     * Regrava a ordem dos cards de UMA coluna, a partir da sequência recebida.
     *
     * Posicionar card é organizar o trabalho — decidir o que se pega primeiro —,
     * então segue a mesma capacidade que priorizar e direcionar. Para quem não
     * triaga, o arraste sobre card nem vira reordenação (`listaAceita`, em
     * `index.blade.php`) — e aqui a rota confirma.
     *
     * Esta rota é a do card que ficou na PRÓPRIA coluna. Mudando de coluna, a
     * mesma sequência viaja no envio do movimento (`mover`): é um gesto só, e
     * dois envios fariam o quadro assentar na ordem automática antes de pular
     * para a escolhida.
     */
    public function posicionarNaColuna(Request $request)
    {
        $this->bloquearVisaoDaMatriz();

        if (! auth()->user()?->podeTriarTarefas()) {
            return $this->voltarParaOQuadro($request, 'Só quem faz triagem posiciona os cards da coluna.', 'critico');
        }

        $data = $request->validate([
            'status' => 'required|in:'.implode(',', array_keys(Tarefa::STATUS)),
            'ordem' => 'required|array',
            'ordem.*' => 'integer',
        ]);

        $this->regravarOrdemDaColuna($data['status'], $data['ordem']);

        // Sem o quadro: o navegador já reordenou a coluna ANTES de enviar — é
        // dele que a ordem sai, lida do DOM (`confirmarVao`). Redesenhar
        // 900 KB para confirmar o que já está na tela é o gasto mais fácil de
        // não fazer.
        return $this->voltarParaOQuadro($request, comQuadro: false);
    }

    /**
     * Grava a sequência recebida como a ordem da coluna.
     *
     * Só posiciona quem está na coluna informada: a lista de ids vem do
     * navegador, e um id de outra coluna reordenaria o que não estava à vista.
     *
     * @param  array<int, int|string>  $ids
     */
    private function regravarOrdemDaColuna(string $status, array $ids): void
    {
        $daColuna = Tarefa::where('status', $status)->pluck('id')->all();

        foreach ($ids as $posicao => $id) {
            if (in_array((int) $id, $daColuna, true)) {
                Tarefa::where('id', $id)->update(['ordem' => $posicao + 1]);
            }
        }
    }

    /** Acrescenta um item ao checklist, no fim da lista. */
    /**
     * O formulário INTEIRO de subtarefa, com a mãe já amarrada.
     *
     * O campo de uma linha da seção resolve o despejo — oito bugs em oito
     * Enters —, e este resolve o resto: quem acha um bug quer descrevê-lo e
     * colar o print ali, não abrir de novo depois. São as duas portas do mesmo
     * gesto, como o veredito do teste tem a do botão e a do painel de mover.
     *
     * Buscado do servidor a cada clique, como o modal de edição: o modal de
     * nova tarefa da página é UM só, e guardar a mãe nele faria a próxima
     * tarefa comum nascer pendurada na revisão de ontem.
     */
    public function formularioDeSubtarefa(Request $request, Tarefa $tarefa)
    {
        $this->bloquearVisaoDaMatriz();

        abort_unless($tarefa->podeReceberSubtarefa(), 404);

        return response()->view('tarefas._modal-subtarefa', [
            'pai' => $tarefa,
        ] + $this->listasDeFiltro());
    }

    public function criarItem(Request $request, Tarefa $tarefa)
    {
        $this->bloquearVisaoDaMatriz();

        $data = $request->validate(['texto' => 'required|string|max:255']);

        $tarefa->itens()->create(['texto' => trim($data['texto'])]);

        return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DO_CHECKLIST);
    }

    /**
     * Marca, desmarca ou corrige o texto de um item.
     *
     * Uma rota para as duas coisas porque, no checklist, elas são o mesmo
     * gesto de "mexer neste item" — e separá-las criaria duas rotas que fazem
     * `update` na mesma linha, com a mesma autorização e o mesmo retorno.
     *
     * Diferente do comentário, o item NÃO é do autor: checklist é combinado do
     * time, e quem confere um passo raramente é quem o escreveu.
     */
    public function atualizarItem(Request $request, TarefaItem $item)
    {
        $this->bloquearVisaoDaMatriz();

        $data = $request->validate([
            'texto' => 'nullable|string|max:255',
            'feito' => 'nullable|boolean',
        ]);

        $mudancas = [];

        // Texto em branco não apaga o item: quem quis remover tem o botão de
        // remover, e um item sem texto seria uma linha que ninguém sabe ler.
        if (filled($data['texto'] ?? null)) {
            $mudancas['texto'] = trim($data['texto']);
        }

        if ($request->has('feito')) {
            $mudancas['feito'] = $request->boolean('feito');
        }

        if ($mudancas !== []) {
            $item->update($mudancas);
        }

        return $this->voltarParaATarefa($request, $item->tarefa_id, self::PEDACOS_DO_CHECKLIST);
    }

    public function excluirItem(Request $request, TarefaItem $item)
    {
        $this->bloquearVisaoDaMatriz();

        $tarefaId = $item->tarefa_id;

        $item->delete();

        return $this->voltarParaATarefa($request, $tarefaId, self::PEDACOS_DO_CHECKLIST);
    }

    /**
     * Regrava a ordem do checklist a partir da sequência recebida.
     *
     * A ordem chega inteira, e não como "mova o item X para a posição N":
     * arrastar reordena a lista toda na tela, e mandar só o movimento obrigaria
     * o servidor a recalcular o que o navegador já sabe — divergindo na
     * primeira vez que dois arrastos chegassem fora de ordem.
     *
     * `whereIn` amarrado à tarefa: sem isso, um id de outra tarefa na lista
     * reordenaria checklist alheio.
     */
    public function ordenarItens(Request $request, Tarefa $tarefa)
    {
        $this->bloquearVisaoDaMatriz();

        $data = $request->validate([
            'ordem' => 'required|array',
            'ordem.*' => 'integer',
        ]);

        $daTarefa = $tarefa->itens()->pluck('id')->all();

        foreach ($data['ordem'] as $posicao => $id) {
            if (in_array((int) $id, $daTarefa, true)) {
                TarefaItem::where('id', $id)->update(['ordem' => $posicao + 1]);
            }
        }

        return $this->voltarParaATarefa($request, $tarefa->id, self::PEDACOS_DO_CHECKLIST);
    }


    /**
     * O retorno de quem mexeu na tarefa sem sair de dentro dela.
     *
     * Dois caminhos para o mesmo fim: com JavaScript no ar, a tela nem chega a
     * recarregar (`respostaParcial`); sem ele, volta o redirect de sempre, e
     * `tarefa-aberta` reabre o modal — senão a lista de conferência viraria uma
     * sequência de reaberturas, um por item marcado.
     *
     * O segundo caminho não é herança a ser removida: é o que responde ao
     * formulário puro, que é como estas ações continuam funcionando quando o
     * `fetch` falha e o navegador envia o `<form>` por conta.
     */
    private function voltarParaATarefa(Request $request, int $tarefaId, array $regioes = [], ?string $aviso = null, string $tom = 'bom', ?int $tambemOCardDe = null)
    {
        if ($request->expectsJson()) {
            return $this->respostaParcial($request, Tarefa::find($tarefaId), $regioes, $aviso, $tom, tambemOCardDe: $tambemOCardDe);
        }

        return redirect()->back(fallback: route('tarefas.index'))
            ->with($tom === 'bom' ? 'status' : 'erro', $aviso)
            ->with('tarefa-aberta', $tarefaId);
    }

    /**
     * O retorno das ações que mexem no QUADRO, e não dentro de uma tarefa.
     *
     * Mover, reordenar, criar, salvar e excluir. Nas cinco, a resposta antiga
     * era um redirect para o quadro — e era ele que a queixa original chamava
     * de "recarrega a página inteira": arrastar um card é o gesto mais repetido
     * desta tela, e cada arrasto custava uma repintura completa, com a rolagem
     * das seis colunas voltando ao começo.
     *
     * Diferente das ações do modal, estas mudam QUAIS tarefas o quadro tem, e
     * por isso levam os modais junto. Trocá-los fecha o que estiver aberto, que
     * é o que salvar e excluir sempre fizeram.
     *
     * O redirect continua respondendo a quem não manda `Accept:
     * application/json` — inclusive ao "Reabrir" do histórico, que usa a mesma
     * rota `mover` e é uma tela sem esta camada.
     */
    private function voltarParaOQuadro(
        Request $request,
        ?string $aviso = null,
        string $tom = 'bom',
        ?string $fecharModal = null,
        bool $mudouOConjunto = false,
        ?Tarefa $tarefa = null,
        array $regioes = [],
        bool $limparModal = false,
        bool $comQuadro = true,
    ) {
        if ($request->expectsJson()) {
            return $this->respostaParcial(
                $request,
                $tarefa,
                $regioes,
                $aviso,
                $tom,
                // Os modais custam 2,2 MB num quadro de sessenta tarefas — um
                // formulário completo por card, cada um com a lista inteira de
                // sistemas e de pessoas. Só voltam quando o CONJUNTO de tarefas
                // muda (criar, excluir, encerrar), porque aí há modal a nascer
                // ou a morrer. Mover entre duas colunas do quadro não muda
                // conjunto nenhum, e pagava esse preço a cada arrasto.
                comModais: $mudouOConjunto,
                fecharModal: $fecharModal,
                comQuadro: $comQuadro,
                limparModal: $limparModal,
            );
        }

        return redirect()->back(fallback: route('tarefas.index'))
            ->with($tom === 'bom' ? 'status' : 'erro', $aviso);
    }

    /**
     * A resposta de uma ação feita DENTRO do modal da tarefa, sem recarregar.
     *
     * O modal é onde se lê a tarefa e se escreve sobre ela, e recarregar a
     * página ali cobra caro: o texto ainda não publicado do campo de comentário
     * some, a rolagem do quadro volta ao começo e a lista de conferência vira
     * uma sequência de reaberturas. O `tarefa-aberta` da sessão remendava o
     * último sintoma reabrindo o modal — mas reabrir não é não ter fechado, e
     * os outros dois continuavam.
     *
     * Voltam DOIS grupos de HTML, e é preciso os dois:
     *
     * - `quadro` é o quadro inteiro redesenhado. Não é exagero: marcar um item
     *   muda o "3/5" do card, e travar uma tarefa muda o contador de WIP da
     *   coluna e os chips do cabeçalho, porque vaga ocupada por tarefa travada
     *   não conta como trabalho em curso. Trocar só o card deixaria esses
     *   números mentindo — e número errado no cabeçalho é pior que recarregar.
     * - `pedacos` são as regiões do modal aberto, uma por `data-pedaco`, e vêm
     *   só as que a ação MEXEU. A economia não é de bytes: cada região trocada
     *   é um pedaço de tela redesenhado por baixo de quem talvez esteja
     *   escrevendo nele. Marcar um item do checklist não devolve a conversa,
     *   justamente para não apagar a correção de comentário em curso.
     *
     *   O formulário da tarefa não volta em região nenhuma, e é essa ausência
     *   que preserva o título editado e o comentário ainda não publicado.
     *
     * Quem não manda `Accept: application/json` continua recebendo o redirect
     * de sempre — é o caminho de quem está sem JavaScript, e é o que a suíte
     * exercita.
     */
    private function respostaParcial(
        Request $request,
        ?Tarefa $tarefa,
        array $regioes = [],
        ?string $aviso = null,
        string $tom = 'bom',
        bool $comModais = false,
        ?string $fecharModal = null,
        bool $comQuadro = false,
        bool $limparModal = false,
        ?int $tambemOCardDe = null,
    ) {
        $pedacos = [];

        if ($tarefa) {
            // Recarregado do banco com as relações que as partials leem: o
            // model que chegou pelo route binding traz o estado de ANTES da
            // ação, e a conversa recém-publicada não estaria nele.
            $tarefa = Tarefa::with(self::RELACOES_DA_TAREFA_ABERTA)
                ->find($tarefa->id);
        }

        if ($tarefa) {
            $usuarios = $this->listasDeFiltro()['usuarios'];

            $partials = [
                'avisos' => 'tarefas._avisos-da-tarefa',
                'checklist' => 'tarefas._checklist',
                'checklist-envios' => 'tarefas._checklist-envios',
                'conversa' => 'tarefas._comentarios',
                'conversa-envios' => 'tarefas._comentarios-envios',
                'passo' => 'tarefas._proximo-passo',
                'historico' => 'tarefas._historico-da-tarefa',
                'formulario' => 'tarefas._detalhe',
            ];

            $sistemas = $this->listasDeFiltro()['sistemas'];

            foreach ($regioes as $regiao) {
                $pedacos["{$regiao}-{$tarefa->id}"] = view(
                    $partials[$regiao],
                    compact('tarefa', 'usuarios', 'sistemas'),
                )->render();
            }
        }

        // Antes do quadro, pela mesma razão do `index`: quem gravar entre as
        // duas leituras precisa aparecer na pergunta seguinte da atualização
        // automática, e não ser dado como já visto.
        $assinatura = $this->assinaturaDoQuadro();

        $dados = $this->dadosDoQuadro($request);

        /**
         * O quadro INTEIRO só quando o card muda de lugar.
         *
         * Ele custa 906 KB e ~140ms num quadro de sessenta tarefas — quase uma
         * página. Marcar um item do checklist mudava exatamente um "3/5" num
         * card, e pagava esse preço por clique: a tela parou de recarregar e
         * continuou lenta, que é trocar um defeito por outro.
         *
         * Sem ele vão os alvos nomeados: o card que mudou, os seis cabeçalhos
         * de etapa (o WIP não conta tarefa travada, então travar mexe neles) e
         * a tira de chips. Somados dão ~15 KB.
         */
        if (! $comQuadro) {
            foreach ($dados['etapas'] as $etapa) {
                $pedacos["etapa-{$etapa['chave']}"] = view('tarefas._coluna-cabecalho', compact('etapa'))->render();
            }

            $pedacos['chips-do-quadro'] = view('tarefas._chips', ['chips' => $dados['chips']])->render();

            // Um card por tarefa AFETADA, e não só a da ação. Até o vínculo,
            // toda ação parcial mexia numa tarefa só, e o card dela bastava. O
            // vínculo mexe em duas ao mesmo tempo — é simétrico —, e sem a
            // segunda o selo da tarefa irmã continuava contando o vínculo que
            // acabou de ser desfeito, no card ao lado, à vista de quem desfez.
            $afetadas = collect([$tarefa?->id, $tambemOCardDe])->filter()->unique();

            foreach ($afetadas as $id) {
                $daVez = $dados['tarefas']->firstWhere('id', $id);

                if ($daVez) {
                    $pedacos["card-{$id}"] = view('tarefas._card', [
                        'tarefa' => $daVez,
                        'transicoes' => $daVez->destinosPara(auth()->user()),
                    ])->render();
                }
            }
        }

        return response()->json([
            'quadro' => $comQuadro ? view('tarefas._quadro', $dados)->render() : null,
            'pedacos' => $pedacos,
            'tarefa' => $tarefa?->id,
            // O bloco de modais só volta quando a ação mudou QUAIS tarefas o
            // quadro tem — e volta VAZIO. Trocá-lo fecha o que estiver aberto:
            // certo em salvar, excluir e criar, que sempre terminaram com o
            // modal fechado; errado nas ações do checklist e da conversa, que
            // acontecem justamente com ele aberto — por isso lá vai `null`, que
            // manda não mexer no bloco.
            //
            // Vazio, e não com os modais das tarefas: eles não moram mais na
            // página. A tarefa recém-criada abre ao clique como qualquer outra,
            // porque o modal é buscado na hora (`tarefas.modal`) — antes ela
            // precisava vir na resposta, senão o card aparecia e não abria.
            'modais' => $comModais ? '' : null,
            // Qual modal fechar por nome. Só a criação precisa disto: o modal
            // "nova-tarefa" é único e vive fora do bloco que é trocado, então
            // ninguém o fecha por tabela.
            'fecharModal' => $fecharModal,
            // Fechar e ESVAZIAR são coisas diferentes. O "nova tarefa" precisa
            // das duas: ele não é redesenhado, e guardaria o título da tarefa
            // que acabou de nascer. O de edição precisa só da primeira — o que
            // está nos campos dele é justamente o que foi salvo, e um `reset()`
            // o devolveria ao valor ANTERIOR, que o servidor havia impresso.
            'limparModal' => $limparModal,
            // O bloqueio decide dois controles do rodapé do modal, que são
            // Alpine e não voltam em `pedacos`: o campo "o que está travando" e
            // o botão que alterna entre travar e destravar.
            'bloqueada' => (bool) $tarefa?->estaBloqueada(),
            'aviso' => $aviso ? view('tarefas._aviso', ['texto' => $aviso, 'tom' => $tom])->render() : null,
            // A assinatura volta em TODA ação parcial, inclusive nas que não
            // devolvem o quadro. Sem isso, marcar um item do checklist deixaria
            // a tela com a assinatura de antes, e a atualização automática
            // pediria o quadro inteiro trinta segundos depois — desfazendo em
            // segundo plano a economia que os `pedacos` acabaram de fazer.
            'assinatura' => $assinatura,
        ]);
    }

    /**
     * Anexa arquivos à tarefa JÁ ABERTA (US-064).
     *
     * A tarefa que ainda não existe entra por outro lugar — os arquivos viajam
     * no mesmo POST que a cria (`store`), porque não há id a que prendê-los
     * antes disso. As regras e a gravação são as mesmas nos dois casos.
     *
     * Responde JSON, e NÃO redireciona de volta como o checklist faz.
     *
     * A diferença não é gosto: o gesto que esta rota serve é colar um print no
     * meio de escrever o comentário que o explica. Recarregar a tela ali
     * descartaria o texto ainda não publicado — o campo de comentário mora no
     * mesmo modal e nada dele foi enviado ainda. O checklist tem o mesmo
     * defeito e cabe menos, porque marcar um item raramente acontece no meio
     * de uma frase. O `fetch` já é caminho conhecido da casa: é como os anexos
     * de cobrança e de conta a pagar enviam (`components/anexos-modal`).
     *
     * O teto de 12 MB por arquivo não é escolha de produto — é o
     * `upload_max_filesize` que o `deploy/provisionar.sh` passa a escrever. A
     * imagem contornava o teto antigo de 2 MB encolhendo no navegador; log,
     * planilha e PDF não têm como ser encolhidos, e era esse o motivo de o
     * limite ter subido junto com a feature.
     *
     * Três por envio, e a tela ainda limita a SOMA do lote: `post_max_size`
     * são 16 MB, e estourá-lo faz o PHP descartar o corpo inteiro do POST — o
     * que chega ao navegador como um erro de CSRF, sem relação nenhuma com
     * tamanho. Ver `anexosDaTarefa` no `index.blade.php`.
     */
    public function anexarArquivo(Request $request, Tarefa $tarefa)
    {
        $this->bloquearVisaoDaMatriz();

        $request->validate($this->regrasDeAnexo(obrigatorio: true), $this->recadosDeAnexo());

        $anexados = $this->gravarAnexos($request->file('anexos'), $tarefa);

        return response()->json(['anexos' => $anexados->values()]);
    }

    /**
     * As regras do arquivo, iguais nas duas portas por onde ele entra.
     *
     * São duas desde a criação com anexo (AC-234): a tarefa já aberta, que
     * recebe arquivo por `anexarArquivo`, e a tarefa que ainda não existe, que
     * o recebe no mesmo POST que a cria. Duas cópias da lista divergiriam no
     * primeiro tipo aceito a mais — e é essa lista que decide o que o servidor
     * guarda no disco publicado, não um detalhe de mensagem.
     *
     * A única diferença entre as duas é a PRESENÇA: no envio da tarefa aberta o
     * arquivo é a razão do pedido e vir vazio é erro; na criação a maioria das
     * tarefas nasce sem nenhum.
     *
     * @return array<string, string>
     */
    private function regrasDeAnexo(bool $obrigatorio): array
    {
        return [
            'anexos' => ($obrigatorio ? 'required|array|min:1' : 'nullable|array').'|max:3',
            // `mimes:` não olha o nome do arquivo: detecta o mime do CONTEÚDO e
            // pergunta qual extensão corresponde a ele. É por isso que SVG e
            // HTML não entram sem estarem citados em lugar nenhum — e é por
            // isso que `log` também não precisa estar (texto puro deduz `txt`).
            'anexos.*' => 'required|file|mimes:'.implode(',', TarefaAnexo::EXTENSOES_VALIDADAS).'|max:12288',
        ];
    }

    /** @return array<string, string> */
    private function recadosDeAnexo(): array
    {
        return [
            'anexos.*.mimes' => 'A tarefa aceita imagem, PDF, texto ou log, CSV e planilha do Excel.',
            'anexos.*.max' => 'Cada arquivo precisa ter até 12 MB.',
            'anexos.max' => 'Até três arquivos por vez.',
        ];
    }

    /**
     * Grava no disco os arquivos que vieram no envio.
     *
     * @param  array<int, UploadedFile>  $arquivos
     * @return Collection<int, TarefaAnexo>
     */
    private function gravarAnexos(array $arquivos, Tarefa $tarefa): Collection
    {
        return collect($arquivos)->map(function (UploadedFile $arquivo) use ($tarefa) {
            /*
             * A extensão do disco sai do CONTEÚDO, nunca do nome enviado.
             *
             * `guessExtension()` devolve exatamente o que a regra `mimes:`
             * acabou de aprovar, então ela é sempre da lista. Até 13/08/2026
             * esta linha usava `getClientOriginalExtension()`, deixando o NOME
             * NO DISCO nas mãos de quem envia.
             *
             * O caso mais óbvio disso nunca foi alcançável, e não por mérito
             * daqui: a regra `mimes:` do Laravel recusa por conta própria a
             * extensão ENVIADA quando ela é `php`, `phtml` ou `phar`, mesmo
             * com conteúdo de imagem impecável. O que sobrava era todo o resto
             * — extensão que aquela lista curta não vigia, decidindo o nome de
             * um arquivo que mora no disco publicado. Depender de uma trava
             * alheia para uma decisão que é desta linha é o tipo de coisa que
             * sobrevive até a atualização que a remove.
             *
             * O nome de origem continua guardado, mas só como texto que a tela
             * mostra — nunca como caminho.
             */
            $extensao = $arquivo->guessExtension() ?: 'bin';

            // Nome aleatório no disco, como os outros anexos: o nome de origem
            // é de quem enviou e pode repetir, conter caminho ou não existir.
            $nomeArquivo = uniqid().'_'.time().'.'.$extensao;

            // A pasta continua `imagens/tarefas` de propósito: renomeá-la
            // deixaria para trás todo arquivo já publicado, e o `caminho`
            // guardado linha a linha é o que aponta para ele. Pasta é
            // endereço, não rótulo.
            $caminho = $arquivo->storeAs('imagens/tarefas', $nomeArquivo, 'public');

            return $tarefa->anexos()->create([
                'autor_id' => auth()->id(),
                'nome_original' => $this->nomeDeExibicao($arquivo, $extensao),
                'nome_arquivo' => $nomeArquivo,
                'mime' => $arquivo->getMimeType(),
                'caminho' => $caminho,
                // DEPOIS de gravar o original, e a partir do arquivo no disco:
                // um `UploadedFile` só se lê uma vez, e o original é o que tem
                // de existir mesmo que a miniatura não nasça. Nulo é resposta
                // normal — ver `MiniaturaDeAnexo::gerar`.
                'caminho_miniatura' => MiniaturaDeAnexo::gerar($caminho),
                'tamanho' => $arquivo->getSize(),
            ])->load('autor');
        });
    }

    /**
     * O nome com que o anexo se apresenta na tela.
     *
     * Colar da área de transferência não traz nome: o navegador entrega o
     * arquivo como "image.png", quando entrega algum. Três prints colados na
     * mesma tarefa viravam três legendas idênticas — e a legenda existe
     * justamente para distinguir o que a miniatura, pequena, já não distingue.
     * A data é a única coisa que a área de transferência realmente carrega.
     *
     * Só alcança o que vem colado: arquivo escolhido no seletor sempre tem
     * nome, e `relatorio-junho.xlsx` não vira `captura-...` por engano.
     */
    private function nomeDeExibicao(UploadedFile $arquivo, string $extensao): string
    {
        $original = (string) $arquivo->getClientOriginalName();
        $semNome = in_array(pathinfo($original, PATHINFO_FILENAME), ['', 'image', 'blob'], true);

        return $semNome
            ? 'captura-'.now()->format('Y-m-d-His').'.'.$extensao
            : preg_replace('/[^a-zA-Z0-9._-]/', '_', $original);
    }

    /**
     * Entrega o arquivo do anexo.
     *
     * Passa por aqui, e não pelo `/storage` do disco, para o anexo herdar
     * `auth` e `permissao:tarefas` — o arquivo mora no disco `public` por uma
     * razão de deploy (é o único que sobrevive ao azul/verde), não porque a
     * captura de um defeito, ou o log de um cliente, deva ser pública.
     *
     * SÓ IMAGEM SAI EMBUTIDA. A grade precisa da figura dentro de um `<img>`,
     * então ela não tem escolha; todo o resto sai como download. Não é medo do
     * PDF — é que a lista de tipos aceitos é conferida uma vez só, no envio, e
     * quem a ampliar daqui a um ano não vai reler esta rota. Com `attachment`
     * por padrão, acrescentar SVG ou HTML à lista continua sendo uma decisão
     * discutível; sem ele, viraria hospedar script no domínio da sessão.
     *
     * Sem registro de auditoria, ao contrário do download de nota fiscal: ali
     * a linha existe porque o documento SAI do sistema e não volta; aqui olhar
     * o anexo é o ato normal de ler a tarefa, e uma linha por miniatura
     * carregada afogaria a tela de auditoria no primeiro dia.
     */
    public function verAnexo(Request $request, TarefaAnexo $anexo)
    {
        $this->bloquearVisaoDaMatriz();

        /*
         * `?min=1` pede a versão pequena, que é a que a GRADE pinta.
         *
         * Parâmetro na mesma rota, e não uma rota ao lado, porque tudo o que
         * está escrito aqui embaixo — `nosniff`, embutido só para figura, o
         * cache imutável e o `private` — vale igual para as duas versões. Uma
         * segunda rota seria uma segunda cópia dessas quatro decisões, e a
         * cópia que ninguém relê é a que fica para trás.
         *
         * A miniatura é sempre JPEG e sempre figura, então ela não muda nem o
         * tipo nem o modo de entrega — o `min` só troca QUAL arquivo sai.
         *
         * Sem miniatura gravada, o pedido cai no original: é o que a tela já
         * faria sozinha (`url_miniatura` devolve o endereço do original), e é o
         * que mantém honesto um `?min=1` copiado à mão.
         */
        $miniatura = $request->boolean('min') && $anexo->caminho_miniatura;
        $caminho = $miniatura ? $anexo->caminho_miniatura : $anexo->caminho;

        abort_unless(
            Storage::disk('public')->exists($caminho),
            404,
            'Anexo não encontrado no servidor.'
        );

        // `nosniff` porque o navegador não pode reinterpretar o tipo do que
        // veio de upload: sem ele, um arquivo que passou pela validação como
        // uma coisa poderia ser tratado como outra no domínio da sessão.
        return Storage::disk('public')->response(
            $caminho,
            $anexo->nome_original,
            [
                'X-Content-Type-Options' => 'nosniff',
                'Content-Type' => $miniatura ? 'image/jpeg' : ($anexo->mime ?: 'application/octet-stream'),
                /*
                 * O anexo é IMUTÁVEL, e por isso o navegador pode guardá-lo.
                 *
                 * Cada envio cria uma linha nova e um nome de disco novo, e
                 * apagar apaga os dois: o id nunca passa a apontar para outro
                 * conteúdo, e o auto-incremento não o reaproveita.
                 *
                 * Sem esta linha a resposta saía com o `no-cache, private` que
                 * o Laravel dá a toda página com sessão, e sem `ETag` nem
                 * `Last-Modified` para uma revalidação responder 304 — ou seja,
                 * nenhuma miniatura era reaproveitada nunca. Abrir a mesma
                 * tarefa dez vezes baixava os mesmos prints dez vezes, cada um
                 * por um pedido de PHP inteiro: sessão (que aqui é no banco),
                 * `auth`, `permissao:tarefas` e mais duas consultas.
                 *
                 * E a conta chegava toda de uma vez no pior momento: a grade só
                 * começa a pedir as figuras quando o modal ABRE, porque
                 * `loading="lazy"` dentro de um modal fechado (`display:none`)
                 * não pede nada. A espera acontecia exatamente ao olhar.
                 *
                 * `private` porque isto está atrás de `auth`: guarda no
                 * navegador de quem abriu, nunca num cache compartilhado.
                 * `immutable` dispensa até a ida de revalidação, que aqui
                 * voltaria com o arquivo inteiro de novo.
                 */
                'Cache-Control' => 'private, max-age=31536000, immutable',
            ],
            $anexo->eh_imagem ? 'inline' : 'attachment'
        );
    }

    /**
     * Remove o anexo — só quem o anexou.
     *
     * Mesma regra do comentário, e não a do checklist: o item de checklist é
     * combinado do time e qualquer um o risca, mas o anexo é o que ALGUÉM
     * mostrou para sustentar um argumento. Apagar a prova alheia é reescrever
     * a conversa de outra pessoa.
     */
    public function excluirAnexo(TarefaAnexo $anexo)
    {
        $this->bloquearVisaoDaMatriz();

        abort_unless($anexo->autor_id === auth()->id(), 403, 'Só quem anexou apaga o próprio arquivo.');

        // O arquivo sai junto com a linha, e quem faz isso é o `deleting` do
        // `TarefaAnexo` — aqui as duas metades eram feitas na mão, e esta era a
        // ÚNICA porta que apagava o arquivo. Excluir a tarefa inteira levava só
        // as linhas, e os prints ficavam no disco para sempre.
        $anexo->delete();

        return response()->json(['removido' => $anexo->id]);
    }

    /**
     * Corrige um comentário — só o próprio, e a correção fica dita.
     *
     * Comentário errado é o erro mais barato de cometer, e até agora só havia
     * a saída de apagar e reescrever — o que jogava fora a data original e o
     * lugar da frase na conversa. Corrigir preserva os dois.
     *
     * O `editado_em` não é enfeite: reescrever em silêncio faria a tarefa
     * contar uma história que não aconteceu, e quem leu a versão anterior não
     * teria como saber que ela mudou. Editar o comentário alheio continua fora
     * de questão — a regra é a mesma do apagar.
     */
    /**
     * Publica um comentário, e só isso.
     *
     * O texto continua sendo um campo do formulário da tarefa — o `Salvar`
     * também o publica, e continua publicando, como rede para quem escrever e
     * salvar de uma vez. O que esta rota acrescenta é o botão: sem ele, a ação
     * mais comum da conversa dependia de apertar um botão chamado "Salvar", no
     * rodapé, longe do campo e com outro nome.
     *
     * A trava de reenvio é a mesma do `update` (AC-137): duplo clique não
     * publica a frase duas vezes.
     */
    public function comentar(Request $request, Tarefa $tarefa, TarefaService $tarefas)
    {
        $this->bloquearVisaoDaMatriz();

        $data = $request->validate(['corpo' => 'required|string|max:4000']);
        $corpo = trim($data['corpo']);

        if ($corpo !== '' && ! $this->reenvioDoMesmoComentario($tarefa, $corpo)) {
            $tarefas->comentar($tarefa, $corpo, $request->user());
        }

        return $this->voltarParaATarefa(
            $request,
            $tarefa->id,
            self::PEDACOS_DA_CONVERSA,
            'Comentário publicado.',
        );
    }

    public function editarComentario(Request $request, TarefaComentario $comentario)
    {
        $this->bloquearVisaoDaMatriz();

        abort_unless($comentario->autor_id === auth()->id(), 403, 'Só o autor corrige o próprio comentário.');

        $data = $request->validate([
            'corpo' => 'required|string|max:4000',
        ]);

        $comentario->update([
            'corpo' => trim($data['corpo']),
            'editado_em' => now(),
        ]);

        return $this->voltarParaATarefa($request, $comentario->tarefa_id, self::PEDACOS_DA_CONVERSA, 'Comentário corrigido.');
    }

    /**
     * Apaga um comentário — só o próprio.
     *
     * Errar o comentário é o erro mais barato de cometer e, sem esta porta, o
     * mais caro de conviver: fica na tarefa para sempre. Mas apagar o
     * comentário alheio seria reescrever a conversa de outra pessoa, então a
     * regra é estreita de propósito, e vale mesmo para quem administra.
     */
    public function excluirComentario(Request $request, TarefaComentario $comentario)
    {
        $this->bloquearVisaoDaMatriz();

        abort_unless($comentario->autor_id === auth()->id(), 403, 'Só o autor apaga o próprio comentário.');

        $tarefaId = $comentario->tarefa_id;

        $comentario->delete();

        return $this->voltarParaATarefa($request, $tarefaId, self::PEDACOS_DA_CONVERSA, 'Comentário removido.');
    }

    public function historico(Request $request)
    {
        $this->bloquearVisaoDaMatriz();

        $filtros = $this->filtros($request, noHistorico: true);

        // Sem recorte de período por padrão (AC-097): é o caminho de auditoria para o
        // que o quadro enxuto (`index()`) já tirou de vista.
        // `eventos` para a duração do ciclo de cada linha (AC-133).
        //
        // Paginar não recorta nada — a lista continua inteira, só chega em
        // páginas. É a tabela que mais cresce (nada nunca sai dela) e era a
        // única que carregava o histórico completo, com os eventos de cada
        // tarefa, numa resposta só.
        //
        // `withQueryString` porque a busca só serve se sobreviver ao clique em
        // "próxima": sem isso, a página 2 volta a ser o histórico inteiro.
        // `eventos.autor`, `criadoPor` e `relatoriosTeste` são o modal de
        // histórico completo (US-082): a linha do tempo assina cada movimento
        // e a criação, e os relatórios contam as aprovações. Tudo no mesmo
        // `with()` — o modal nasce com a página, sem consulta por linha.
        $tarefas = Tarefa::with(['sistema', 'responsavel', 'eventos.autor', 'criadoPor', 'comentarios.autor', 'itens', 'anexos.autor', 'relatoriosTeste.autor', 'entregas.autor'])
            ->whereIn('status', $filtros['desfecho'] !== '' ? [$filtros['desfecho']] : Tarefa::STATUS_TERMINAIS)
            ->tap(fn ($q) => $this->aplicarFiltros($q, $filtros))
            ->orderByDesc('updated_at')
            ->paginate(self::POR_PAGINA)
            ->withQueryString();

        // Denominador do "X de Y" do cabeçalho, como no quadro: o histórico
        // inteiro, para o recorte se anunciar como recorte.
        $totalNoHistorico = Tarefa::whereIn('status', Tarefa::STATUS_TERMINAIS)->count();

        return view('tarefas.historico', compact(
            'tarefas', 'filtros', 'totalNoHistorico',
        ) + $this->listasDeFiltro());
    }

    /**
     * Recorte pedido na query string, já normalizado.
     *
     * O mesmo recorte serve as duas abas: quem procurou "boleto" no quadro e
     * não achou vai procurar a mesma coisa no histórico, e trocar de aba não
     * deveria obrigar a redigitar. `desfecho` é o único que só o histórico
     * usa — no quadro não há status terminal para escolher.
     *
     * Prioridade e desfecho passam por lista branca: valor inventado na URL
     * vira "sem filtro" em vez de devolver uma tela vazia sem explicação.
     *
     * @return array<string, string|list<string>>
     */
    private function filtros(Request $request, bool $noHistorico = false): array
    {
        $desfecho = $this->textoDaQuery($request, 'desfecho');
        $tipo = $this->textoDaQuery($request, 'tipo');
        $origem = $this->textoDaQuery($request, 'origem');
        $situacao = $this->textoDaQuery($request, 'situacao');

        return [
            'busca' => $this->textoDaQuery($request, 'busca'),
            'sistema' => $this->textoDaQuery($request, 'sistema'),
            'responsavel' => $this->textoDaQuery($request, 'responsavel'),
            'prioridade' => $this->prioridadesDaQuery($request),
            // Com os dois tipos no mesmo quadro, "quero ver só o
            // desenvolvimento" passou a ser uma pergunta que a tela recebe.
            'tipo' => array_key_exists($tipo, Tarefa::TIPOS) ? $tipo : '',
            // Quem abriu: o vigia de logs ou uma pessoa.
            'origem' => array_key_exists($origem, Tarefa::ORIGENS) ? $origem : '',
            'desfecho' => in_array($desfecho, Tarefa::STATUS_TERMINAIS, true) ? $desfecho : '',
            // O recorte por SITUAÇÃO, que é o que os chips do cabeçalho do
            // quadro aplicam ao serem clicados. Um campo só para os três, e não
            // um booleano por chip: eles são mutuamente exclusivos — ninguém
            // pergunta "as travadas que também esperam por mim" —, e três
            // booleanos permitiriam justamente essa combinação sem sentido.
            //
            // `para_arquivar` é o chip da triagem (#208); `arquivadas` é a aba
            // do arquivo, que troca o conjunto inteiro em vez de recortá-lo.
            'situacao' => in_array($situacao, ['esperando_mim', 'travadas', 'em_curso', 'prontas', 'para_arquivar', 'arquivadas'], true) ? $situacao : '',
            // Por que foi arquivada — só a aba do arquivo usa.
            'motivo' => array_key_exists($this->textoDaQuery($request, 'motivo'), Tarefa::MOTIVOS_DE_ARQUIVAMENTO)
                ? $this->textoDaQuery($request, 'motivo') : '',
        ] + FiltroDeData::ler(
            $this->textoDaQuery($request, 'data'),
            $this->textoDaQuery($request, 'data_de'),
            $this->textoDaQuery($request, 'data_ate'),
            $noHistorico,
        );
    }

    /**
     * Um campo da query string como texto limpo.
     *
     * `?sistema[]=1` chega como array e o cast direto para string seria um
     * erro fatal — a URL é digitável por qualquer um, então o que não for
     * texto simplesmente não filtra.
     */
    private function textoDaQuery(Request $request, string $campo): string
    {
        $valor = $request->query($campo, '');

        return is_string($valor) ? trim($valor) : '';
    }

    /**
     * As prioridades pedidas na query string, como LISTA.
     *
     * Mais de uma pode vir ligada ao mesmo tempo (pedido do dono em
     * 18/08/2026): "as altas e as críticas" é uma pergunta só, e o campo de
     * valor único obrigava a fazê-la em duas viagens. Aceita o formato do
     * formulário (`?prioridade[]=alta&prioridade[]=critica`) e o de quem
     * digita a URL (`?prioridade=alta,critica` ou um valor só).
     *
     * A mesma lista branca do resto do recorte: valor inventado simplesmente
     * não filtra, e a URL continua digitável por qualquer um — inclusive o
     * item que não for string dentro do array.
     *
     * @return list<string>
     */
    private function prioridadesDaQuery(Request $request): array
    {
        $valores = $request->query('prioridade', []);

        if (is_string($valores)) {
            $valores = explode(',', $valores);
        }

        if (! is_array($valores)) {
            return [];
        }

        return collect($valores)
            ->filter(fn ($valor) => is_string($valor))
            ->map(fn (string $valor) => trim($valor))
            ->filter(fn (string $valor) => array_key_exists($valor, Tarefa::PRIORIDADES))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Aplica o recorte comum às duas abas.
     *
     * A busca varre TODO texto ou número gravado na tarefa: título, resumo,
     * detalhes, comentários, checklist, motivos (de bloqueio, de retorno e os
     * da linha do tempo), notas de relatório de teste, entregas para a revisão
     * (o que foi feito, como testar, PR e commits), nome de anexo e versão de
     * produção. Quem procura uma tarefa lembra de UMA palavra que viu nela
     * — e não de em qual campo estava; cada campo fora do alcance é uma tela
     * vazia para uma palavra que está escrita na tarefa. As condições vão
     * dentro de um `where` aninhado — soltas, o `orWhere` escaparia do
     * `whereIn` de status e o quadro passaria a mostrar tarefa concluída.
     *
     * "Sem sistema" e "Sem responsável" são filtro de verdade, não enfeite: a
     * coluna Aberta é a fila de triagem, e achar o que ainda não tem dono é
     * exatamente o que se pergunta ali (AC-130).
     *
     * @param  Builder<Tarefa>  $query
     * @param  array<string, string>  $filtros
     */
    private function aplicarFiltros($query, array $filtros): void
    {
        // O número do card, com ou sem o "#" que a tela imprime: quem recebe
        // "dá uma olhada na 128" digita o que ouviu, e sem esta linha o único
        // dado da tarefa que não a encontraria seria justamente o que existe
        // para nomeá-la. Continua sendo um OU — "128" também acha a tarefa que
        // tem 128 escrito no corpo, que é outra pergunta legítima.
        $numero = ltrim($filtros['busca'], '#');
        $buscaPorNumero = $numero !== '' && ctype_digit($numero);

        $query
            ->when($filtros['busca'] !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('titulo', 'like', '%'.$filtros['busca'].'%')
                ->orWhere('resumo', 'like', '%'.$filtros['busca'].'%')
                ->orWhere('detalhes', 'like', '%'.$filtros['busca'].'%')
                ->orWhereHas('comentarios', fn ($comentario) => $comentario
                    ->where('corpo', 'like', '%'.$filtros['busca'].'%'))
                // Sistema e responsável entram na busca porque é assim que se
                // procura na prática: "aquela do AlfaGym", "as da Camila". Sem
                // eles, quem digita o nome do produto recebe zero resultado num
                // quadro que tem seis cards dele.
                ->orWhereHas('sistema', fn ($sistema) => $sistema
                    ->where('nome', 'like', '%'.$filtros['busca'].'%'))
                ->orWhereHas('responsavel', fn ($pessoa) => $pessoa
                    ->where('name', 'like', '%'.$filtros['busca'].'%'))
                ->orWhereHas('itens', fn ($item) => $item
                    ->where('texto', 'like', '%'.$filtros['busca'].'%'))
                // Os motivos da linha do tempo E as marcas na tarefa: a
                // devolução antiga só existe no evento, e o bloqueio/retorno
                // vigente só na marca — cobrir um dos dois deixaria a mesma
                // frase ora achável, ora não, conforme a idade dela.
                ->orWhereHas('eventos', fn ($evento) => $evento
                    ->where('motivo', 'like', '%'.$filtros['busca'].'%'))
                ->orWhere('bloqueio_motivo', 'like', '%'.$filtros['busca'].'%')
                ->orWhere('retorno_motivo', 'like', '%'.$filtros['busca'].'%')
                ->orWhere('arquivamento_nota', 'like', '%'.$filtros['busca'].'%')
                ->orWhereHas('relatoriosTeste', fn ($relatorio) => $relatorio
                    ->where('notas', 'like', '%'.$filtros['busca'].'%'))
                // A entrega (#210), TODAS as passagens: o PR e o hash são
                // justamente o que se cola na busca para achar a tarefa de um
                // commit — e o de uma entrega anterior continua sendo dela.
                ->orWhereHas('entregas', fn ($entrega) => $entrega
                    ->where('o_que_foi_feito', 'like', '%'.$filtros['busca'].'%')
                    ->orWhere('como_testar', 'like', '%'.$filtros['busca'].'%')
                    ->orWhere('pr_commits', 'like', '%'.$filtros['busca'].'%'))
                // Só o NOME do anexo — o conteúdo do arquivo não está no banco.
                ->orWhereHas('anexos', fn ($anexo) => $anexo
                    ->where('nome_original', 'like', '%'.$filtros['busca'].'%'))
                ->orWhere('versao_producao', 'like', '%'.$filtros['busca'].'%')
                // No FIM da cadeia de propósito: como primeira condição do
                // grupo, o `or` seria descartado na compilação e o `and` do
                // título grudaria neste — a busca por texto passaria a valer
                // só dentro da tarefa daquele número.
                ->when($buscaPorNumero, fn ($comNumero) => $comNumero
                    ->orWhere('tarefas.id', (int) $numero))))
            ->when($filtros['sistema'] === 'sem', fn ($q) => $q->whereNull('sistema_id'))
            ->when($filtros['sistema'] !== '' && $filtros['sistema'] !== 'sem',
                fn ($q) => $q->where('sistema_id', $filtros['sistema']))
            ->when($filtros['responsavel'] === 'sem', fn ($q) => $q->whereNull('responsavel_id'))
            ->when($filtros['responsavel'] !== '' && $filtros['responsavel'] !== 'sem',
                fn ($q) => $q->where('responsavel_id', $filtros['responsavel']))
            ->when($filtros['prioridade'] !== [], fn ($q) => $q->whereIn('prioridade', $filtros['prioridade']))
            ->when($filtros['tipo'] !== '', fn ($q) => $q->where('tipo', $filtros['tipo']))
            // Pela conta que assina, e não por `vigia_erros.tarefa_id`: o erro
            // que volta aponta para a tarefa nova, e a antiga sairia do filtro.
            ->when($filtros['origem'] !== '', fn ($q) => $q->whereIn(
                'criado_por_id',
                User::withTrashed()->where('email', User::EMAIL_DO_VIGIA)->select('id'),
                not: $filtros['origem'] === 'pessoas',
            ))
            ->tap(fn ($q) => FiltroDeData::aplicar($q, $filtros))
            ->when(($filtros['situacao'] ?? '') === 'esperando_mim',
                fn ($q) => $q->esperandoRespostaDe(auth()->id()))
            ->when(($filtros['situacao'] ?? '') === 'travadas',
                fn ($q) => $q->whereNotNull('bloqueado_em'))
            // "Em curso" é o complemento de travadas: o que está ANDANDO. É a
            // mesma conta do WIP, e por isso a mesma definição — vaga ocupada
            // por tarefa parada não é trabalho em curso.
            ->when(($filtros['situacao'] ?? '') === 'em_curso',
                fn ($q) => $q->whereNull('bloqueado_em'))
            ->when(($filtros['situacao'] ?? '') === 'prontas',
                fn ($q) => $q->validadaNoStaging())
            ->when(($filtros['situacao'] ?? '') === 'para_arquivar',
                fn ($q) => $q->candidatasAoArquivo())
            ->when(($filtros['motivo'] ?? '') !== '',
                fn ($q) => $q->where('arquivamento_motivo', $filtros['motivo']));
    }

    /**
     * As listas que abastecem os selects — de filtro e de cadastro.
     *
     * Sistemas só os ativos, como no formulário; usuários sem escopo de
     * revenda, que são os que podem responder por tarefa da matriz.
     *
     * É a ÚNICA lista de sistemas do painel que não é filtrada por natureza, e
     * de propósito: aqui a pergunta não é "o que a Alfa vende", é "sobre o que
     * este trabalho é". A própria Matriz, a infra e o site produzem tarefa como
     * qualquer produto — e enquanto só o catálogo comercial era oferecido, essa
     * tarefa nascia sem sistema e sumia do filtro e da raia.
     *
     * Ordenada por natureza antes do nome porque o `select` agrupa nas duas
     * famílias: a ordem do grupo sai da ordem das linhas, e sem isto o
     * `optgroup` alternaria produto e interno a cada opção.
     *
     * Conta desativada sai da lista — não se dirige trabalho a quem não entra
     * mais. Mas continua quem JÁ é responsável ou interlocutor de alguma
     * tarefa: fora da lista, o `select` de uma tarefa antiga perderia o valor
     * escolhido, e salvá-la a esvaziaria sem ninguém pedir. O filtro do
     * histórico depende da mesma lista, e sem eles não haveria como procurar
     * pelo que a pessoa deixou.
     *
     * @return array<string, Collection<int, mixed>>
     */
    private function listasDeFiltro(): array
    {
        return [
            'sistemas' => Sistema::where('ativo', true)
                // Produto primeiro, e não a ordem alfabética da coluna — que
                // poria "interno" antes de "produto" e enterraria o catálogo
                // que responde pela maior parte das tarefas.
                ->orderByRaw("CASE WHEN natureza = 'produto' THEN 0 ELSE 1 END")
                ->orderBy('nome')
                ->get(),
            // Conta VixCard: só quem trabalha nos projetos dela (FR-004).
            'usuarios' => User::whereNull('revenda_id')
                ->when(\App\Models\Scopes\EscopoVixcard::usuario(), fn ($q, $u) => $q->whereIn('id', \App\Models\Scopes\EscopoVixcard::pessoas($u)))
                ->where(fn ($query) => $query
                    ->where('ativo', true)
                    ->orWhereHas('tarefas')
                    ->orWhereHas('tarefasComoInterlocutor'))
                ->orderBy('name')
                ->get(),
        ];
    }

    /**
     * Ordem dos cards dentro de uma coluna: gravidade primeiro, o retrabalho
     * fura a fila da própria faixa, e no empate a tarefa mais parada na etapa
     * (AC-128, AC-351).
     *
     * Antes a ordem era só `created_at desc`, o que fazia uma crítica antiga
     * afundar embaixo de tarefas baixas recentes — a prioridade ficava
     * legível no selo e sem efeito nenhum na leitura da coluna.
     *
     * O desempate usa a entrada na etapa ATUAL, o mesmo instante que o card
     * mostra no chip de tempo: se a ordem seguisse outro critério, a coluna
     * pareceria embaralhada para quem lê os chips de cima para baixo.
     *
     * @param  Collection<int, Tarefa>  $tarefas
     * @return Collection<int, Tarefa>
     */
    private function ordenarColuna($tarefas)
    {
        // Coluna que alguém arrumou à mão fica como foi arrumada.
        //
        // A ordem automática responde "o que é mais grave", que não é a mesma
        // pergunta que "qual eu pego primeiro" — entre duas tarefas altas, quem
        // conhece o trabalho sabe que uma destrava a outra, e o quadro não tem
        // como saber. Mas isso só vale onde alguém de fato arrumou: coluna
        // intocada segue a régua automática, senão a primeira renderização
        // viraria uma lista congelada.
        //
        // O que chega depois (card movido de outra coluna, tarefa nova) entra
        // sem posição e vai para o FIM, ordenado entre os seus pela régua
        // automática — ele ainda não foi colocado em lugar nenhum.
        if ($tarefas->whereNotNull('ordem')->isNotEmpty()) {
            return $tarefas
                ->sortBy(fn (Tarefa $tarefa) => sprintf(
                    '%d-%010d-%s',
                    $tarefa->ordem === null ? 1 : 0,
                    $tarefa->ordem ?? 0,
                    $this->chaveAutomatica($tarefa),
                ))
                ->values();
        }

        return $tarefas->sortBy(fn (Tarefa $tarefa) => $this->chaveAutomatica($tarefa))->values();
    }

    private function chaveAutomatica(Tarefa $tarefa)
    {
        // "A definir" fecha a lista: ela não é o grau mais baixo da escala, é a
        // decisão que ainda não foi tomada — e colocá-la no topo faria a tarefa
        // que ninguém classificou passar na frente da que alguém chamou de
        // crítica. Quem procura o que triar tem o contador no cabeçalho.
        $gravidade = array_flip(['critica', 'alta', 'media', 'baixa', 'nao_definida']);

        // A devolvida vem antes das outras da mesma prioridade (AC-351): a
        // volta de um portão zera o tempo na etapa, e pelo desempate ela caía
        // no fim da faixa como se fosse trabalho novo — sendo que carrega
        // revisão ou teste já investidos e há alguém esperando a segunda
        // passagem. A tarja de retorno é o que mantém a coluna legível: quem
        // lê de cima para baixo vê por que aquele card subiu.
        //
        // Chave composta em vez de `sortBy([closure, closure])`: essa forma
        // NÃO ordena por múltiplas chaves — ela considera só a última, e a
        // gravidade era silenciosamente ignorada.
        return sprintf(
            '%d-%d-%020d',
            $gravidade[$tarefa->prioridade] ?? count($gravidade),
            $tarefa->temRetorno() ? 0 : 1,
            $this->entrouNaEtapaEm($tarefa)->getTimestamp(),
        );
    }

    /**
     * Quando a tarefa entrou na etapa em que está: o evento ainda sem saída.
     * Tarefa que nunca se moveu conta a partir da criação — mesmo critério do
     * card (`_card.blade.php`).
     */
    private function entrouNaEtapaEm(Tarefa $tarefa)
    {
        return $tarefa->eventos->firstWhere('saiu_em', null)?->entrou_em ?? $tarefa->created_at;
    }
}
