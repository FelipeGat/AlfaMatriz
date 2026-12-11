<?php

use App\Http\Controllers\AgendaController;
use App\Http\Controllers\AuditoriaController;
use App\Http\Controllers\Auth\PrimeiroAcessoController;
use App\Http\Controllers\CadastroAuxiliarController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\CentralIaController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\CentroControleController;
use App\Http\Controllers\CentroCustoController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CobrancaController;
use App\Http\Controllers\CompromissoController;
use App\Http\Controllers\ContaController;
use App\Http\Controllers\ContaFinanceiraController;
use App\Http\Controllers\ContaFixaPagarController;
use App\Http\Controllers\ContaPagarController;
use App\Http\Controllers\FaturamentoController;
use App\Http\Controllers\FornecedorController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\ManutencaoController;
use App\Http\Controllers\PainelDoMonitorController;
use App\Http\Controllers\NotificacaoController;
use App\Http\Controllers\OQueEsperaVoceController;
use App\Http\Controllers\PainelController;
use App\Http\Controllers\PerfilController;
use App\Http\Controllers\PrecoAtacadoController;
use App\Http\Controllers\ProdutoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RelatorioController;
use App\Http\Controllers\RevendaController;
use App\Http\Controllers\SaudeController;
use App\Http\Controllers\SessaoController;
use App\Http\Controllers\SistemaController;
use App\Http\Controllers\SubcategoriaController;
use App\Http\Controllers\TarefaController;
use App\Http\Controllers\UsuarioController;
use Illuminate\Support\Facades\Route;

// A raiz não é tela: encaminha para a inicial de QUEM ABRE. Ela mandava todo
// mundo que não fosse revenda ao Centro de Controle, e quem não tem `dashboard`
// — o perfil comercial — recebia 403 ao digitar o endereço do painel. É o
// último dos quatro desvios a perguntar a `telaInicial()`, que existe
// exatamente para nenhum deles responder por conta própria.
//
// Visitante deslogado vai direto ao login, e não ao Centro de Controle para de
// lá ser expulso: o destino é o mesmo, com um salto a menos.
Route::get('/', fn () => redirect()->to(auth()->user()?->telaInicial() ?? route('login')));

// Fora do grupo autenticado de propósito: o deploy confere a saúde antes de
// existir qualquer sessão.
Route::get('/healthz', SaudeController::class)->name('healthz');

// Prévia visual de um agente da Central de IA: pelo código do link, e não
// pela sessão — a página roda em sandbox, sem cookie (App\Services\CentralIa\Previas).
Route::get('central-ia/previas/{chave}/{caminho}', [\App\Http\Controllers\CentralIaController::class, 'previa'])
    ->where('chave', '[A-Za-z0-9]{48}')->where('caminho', '.*')->middleware('throttle:240,1,central-ia-previa')->name('central-ia.previa');

// Token fresco para as telas de fora (login, senha esquecida): elas ficam
// abertas por horas e o token embutido no HTML vence junto com a sessão.
// Buscar aqui renova os dois de uma vez, porque a resposta também recria o
// cookie de sessão. Só faz sentido antes de entrar — sessão de quem já está
// dentro deve expirar mesmo.
Route::get('/csrf-token', fn () => response()->json(['token' => csrf_token()]))
    ->middleware('guest')
    ->name('csrf-token');

// AlfaRoom, chamada: a porta do CLIENTE, sem login. O código do link é a
// chave e vale enquanto a chamada está aberta (ChamadaConvidadoController).
Route::get('sala/{codigo}', [\App\Http\Controllers\ChamadaConvidadoController::class, 'show'])
    ->where('codigo', '[a-z0-9-]{8,20}')->middleware('throttle:60,1,alfaroom-sala')->name('alfaroom.convidado');
Route::post('sala/{codigo}/entrada', [\App\Http\Controllers\ChamadaConvidadoController::class, 'entrada'])
    ->where('codigo', '[a-z0-9-]{8,20}')->middleware('throttle:20,1,alfaroom-sala-entrada')->name('alfaroom.convidado.entrada');
// Antes de entrar (quem atende já está lá?) e, dentro, o sinal de presença a
// cada 20 s, que devolve o recado de quem atende. Limite folgado: num
// treinamento, a turma inteira pode sair pelo mesmo IP da empresa.
Route::get('sala/{codigo}/estado', [\App\Http\Controllers\ChamadaConvidadoController::class, 'estado'])
    ->where('codigo', '[a-z0-9-]{8,20}')->middleware('throttle:120,1,alfaroom-sala-estado')->name('alfaroom.convidado.estado');
Route::post('sala/{codigo}/presenca', [\App\Http\Controllers\ChamadaConvidadoController::class, 'presenca'])
    ->where('codigo', '[a-z0-9-]{8,20}')->middleware('throttle:120,1,alfaroom-sala-presenca')->name('alfaroom.convidado.presenca');

// A sessão vista de dentro do painel. Fora do grupo grande de propósito: as
// duas valem mesmo para quem o `conta-ativa` ou o `senha-em-dia` desviaria da
// tela que pediu — saber que o prazo está acabando, e sair, não dependem de a
// conta estar em dia. Ver `SessaoController`.
Route::middleware('auth')->group(function () {
    Route::get('sessao', [SessaoController::class, 'estado'])->name('sessao.estado');
    Route::post('sessao/encerrar', [SessaoController::class, 'encerrar'])->name('sessao.encerrar');
});

// `conta-ativa` e `senha-em-dia` no grupo inteiro, e não rota a rota: as duas
// regras valem para TUDO que está atrás do login, e uma lista de rotas seria
// uma lista para alguém esquecer de completar na próxima tela.
//
// Sobre o `,editar` que aparece em dezesseis rotas POST abaixo: o
// `ChecarPermissao` infere a ação do verbo, e para o POST ele responde
// "incluir". Está certo na maioria dos casos e ERRADO justamente onde mais
// importa — mover uma tarefa, mover um lead, dar baixa numa cobrança, bloquear
// uma licença e repor a senha de alguém não criam nada: mexem no que já
// existe. Sem fixar a ação, quem recebesse só "cadastrar" continuaria fazendo
// as dezesseis, e a separação entre cadastrar e editar (15/08/2026) valeria
// apenas para os formulários que usam PUT — ou seja, metade dela.
//
// A regra para decidir, quando entrar rota nova: o registro que esta rota toca
// já existia antes dela ser chamada? Se sim, é `editar`. `faturamento.gerar`,
// `contas-fixas-pagar.gerar`, `revendas.provisionar` e os `store` continuam em
// `incluir` porque a resposta ali é não.
Route::middleware(['auth', 'verified', 'conta-ativa', 'senha-em-dia'])->group(function () {
    // Troca obrigatória de senha. Isenta do `senha-em-dia` por nome, dentro do
    // próprio middleware — no grupo por causa das outras duas checagens.
    Route::get('primeiro-acesso', [PrimeiroAcessoController::class, 'edit'])
        ->name('senha.primeiro-acesso');
    Route::put('primeiro-acesso', [PrimeiroAcessoController::class, 'update'])
        ->name('senha.primeiro-acesso.update');

    // O chat do canto (T-715): uma conversa por tarefa, em qualquer tela. Ler
    // vale para quem já vê a tarefa; escrever repete as permissões da tarefa
    // (comentar: `tarefas` incluir; perguntar e responder: editar, no controller).
    Route::get('chat/resumo', [ChatController::class, 'resumo'])
        ->name('chat.resumo')->middleware('permissao:tarefas,ler');
    Route::post('chat/lidas', [ChatController::class, 'lidas'])
        ->name('chat.lidas')->middleware('permissao:tarefas,ler');
    Route::get('chat/{tarefa}', [ChatController::class, 'conversa'])
        ->name('chat.conversa')->whereNumber('tarefa')->middleware('permissao:tarefas,ler');
    Route::post('chat/{tarefa}', [ChatController::class, 'enviar'])
        ->name('chat.enviar')->whereNumber('tarefa')->middleware('permissao:tarefas');
    Route::post('chat/{tarefa}/participantes', [ChatController::class, 'adicionar'])
        ->name('chat.participantes')->whereNumber('tarefa')->middleware('permissao:tarefas');
    Route::put('chat/mensagens/{comentario}', [ChatController::class, 'corrigir'])
        ->name('chat.corrigir')->whereNumber('comentario')->middleware('permissao:tarefas');
    Route::delete('chat/mensagens/{comentario}', [ChatController::class, 'apagar'])
        ->name('chat.apagar')->whereNumber('comentario')->middleware('permissao:tarefas');

    // O sino não tem tela: o painel viaja com a sidebar, em todas as telas.
    // A única ação que chega ao servidor é dar por lido.
    Route::get('notificacoes/resumo', [NotificacaoController::class, 'resumo'])
        ->name('notificacoes.resumo');
    Route::get('notificacoes/lista', [NotificacaoController::class, 'lista'])
        ->name('notificacoes.lista');
    Route::post('notificacoes/lidas', [NotificacaoController::class, 'marcarLidas'])
        ->name('notificacoes.lidas');
    // Uma a uma (Felipe, 22/10/2026): abrir o aviso dá por lido e leva aonde ele se resolve;
    // o "lida" marca sem sair da tela.
    Route::get('notificacoes/{notificacao}/abrir', [NotificacaoController::class, 'abrir'])->whereNumber('notificacao')
        ->name('notificacoes.abrir');
    Route::post('notificacoes/{notificacao}/lida', [NotificacaoController::class, 'marcarLida'])->whereNumber('notificacao')
        ->name('notificacoes.lida');
    // O Desfazer do "Tratado" em Acompanhamentos (07/11/2026).
    Route::post('notificacoes/{notificacao}/nao-lida', [NotificacaoController::class, 'marcarNaoLida'])->whereNumber('notificacao')
        ->name('notificacoes.nao-lida');
    Route::post('notificacoes/som', [NotificacaoController::class, 'som'])
        ->name('notificacoes.som');

    // O tutorial das novidades (T-715): grava só na própria conta que ela já viu.
    Route::post('tutorial/visto', [NotificacaoController::class, 'tutorialVisto'])
        ->name('tutorial.visto');

    // O aviso "O que espera você" (#300): a moldura o busca depois de a tela
    // carregar. `ler` também no POST: "Ok, vi" grava na própria conta, não
    // mexe em tarefa nenhuma.
    Route::get('o-que-espera-voce/aviso', [OQueEsperaVoceController::class, 'aviso'])
        ->name('espera.aviso')
        ->middleware('permissao:tarefas,ler');
    Route::get('o-que-espera-voce/listas', [OQueEsperaVoceController::class, 'listas'])
        ->name('espera.listas')
        ->middleware('permissao:tarefas,ler');
    Route::post('o-que-espera-voce/visto',[OQueEsperaVoceController::class, 'visto'])
        ->name('espera.visto')
        ->middleware('permissao:tarefas,ler');

    Route::get('/centro-controle', [CentroControleController::class, 'index'])->name('centro-controle')
        ->middleware('permissao:dashboard');
    Route::get('/dashboard', [PainelController::class, 'index'])->name('dashboard')
        ->middleware('permissao:dashboard');
    // `dashboard_comercial`, e não `dashboard`: aquele fala do dinheiro da
    // casa (saldo em caixa, MRR de atacado) e este é só o funil — separação
    // de 15/08/2026 para dar painel ao perfil Comercial sem dar visão do
    // caixa da empresa. O CONTROLLER decide, dentro da própria permissão
    // liberada, se a pessoa vê a empresa inteira ou só a própria mesa
    // (`User::temEscopoComercial()`).
    Route::get('/comercial', [PainelController::class, 'comercial'])->name('comercial')
        ->middleware('permissao:dashboard_comercial');
    // Definir a meta de OUTRA pessoa é gestão, não vendas — por isso
    // `dashboard` (o painel da empresa inteira) e não `dashboard_comercial`.
    Route::post('/comercial/metas', [PainelController::class, 'salvarMeta'])->name('comercial.metas.salvar')
        ->middleware('permissao:dashboard,editar');
    // `relatorios` é recurso próprio (ver `PerfilPermissaoSeeder`): a tela
    // atravessa as quatro áreas e mostra o dinheiro da casa, então a porta não
    // podia pegar carona em nenhuma permissão de área. A seção vai na query
    // (`?secao=financeiro`), não na rota — é a mesma tela com outro recorte,
    // como o `?aba=` de Produtos e Usuários.
    Route::get('/relatorios', [RelatorioController::class, 'index'])->name('relatorios.index')
        ->middleware('permissao:relatorios');
    // Exportar pede `imprimir`, como o download de anexos das telas
    // financeiras: levar o dado embora é mais que ler a tela. A prévia pede o
    // mesmo — ela é o próprio documento, só que aberto no navegador.
    Route::get('/relatorios/exportar', [RelatorioController::class, 'exportar'])->name('relatorios.exportar')
        ->middleware('permissao:relatorios,imprimir');
    Route::get('/relatorios/exportar/previa', [RelatorioController::class, 'previa'])->name('relatorios.previa')
        ->middleware('permissao:relatorios,imprimir');

    Route::get('produtos', [ProdutoController::class, 'index'])->name('produtos.index')
        ->middleware('permissao:sistemas');
    // Não há `produtos.update`: versão, responsável e roadmap se editam na tela
    // do sistema (`sistemas.update`), que é a única com formulário para eles.
    // O endpoint existiu sem view que o chamasse e sem teste — a rota registrada
    // era a única ocorrência dele no repositório inteiro.

    Route::get('leads', [LeadController::class, 'index'])->name('leads.index')
        ->middleware('permissao:leads');
    Route::post('leads', [LeadController::class, 'store'])->name('leads.store')
        ->middleware('permissao:leads');
    Route::put('leads/{lead}', [LeadController::class, 'update'])->name('leads.update')
        ->middleware('permissao:leads');
    Route::post('leads/{lead}/mover', [LeadController::class, 'mover'])->name('leads.mover')
        ->middleware('permissao:leads,editar');
    Route::delete('leads/{lead}', [LeadController::class, 'destroy'])->name('leads.destroy')
        ->middleware('permissao:leads');

    // O painel de detalhamento do lead: histórico da conversa e provas
    // (print de e-mail/WhatsApp) — o mesmo par comentário+anexo que a Tarefa
    // já tem, para o lead deixar de ser só um card com nome e valor.
    Route::post('leads/{lead}/comentarios', [LeadController::class, 'comentar'])->name('leads.comentarios.store')
        ->middleware('permissao:leads,editar');
    Route::post('leads/{lead}/anexos', [LeadController::class, 'anexarArquivo'])->name('leads.anexos.store')
        ->middleware('permissao:leads,editar');
    Route::get('lead-anexos/{anexo}', [LeadController::class, 'verAnexo'])->name('leads.anexos.ver')
        ->middleware('permissao:leads');
    Route::delete('lead-anexos/{anexo}', [LeadController::class, 'excluirAnexo'])->name('leads.anexos.destroy')
        ->middleware('permissao:leads,editar');

    /*
     * Agenda — prazos de tarefas e compromissos do time (§19 do redesign).
     *
     * `permissao:agenda` e não `permissao:tarefas`: a tela mostra nome, horário
     * e pauta de reunião, e o perfil de exibição — o monitor da parede — lê o
     * quadro sem nunca ter negociado isso. Ver
     * `2026_09_18_092000_permissao_de_agenda.php`.
     */
    Route::get('agenda', [AgendaController::class, 'index'])->name('agenda.index')
        ->middleware('permissao:agenda');

    // Secretário (docs/specs/secretario-executivo): itens PESSOAIS, sem id de
    // usuário na rota — é sempre a conta logada; o de outra conta dá 404.
    Route::prefix('secretario')->name('secretario.')->middleware('throttle:120,1,secretario')->group(function () {
        Route::get('/', [\App\Http\Controllers\SecretarioController::class, 'meuDia'])->name('meu-dia')->middleware('permissao:secretario,ler');
        Route::get('itens', [\App\Http\Controllers\SecretarioController::class, 'itens'])->name('itens')->middleware('permissao:secretario,ler');
        Route::post('interpretar', [\App\Http\Controllers\SecretarioController::class, 'interpretar'])->name('interpretar')->middleware('permissao:secretario,incluir');
        Route::post('propostas/{proposta}/confirmar', [\App\Http\Controllers\SecretarioController::class, 'confirmar'])->whereNumber('proposta')->name('propostas.confirmar')->middleware('permissao:secretario,incluir');
        Route::post('propostas/{proposta}/descartar', [\App\Http\Controllers\SecretarioController::class, 'descartar'])->whereNumber('proposta')->name('propostas.descartar')->middleware('permissao:secretario,incluir');
        Route::post('itens/{item}/acao', [\App\Http\Controllers\SecretarioController::class, 'acao'])->whereNumber('item')->name('itens.acao')->middleware('permissao:secretario,editar');
        Route::post('itens/{item}/reagendar', [\App\Http\Controllers\SecretarioController::class, 'reagendar'])->whereNumber('item')->name('itens.reagendar')->middleware('permissao:secretario,editar');
        Route::post('anotacoes', [\App\Http\Controllers\SecretarioController::class, 'anotar'])->name('anotacoes')->middleware('permissao:secretario,incluir');
        Route::post('anotacoes/{item}/arquivar', [\App\Http\Controllers\SecretarioController::class, 'arquivarAnotacao'])->whereNumber('item')->name('anotacoes.arquivar')->middleware('permissao:secretario,editar');
        Route::get('configuracoes', [\App\Http\Controllers\SecretarioController::class, 'configuracoes'])->name('configuracoes')->middleware('permissao:secretario,ler');
        Route::put('configuracoes', [\App\Http\Controllers\SecretarioController::class, 'salvarConfiguracoes'])->name('configuracoes.salvar')->middleware('permissao:secretario,editar');
        // Etapa 2 (docs/specs/secretario-agenda): agenda consolidada e a conta Google da própria pessoa.
        Route::get('agenda', [\App\Http\Controllers\SecretarioGoogleController::class, 'visao'])->name('agenda')->middleware('permissao:secretario,ler');
        Route::get('agenda/eventos', [\App\Http\Controllers\SecretarioGoogleController::class, 'eventos'])->name('agenda.eventos')->middleware('permissao:secretario,ler');
        Route::post('agenda/eventos', [\App\Http\Controllers\SecretarioGoogleController::class, 'novoEvento'])->name('agenda.novo')->middleware('permissao:secretario,incluir');
        Route::get('google/conectar', [\App\Http\Controllers\SecretarioGoogleController::class, 'conectar'])->name('google.conectar')->middleware('permissao:secretario,editar');
        Route::get('google/retorno', [\App\Http\Controllers\SecretarioGoogleController::class, 'retorno'])->name('google.retorno')->middleware('permissao:secretario,editar');
        Route::post('google/desconectar', [\App\Http\Controllers\SecretarioGoogleController::class, 'desconectar'])->name('google.desconectar')->middleware('permissao:secretario,editar');
        Route::post('google/sincronizar', [\App\Http\Controllers\SecretarioGoogleController::class, 'sincronizar'])->name('google.sincronizar')->middleware('permissao:secretario,editar');
        Route::put('google/agendas/{agenda}', [\App\Http\Controllers\SecretarioGoogleController::class, 'agenda'])->whereNumber('agenda')->name('google.agendas')->middleware('permissao:secretario,editar');
        // Etapa 4 (docs/specs/secretario-reunioes): reuniões por áudio.
        Route::get('reunioes', [\App\Http\Controllers\SecretarioReunioesController::class, 'index'])->name('reunioes.index')->middleware('permissao:secretario,ler');
        Route::post('reunioes', [\App\Http\Controllers\SecretarioReunioesController::class, 'enviar'])->name('reunioes.enviar')->middleware('permissao:secretario,incluir');
        Route::patch('reunioes/{reuniao}/produto', [\App\Http\Controllers\SecretarioReunioesController::class, 'produto'])->whereNumber('reuniao')->name('reunioes.produto')->middleware('permissao:secretario,editar');
        Route::put('reunioes/{reuniao}/participantes', [\App\Http\Controllers\SecretarioReunioesController::class, 'participantes'])->whereNumber('reuniao')->name('reunioes.participantes')->middleware('permissao:secretario,editar');
        Route::post('reunioes/{reuniao}/agendar', [\App\Http\Controllers\SecretarioReunioesController::class, 'agendar'])->whereNumber('reuniao')->name('reunioes.agendar')->middleware('permissao:secretario,editar');
        Route::patch('reunioes/{reuniao}/empresa', [\App\Http\Controllers\SecretarioReunioesController::class, 'empresa'])->whereNumber('reuniao')->name('reunioes.empresa')->middleware('permissao:secretario,editar');
        Route::get('reunioes/{reuniao}', [\App\Http\Controllers\SecretarioReunioesController::class, 'mostrar'])->whereNumber('reuniao')->name('reunioes.mostrar')->middleware('permissao:secretario,ler');
        Route::get('reunioes/{reuniao}/ata', [\App\Http\Controllers\SecretarioReunioesController::class, 'ata'])->whereNumber('reuniao')->name('reunioes.ata')->middleware('permissao:secretario,ler');
        Route::post('reunioes/{reuniao}/analisar', [\App\Http\Controllers\SecretarioReunioesController::class, 'analisarDeNovo'])->whereNumber('reuniao')->name('reunioes.analisar')->middleware('permissao:secretario,editar');
        Route::post('reunioes/{reuniao}/aprovar-lote', [\App\Http\Controllers\SecretarioReunioesController::class, 'aprovarLote'])->whereNumber('reuniao')->name('reunioes.aprovar-lote')->middleware('permissao:secretario,editar');
        Route::post('reunioes/propostas/{proposta}', [\App\Http\Controllers\SecretarioReunioesController::class, 'proposta'])->whereNumber('proposta')->name('reunioes.proposta')->middleware('permissao:secretario,editar');
        // Etapa 5 (docs/specs/secretario-emails-gestor): caixas IMAP só de leitura e mensagens.
        $em = \App\Http\Controllers\SecretarioEmailsController::class;
        Route::get('emails', [$em, 'index'])->name('emails.index')->middleware('permissao:secretario,ler');
        Route::post('emails/contas/testar', [$em, 'testar'])->name('emails.testar')->middleware(['permissao:secretario,editar', 'throttle:10,1']);
        Route::post('emails/contas', [$em, 'cadastrar'])->name('emails.cadastrar')->middleware(['permissao:secretario,editar', 'throttle:10,1']);
        Route::delete('emails/contas/{conta}', [$em, 'remover'])->whereNumber('conta')->name('emails.remover')->middleware('permissao:secretario,excluir');
        Route::post('emails/contas/{conta}/ler', [$em, 'ler'])->whereNumber('conta')->name('emails.ler')->middleware(['permissao:secretario,editar', 'throttle:10,1']);
        Route::post('emails/{email}/rascunho', [$em, 'rascunho'])->whereNumber('email')->name('emails.rascunho')->middleware('permissao:secretario,incluir');
        Route::get('emails/{email}/texto', [$em, 'texto'])->whereNumber('email')->name('emails.texto')->middleware(['permissao:secretario,ler', 'throttle:60,1,secretario-email-texto']);
        Route::post('emails/previas', [$em, 'previas'])->name('emails.previas')->middleware(['permissao:secretario,ler', 'throttle:20,1,secretario-email-previas']);
        Route::post('emails/{email}/favorito', [$em, 'favoritar'])->whereNumber('email')->name('emails.favorito')->middleware('permissao:secretario,editar');
        Route::post('emails/{email}/lembrar', [$em, 'lembrar'])->whereNumber('email')->name('emails.lembrar')->middleware('permissao:secretario,incluir');
        // Etapa 6 (docs/specs/secretario-memoria): busca no histórico, só leitura.
        Route::get('memoria', [\App\Http\Controllers\SecretarioMemoriaController::class, 'index'])->name('memoria')->middleware('permissao:secretario,ler');
        Route::post('memoria/sintese', [\App\Http\Controllers\SecretarioMemoriaController::class, 'sintese'])->name('memoria.sintese')->middleware(['permissao:secretario,incluir', 'throttle:10,1']);
        // Etapa 7 (docs/specs/secretario-acompanhamento): acompanhamentos e as regras deles.
        $ac = \App\Http\Controllers\SecretarioAcompanhamentosController::class;
        Route::get('acompanhamentos', [$ac, 'index'])->name('acompanhamentos')->middleware('permissao:secretario,ler');
        Route::put('acompanhamentos/regras', [$ac, 'salvarRegras'])->name('acompanhamentos.regras')->middleware('permissao:secretario,editar');
        Route::post('acompanhamentos/{acompanhamento}/resolver', [$ac, 'resolver'])->whereNumber('acompanhamento')->name('acompanhamentos.resolver')->middleware('permissao:secretario,editar');
        Route::post('acompanhamentos/pontos', [$ac, 'lancarPonto'])->name('acompanhamentos.pontos')->middleware('permissao:secretario,incluir');
        Route::post('acompanhamentos/pontos/{item}/concluir', [$ac, 'concluirPonto'])->whereNumber('item')->name('acompanhamentos.pontos.concluir')->middleware('permissao:secretario,editar');
        Route::post('acompanhamentos/{acompanhamento}/adiar', [$ac, 'adiar'])->whereNumber('acompanhamento')->name('acompanhamentos.adiar')->middleware('permissao:secretario,editar');
        // VixOrganize (docs/specs/secretario-vixorganize): desligado em 31/10/2026, quando o
        // Matriz ficou só com a Alfa e o Grupo Soluções. O código fica; as rotas, comentadas.
        // $vo = \App\Http\Controllers\SecretarioVixOrganizeController::class;
        // Route::get('vixorganize', [$vo, 'index'])->name('vixorganize')->middleware('permissao:secretario,ler');
        // Route::post('vixorganize/conexao', [$vo, 'conectar'])->name('vixorganize.conectar')->middleware(['permissao:secretario,editar', 'throttle:10,1']);
        // Route::delete('vixorganize/conexao', [$vo, 'desconectar'])->name('vixorganize.desconectar')->middleware('permissao:secretario,excluir');
        // Route::post('vixorganize/atualizar', [$vo, 'atualizar'])->name('vixorganize.atualizar')->middleware(['permissao:secretario,ler', 'throttle:10,1']);
        // Route::post('vixorganize/projetos', [$vo, 'criarProjeto'])->name('vixorganize.projetos')->middleware('permissao:secretario,incluir');
        // Route::post('vixorganize/projetos/{projeto}/status', [$vo, 'status'])->where('projeto', '[a-z0-9-]+')->name('vixorganize.status')->middleware('permissao:secretario,editar');
        // Route::post('vixorganize/projetos/{projeto}/passos', [$vo, 'novoPasso'])->where('projeto', '[a-z0-9-]+')->name('vixorganize.passos')->middleware('permissao:secretario,incluir');
        // Route::post('vixorganize/projetos/{projeto}/passos/{passo}/marcar', [$vo, 'marcar'])->where('projeto', '[a-z0-9-]+')->whereNumber('passo')->name('vixorganize.marcar')->middleware('permissao:secretario,editar');
        // Route::post('vixorganize/projetos/{projeto}/passos/{passo}/registro', [$vo, 'registrar'])->where('projeto', '[a-z0-9-]+')->whereNumber('passo')->name('vixorganize.registrar')->middleware('permissao:secretario,incluir');
    });

    // Central de IA. Sem id de conversa na rota: é sempre a da conta logada.
    // O poll da tela bate a cada 5 s, daí o teto de leitura folgado.
    Route::get('central-ia', [CentralIaController::class, 'index'])->name('central-ia.index')
        ->middleware('permissao:central_ia');
    // O cockpit faz três polls (painel, conversa, tarefas) a cada 5 s.
    //
    // Cada `throttle` leva um PREFIXO próprio: sem ele, o Laravel conta todas
    // as rotas da mesma conta num balde só — e os polls da tela, somados ao
    // runner (que usa a mesma conta, a cada 3 s), estouravam o limite de 20
    // do envio: a mensagem ficava em "aguardando confirmação" com 429.
    // Aconteceu com o dono em 10/10/2026.
    Route::get('central-ia/painel', [CentralIaController::class, 'painel'])->name('central-ia.painel')
        ->middleware(['permissao:central_ia', 'throttle:90,1,central-ia-painel']);
    // Conectar minha máquina (T-374): a pessoa gera o código de instalação
    // e desconecta as próprias máquinas, sem artisan no servidor.
    Route::get('central-ia/maquinas', [\App\Http\Controllers\CentralIaMaquinasController::class, 'index'])->name('central-ia.maquinas')
        ->middleware(['permissao:central_ia', 'throttle:60,1,central-ia-maquinas']);
    Route::post('central-ia/maquinas/instalacao', [\App\Http\Controllers\CentralIaMaquinasController::class, 'instalacao'])->name('central-ia.maquinas.instalacao')
        ->middleware(['permissao:central_ia_agentes,incluir', 'throttle:10,1,central-ia-maquinas-codigo']);
    Route::delete('central-ia/maquinas/{token}', [\App\Http\Controllers\CentralIaMaquinasController::class, 'desconectar'])->whereNumber('token')->name('central-ia.maquinas.desconectar')
        ->middleware(['permissao:central_ia_agentes,incluir', 'throttle:20,1,central-ia-maquinas-desconectar']);
    Route::put('central-ia/preferencias', [CentralIaController::class, 'preferencias'])->name('central-ia.preferencias')
        ->middleware(['permissao:central_ia,editar', 'throttle:20,1,central-ia-preferencias']);
    Route::post('central-ia/chats/arquivar', [CentralIaController::class, 'arquivarChats'])->name('central-ia.chats.arquivar')
        ->middleware(['permissao:central_ia,editar', 'throttle:20,1,central-ia-arquivar']);
    Route::get('central-ia/relatorio', [CentralIaController::class, 'relatorio'])->name('central-ia.relatorio')->middleware(['permissao:central_ia', 'throttle:90,1,central-ia-relatorio']);
    Route::get('central-ia/administracao', [CentralIaController::class, 'administracao'])->name('central-ia.administracao')
        ->middleware(['permissao:central_ia', 'throttle:90,1,central-ia-admin']);
    Route::put('central-ia/usuarios/{usuario}/politica', [CentralIaController::class, 'politicaUsuario'])->whereNumber('usuario')->name('central-ia.usuarios.politica')
        ->middleware(['permissao:central_ia', 'throttle:20,1,central-ia-politica']);
    Route::get('central-ia/pulso', [CentralIaController::class, 'pulso'])->name('central-ia.pulso')
        ->middleware(['permissao:central_ia', 'throttle:20,1,central-ia-pulso']);
    Route::get('central-ia/mensagens', [CentralIaController::class, 'mensagens'])->name('central-ia.mensagens')
        ->middleware(['permissao:central_ia', 'throttle:90,1,central-ia-mensagens']);
    Route::get('central-ia/projetos/{projeto}/tarefas', [CentralIaController::class, 'tarefas'])->name('central-ia.tarefas')
        ->middleware(['permissao:central_ia', 'throttle:90,1,central-ia-tarefas'])->where('projeto', '[A-Za-z0-9._-]+');
    Route::post('central-ia/projetos/{projeto}/fixar', [CentralIaController::class, 'fixar'])->name('central-ia.fixar')
        ->middleware('permissao:central_ia,editar')->where('projeto', '[A-Za-z0-9._-]+');
    Route::post('central-ia/grupos', [CentralIaController::class, 'criarGrupo'])->name('central-ia.grupos.criar')
        ->middleware('permissao:central_ia,editar');
    Route::put('central-ia/grupos/{grupo}', [CentralIaController::class, 'renomearGrupo'])->name('central-ia.grupos.renomear')
        ->middleware('permissao:central_ia,editar')->whereNumber('grupo');
    Route::delete('central-ia/grupos/{grupo}', [CentralIaController::class, 'apagarGrupo'])->name('central-ia.grupos.apagar')
        ->middleware('permissao:central_ia,editar')->whereNumber('grupo');
    Route::post('central-ia/projetos/{projeto}/grupo', [CentralIaController::class, 'grupoDoProjeto'])->name('central-ia.projetos.grupo')
        ->middleware('permissao:central_ia,editar')->where('projeto', '[A-Za-z0-9._-]+');
    // Chats Business: chat contínuo por assunto (docs/specs/chats-business).
    Route::post('central-ia/assuntos', [CentralIaController::class, 'criarAssunto'])->name('central-ia.assuntos.criar')
        ->middleware(['permissao:central_ia,incluir', 'throttle:30,1,central-ia-assuntos']);
    Route::post('central-ia/assuntos/semear', [CentralIaController::class, 'semearAssunto'])->name('central-ia.assuntos.semear')
        ->middleware(['permissao:central_ia,incluir', 'throttle:10,1,central-ia-semear']);
    Route::get('central-ia/assuntos/{assunto}/memoria', [CentralIaController::class, 'memoriaDoAssunto'])->name('central-ia.assuntos.memoria')
        ->middleware(['permissao:central_ia', 'throttle:120,1,central-ia-memoria'])->whereNumber('assunto');
    Route::put('central-ia/assuntos/{assunto}/memoria', [CentralIaController::class, 'corrigirMemoria'])->name('central-ia.assuntos.memoria.salvar')
        ->middleware(['permissao:central_ia,editar', 'throttle:60,1,central-ia-memoria'])->whereNumber('assunto');
    Route::put('central-ia/assuntos/{assunto}', [CentralIaController::class, 'salvarAssunto'])->name('central-ia.assuntos.salvar')
        ->middleware(['permissao:central_ia,editar', 'throttle:60,1,central-ia-assuntos'])->whereNumber('assunto');
    Route::post('central-ia/sessoes/continuar', [CentralIaController::class, 'continuarSessao'])->name('central-ia.sessoes.continuar')
        ->middleware(['permissao:central_ia,incluir', 'throttle:20,1,central-ia-continuar']);
    Route::post('central-ia/tarefas/{tarefa}/ponto', [CentralIaController::class, 'salvarPonto'])->name('central-ia.tarefas.ponto')
        ->middleware(['permissao:central_ia,incluir', 'throttle:10,1,central-ia-ponto'])->whereNumber('tarefa');
    Route::post('central-ia/tarefas/{tarefa}/status', [CentralIaController::class, 'statusDaTarefa'])->name('central-ia.tarefas.status')
        ->middleware('permissao:central_ia,editar')->whereNumber('tarefa');
    Route::post('central-ia/anexos', [CentralIaController::class, 'anexar'])->name('central-ia.anexos.criar')
        ->middleware(['permissao:central_ia,incluir', 'throttle:30,1,central-ia-anexos']);
    Route::get('central-ia/anexos/{anexo}', [CentralIaController::class, 'baixarAnexo'])->name('central-ia.anexos.baixar')
        ->middleware('permissao:central_ia')->whereUuid('anexo');
    // O código que a MÁQUINA da pessoa mandou ao Telegram dela: guardado até
    // o runner buscar; quem confere é ele (contracts/confirmacao.md).
    // POPs das IAs: só da própria conta (ver App\Services\CentralIa\Pops).
    Route::post('central-ia/pops', [CentralIaController::class, 'salvarPop'])->name('central-ia.pops.criar')
        ->middleware(['permissao:central_ia,editar', 'throttle:30,1,central-ia-pops']);
    Route::put('central-ia/pops/{pop}', [CentralIaController::class, 'salvarPop'])->name('central-ia.pops.salvar')
        ->middleware(['permissao:central_ia,editar', 'throttle:30,1,central-ia-pops'])->whereNumber('pop');
    Route::delete('central-ia/pops/{pop}', [CentralIaController::class, 'apagarPop'])->name('central-ia.pops.apagar')
        ->middleware(['permissao:central_ia,editar', 'throttle:30,1,central-ia-pops'])->whereNumber('pop');
    Route::post('central-ia/execucoes/{execucao}/confirmar', [CentralIaController::class, 'confirmar'])->name('central-ia.execucoes.confirmar')
        ->middleware(['permissao:central_ia,incluir', 'throttle:10,1,central-ia-confirmar'])->whereNumber('execucao');
    Route::post('central-ia/execucoes/{execucao}/passar-na-frente', [CentralIaController::class, 'passarNaFrente'])->name('central-ia.execucoes.passar-na-frente')
        ->middleware(['permissao:central_ia,incluir', 'throttle:10,1,central-ia-passar'])->whereNumber('execucao');
    Route::post('central-ia/mensagens', [CentralIaController::class, 'enviar'])->name('central-ia.enviar')
        ->middleware(['permissao:central_ia,incluir', 'throttle:20,1,central-ia-enviar']);
    // Parear e desparear o Telegram mexem no canal, não criam conversa: `editar`.
    Route::post('central-ia/canal', [CentralIaController::class, 'canal'])->name('central-ia.canal')
        ->middleware(['permissao:central_ia,editar', 'throttle:20,1,central-ia-canal']);
    // O bot de cada pessoa (T-374): guardar confere o token no Telegram, por
    // isso o limite curto.
    Route::put('central-ia/telegram/bot', [CentralIaController::class, 'salvarBotTelegram'])->name('central-ia.telegram.bot')
        ->middleware(['permissao:central_ia,editar', 'throttle:6,1,central-ia-telegram-bot']);
    Route::delete('central-ia/telegram/bot', [CentralIaController::class, 'removerBotTelegram'])->name('central-ia.telegram.bot.remover')
        ->middleware(['permissao:central_ia,editar', 'throttle:6,1,central-ia-telegram-bot']);
    Route::post('central-ia/telegram/codigo', [CentralIaController::class, 'codigoTelegram'])->name('central-ia.telegram.codigo')
        ->middleware(['permissao:central_ia,editar', 'throttle:6,1,central-ia-telegram']);
    Route::delete('central-ia/telegram', [CentralIaController::class, 'desvincularTelegram'])->name('central-ia.telegram.desvincular')
        ->middleware('permissao:central_ia,editar');
    Route::get('agenda/dia/{data}', [AgendaController::class, 'dia'])->name('agenda.dia')
        ->middleware('permissao:agenda')
        ->where('data', '\\d{4}-\\d{2}-\\d{2}');
    Route::get('agenda/tarefas/{tarefa}', [AgendaController::class, 'tarefa'])->name('agenda.tarefa')
        ->middleware('permissao:agenda');

    // Remarcar prazo é TRIAGEM, e a rota confere isso por dentro — o
    // middleware `editar` deixaria passar o membro, que edita a agenda dele
    // mas não decide a data do trabalho dos outros.
    Route::post('agenda/tarefas/{tarefa}/reagendar', [AgendaController::class, 'reagendar'])
        ->name('agenda.reagendar')
        ->middleware('permissao:agenda,editar');

    // Reservar tempo pende da TAREFA (é ela que ganha a hora) e só devolve o
    // rascunho: quem cria é o `compromissos.store` de sempre. Ver o controller.
    Route::get('agenda/tarefas/{tarefa}/reservar', [CompromissoController::class, 'reservarTempo'])
        ->name('agenda.reservar')
        ->middleware('permissao:agenda,incluir');

    Route::post('compromissos', [CompromissoController::class, 'store'])->name('compromissos.store')
        ->middleware('permissao:agenda,incluir');
    Route::get('compromissos/conflitos', [CompromissoController::class, 'conflitos'])
        ->name('compromissos.conflitos')
        ->middleware('permissao:agenda');
    Route::put('compromissos/{compromisso}', [CompromissoController::class, 'update'])
        ->name('compromissos.update')
        ->middleware('permissao:agenda,editar');
    Route::delete('compromissos/{compromisso}', [CompromissoController::class, 'destroy'])
        ->name('compromissos.destroy')
        ->middleware('permissao:agenda,editar');

    // "Virar tarefa" não tem rota própria desde a #204: o botão da Agenda abre
    // a Nova tarefa do quadro (`tarefas.index?de_compromisso=`), e o vínculo é
    // gravado no `tarefas.store` — que pede a porta do quadro, como pedia aqui.

    // Suporte pelo WhatsApp (docs/specs/suporte-pedro-whatsapp).
    $sup = \App\Http\Controllers\SuporteConversasController::class;
    Route::get('suporte/whatsapp/marca', [$sup, 'marca'])->name('suporte.marca')->middleware('permissao:suporte,ler');
    Route::get('suporte/whatsapp/{conversa?}', [$sup, 'index'])->whereNumber('conversa')->name('suporte.conversas')->middleware('permissao:suporte,ler');
    Route::get('suporte/whatsapp/midia/{mensagem}', [$sup, 'midia'])->whereNumber('mensagem')->name('suporte.midia')->middleware('permissao:suporte,ler');
    Route::post('suporte/whatsapp/{conversa}/responder', [$sup, 'responder'])->whereNumber('conversa')->name('suporte.responder')->middleware('permissao:suporte,editar');
    Route::post('suporte/whatsapp/{conversa}/assumir', [$sup, 'assumir'])->whereNumber('conversa')->name('suporte.assumir')->middleware('permissao:suporte,editar');
    Route::post('suporte/whatsapp/{conversa}/encerrar', [$sup, 'encerrar'])->whereNumber('conversa')->name('suporte.encerrar')->middleware('permissao:suporte,editar');
    Route::post('suporte/whatsapp/{conversa}/devolver', [$sup, 'devolver'])->whereNumber('conversa')->name('suporte.devolver')->middleware('permissao:suporte,editar');
    Route::post('suporte/whatsapp/{conversa}/vincular', [$sup, 'vincular'])->whereNumber('conversa')->name('suporte.vincular')->middleware('permissao:suporte,editar');
    Route::post('suporte/whatsapp/{conversa}/gestor', [$sup, 'gestorNumero'])->whereNumber('conversa')->name('suporte.gestor-numero')->middleware('permissao:suporte,editar');
    // O que o Pedro sabe do negócio (docs/specs/suporte-pedro-whatsapp/conhecimento.md): todos com `suporte` veem; só os editores e quem administra o Pedro alteram.
    Route::get('suporte/pedro', [\App\Http\Controllers\SuporteConhecimentoController::class, 'index'])->name('suporte.pedro')->middleware('permissao:suporte,ler');
    Route::post('suporte/pedro/acessos', [\App\Http\Controllers\SuporteConhecimentoController::class, 'acessos'])->name('suporte.pedro.acessos')->middleware('permissao:suporte,editar');
    Route::post('suporte/pedro/empresa', [\App\Http\Controllers\SuporteConhecimentoController::class, 'empresa'])->name('suporte.pedro.empresa')->middleware('permissao:suporte,editar');
    // A agenda automática do Pedro (docs/specs/pedro-agenda-automatica): todos com `suporte` veem; mudar é só de quem administra o Pedro (Decision 16).
    $agendaAuto = \App\Http\Controllers\SuporteAgendaAutomaticaController::class;
    Route::get('suporte/agenda-automatica', [$agendaAuto, 'index'])->name('suporte.agenda-automatica')->middleware('permissao:suporte,ler');
    Route::post('suporte/agenda-automatica/destinatarios', [$agendaAuto, 'incluir'])->name('suporte.agenda-automatica.incluir')->middleware('permissao:suporte,editar');
    Route::post('suporte/agenda-automatica/destinatarios/{destinatario}', [$agendaAuto, 'mudar'])->whereNumber('destinatario')->name('suporte.agenda-automatica.mudar')->middleware('permissao:suporte,editar');
    Route::post('suporte/agenda-automatica/configuracao', [$agendaAuto, 'configurar'])->name('suporte.agenda-automatica.configurar')->middleware('permissao:suporte,editar');
    Route::post('suporte/agenda-automatica/previa', [$agendaAuto, 'previa'])->name('suporte.agenda-automatica.previa')->middleware('permissao:suporte,editar');
    // A base do suporte que o Pedro consulta e os atendimentos alimentam (T-476; base-do-suporte.md).
    $base = \App\Http\Controllers\SuporteBaseController::class;
    Route::get('suporte/base', [$base, 'index'])->name('suporte.base')->middleware('permissao:suporte,ler');
    Route::get('suporte/base/nova', [$base, 'nova'])->name('suporte.base.nova')->middleware('permissao:suporte,editar');
    Route::post('suporte/base', [$base, 'criar'])->name('suporte.base.criar')->middleware('permissao:suporte,editar');
    Route::get('suporte/base/{nota}', [$base, 'ver'])->whereNumber('nota')->name('suporte.base.ver')->middleware('permissao:suporte,ler');
    Route::post('suporte/base/{nota}', [$base, 'salvar'])->whereNumber('nota')->name('suporte.base.salvar')->middleware('permissao:suporte,editar');
    Route::post('suporte/base/{nota}/confirmar', [$base, 'confirmar'])->whereNumber('nota')->name('suporte.base.confirmar')->middleware('permissao:suporte,editar');
    Route::post('suporte/base/{nota}/descartar', [$base, 'descartar'])->whereNumber('nota')->name('suporte.base.descartar')->middleware('permissao:suporte,editar');
    Route::post('suporte/base/{nota}/validar', [$base, 'validar'])->whereNumber('nota')->name('suporte.base.validar')->middleware('permissao:suporte,editar');
    Route::post('suporte/base/{nota}/conhecimento', [$base, 'conhecimento'])->whereNumber('nota')->name('suporte.base.conhecimento')->middleware('permissao:suporte,editar');
    Route::post('suporte/base/{nota}/apagar', [$base, 'apagar'])->whereNumber('nota')->name('suporte.base.apagar')->middleware('permissao:suporte,editar');
    Route::post('suporte/pedro/roteiros', [\App\Http\Controllers\SuporteConhecimentoController::class, 'salvar'])->name('suporte.pedro.roteiro.novo')->middleware('permissao:suporte,editar');
    Route::post('suporte/pedro/roteiros/{roteiro}', [\App\Http\Controllers\SuporteConhecimentoController::class, 'salvar'])->whereNumber('roteiro')->name('suporte.pedro.roteiro')->middleware('permissao:suporte,editar');
    Route::post('suporte/pedro/roteiros/{roteiro}/apagar', [\App\Http\Controllers\SuporteConhecimentoController::class, 'apagar'])->whereNumber('roteiro')->name('suporte.pedro.roteiro.apagar')->middleware('permissao:suporte,editar');

    // Orçamentos VixCard (docs/specs/orcamentos-vixcard): recurso próprio, fora do admin.
    $orc = \App\Http\Controllers\OrcamentoController::class;
    Route::get('comercial/orcamentos', [$orc, 'index'])->name('orcamentos.index')->middleware('permissao:orcamentos,ler');
    Route::get('comercial/orcamentos/novo', [$orc, 'create'])->name('orcamentos.create')->middleware('permissao:orcamentos,incluir');
    Route::post('comercial/orcamentos', [$orc, 'store'])->name('orcamentos.store')->middleware('permissao:orcamentos,incluir');
    Route::post('comercial/orcamentos/previa', [$orc, 'previa'])->name('orcamentos.previa')->middleware('permissao:orcamentos,ler');
    Route::get('comercial/orcamentos/{orcamento}', [$orc, 'edit'])->whereNumber('orcamento')->name('orcamentos.edit')->middleware('permissao:orcamentos,ler');
    Route::put('comercial/orcamentos/{orcamento}', [$orc, 'update'])->whereNumber('orcamento')->name('orcamentos.update')->middleware('permissao:orcamentos,editar');
    Route::delete('comercial/orcamentos/{orcamento}', [$orc, 'destroy'])->whereNumber('orcamento')->name('orcamentos.destroy')->middleware('permissao:orcamentos,excluir');
    Route::get('comercial/orcamentos/{orcamento}/pdf', [$orc, 'pdf'])->whereNumber('orcamento')->name('orcamentos.pdf')->middleware('permissao:orcamentos,imprimir');
    Route::get('comercial/orcamentos/{orcamento}/capa', [$orc, 'capa'])->whereNumber('orcamento')->name('orcamentos.capa')->middleware('permissao:orcamentos,ler');
    Route::get('comercial/orcamentos/{orcamento}/imagem/{n}', [$orc, 'imagem'])->whereNumber(['orcamento', 'n'])->name('orcamentos.imagem')->middleware('permissao:orcamentos,ler');
    Route::get('comercial/orcamentos/capa-padrao', [$orc, 'capaPadrao'])->name('orcamentos.capa-padrao')->middleware('permissao:orcamentos,ler');
    Route::get('comercial/orcamentos/ajustes', [$orc, 'ajustes'])->name('orcamentos.ajustes')->middleware('permissao:orcamentos,editar');
    Route::post('comercial/orcamentos/ajustes', [$orc, 'salvarAjustes'])->name('orcamentos.ajustes.salvar')->middleware('permissao:orcamentos,editar');
    Route::post('comercial/orcamentos/{orcamento}/enviado', [$orc, 'enviado'])->whereNumber('orcamento')->name('orcamentos.enviado')->middleware('permissao:orcamentos,editar');
    Route::post('comercial/orcamentos/{orcamento}/resposta', [$orc, 'resposta'])->whereNumber('orcamento')->name('orcamentos.resposta')->middleware('permissao:orcamentos,editar');
    Route::post('comercial/orcamentos/{orcamento}/revisar', [$orc, 'revisar'])->whereNumber('orcamento')->name('orcamentos.revisar')->middleware('permissao:orcamentos,editar');
    Route::post('comercial/orcamentos/{orcamento}/duplicar', [$orc, 'duplicar'])->whereNumber('orcamento')->name('orcamentos.duplicar')->middleware('permissao:orcamentos,incluir');

    // Documentos (docs/specs/documentos-espelhados): acesso pela PASTA, e não por
    // perfil — o controller confere dono e compartilhamento em toda rota.
    Route::get('comercial/documentos', [\App\Http\Controllers\DocumentosController::class, 'index'])->name('documentos.index');
    Route::get('comercial/documentos/{pasta}', [\App\Http\Controllers\DocumentosController::class, 'pasta'])->whereNumber('pasta')->name('documentos.pasta');
    Route::put('comercial/documentos/{pasta}/acessos', [\App\Http\Controllers\DocumentosController::class, 'acessos'])->whereNumber('pasta')->name('documentos.acessos');
    // Reunião compartilhada com quem participou (docs/specs/secretario-reuniao-produto):
    // sem permissão de perfil — o controller confere a marcação do dono.
    Route::get('reunioes-compartilhadas', [\App\Http\Controllers\ReunioesCompartilhadasController::class, 'index'])->name('reunioes.compartilhadas');
    Route::get('reunioes-compartilhadas/{reuniao}', [\App\Http\Controllers\ReunioesCompartilhadasController::class, 'mostrar'])->whereNumber('reuniao')->name('reunioes.compartilhada');
    // Mão dupla (docs/specs/documentos-mao-dupla): quem vê a pasta também altera; a máquina do dono aplica.
    Route::post('comercial/documentos/{pasta}/pastas', [\App\Http\Controllers\DocumentosController::class, 'criarPasta'])->whereNumber('pasta')->name('documentos.criar-pasta');
    Route::post('comercial/documentos/{pasta}/envios', [\App\Http\Controllers\DocumentosController::class, 'enviar'])->whereNumber('pasta')->name('documentos.enviar');
    Route::post('comercial/documentos/{pasta}/apagar', [\App\Http\Controllers\DocumentosController::class, 'apagar'])->whereNumber('pasta')->name('documentos.apagar');
    Route::post('comercial/documentos/{pasta}/mover', [\App\Http\Controllers\DocumentosController::class, 'mover'])->whereNumber('pasta')->name('documentos.mover');
    Route::get('comercial/documentos/{pasta}/pendentes', [\App\Http\Controllers\DocumentosController::class, 'pendentes'])->whereNumber('pasta')->name('documentos.pendentes');
    Route::get('comercial/documentos/arquivo/{documento}/ver', [\App\Http\Controllers\DocumentosController::class, 'ver'])->whereNumber('documento')->name('documentos.ver');
    Route::get('comercial/documentos/arquivo/{documento}/miniatura', [\App\Http\Controllers\DocumentosController::class, 'miniatura'])->whereNumber('documento')->name('documentos.miniatura');
    Route::get('comercial/documentos/arquivo/{documento}/baixar', [\App\Http\Controllers\DocumentosController::class, 'baixar'])->whereNumber('documento')->name('documentos.baixar');

    // Projetos VixCard (docs/specs/acesso-vixcard): o painel dos produtos da VixCard.
    Route::get('vixcard/projetos', [\App\Http\Controllers\VixcardProjetosController::class, 'index'])->name('vixcard.projetos')
        ->middleware('permissao:tarefas,ler');
    Route::get('tarefas', [TarefaController::class, 'index'])->name('tarefas.index')
        ->middleware('permissao:tarefas');
    Route::get('tarefas/historico', [TarefaController::class, 'historico'])->name('tarefas.historico')
        ->middleware('permissao:tarefas');
    // A pergunta da atualização automática: "mudou alguma coisa desde a
    // assinatura que eu tenho?". Literal, e por isso antes do `{tarefa}`.
    // Só leitura — `permissao:tarefas` sem `editar`, como o próprio quadro.
    Route::get('tarefas/atualizacoes', [TarefaController::class, 'atualizacoes'])
        ->name('tarefas.atualizacoes')
        ->middleware('permissao:tarefas');
    // O modal de uma tarefa, buscado no clique. Antes do `{tarefa}` genérico
    // não haveria conflito — `historico` é que precisa vir antes, por ser
    // literal —, mas fica junto do quadro porque é dele que ele é servido.
    Route::get('tarefas/{tarefa}/modal', [TarefaController::class, 'modal'])
        ->name('tarefas.modal')
        ->middleware('permissao:tarefas');
    // O "PR e commits" que o GitHub já ligou à tarefa (#211), para o painel de
    // envio à revisão abrir com o campo escrito. Só leitura, como o modal.
    Route::get('tarefas/{tarefa}/pr-commits', [TarefaController::class, 'prCommitsSugeridos'])
        ->name('tarefas.pr-commits')
        ->middleware('permissao:tarefas');
    Route::post('tarefas', [TarefaController::class, 'store'])->name('tarefas.store')
        ->middleware('permissao:tarefas');
    Route::put('tarefas/{tarefa}', [TarefaController::class, 'update'])->name('tarefas.update')
        ->middleware('permissao:tarefas');
    Route::post('tarefas/{tarefa}/mover', [TarefaController::class, 'mover'])->name('tarefas.mover')
        ->middleware('permissao:tarefas,editar');
    // Travar não é mover: a tarefa fica na etapa e só ganha a marca. Por isso
    // rota própria, e não um destino de `tarefas.mover` — o bloqueio saiu do
    // mapa de transições justamente para parar de fingir que era etapa.
    Route::post('tarefas/{tarefa}/bloquear', [TarefaController::class, 'bloquear'])
        ->name('tarefas.bloquear')
        ->middleware('permissao:tarefas,editar');
    // Perguntar também não é mover, e não é bloquear: o PR continua aberto e a
    // tarefa continua no WIP. Rota própria pela mesma razão do bloqueio — o que
    // muda é de quem é a vez, não onde a tarefa está.
    Route::post('tarefas/{tarefa}/conversar', [TarefaController::class, 'conversar'])
        ->name('tarefas.conversar')
        ->middleware('permissao:tarefas,editar');
    // Registrar o teste do staging tampouco é mover: quem testa normalmente
    // não é quem move — o carimbo que só viajava dentro de `tarefas.mover`
    // deixava o teste do testador sem onde existir. Rota própria pela mesma
    // razão do bloqueio e da pergunta: é registro sobre o trabalho da etapa.
    Route::post('tarefas/{tarefa}/testar', [TarefaController::class, 'testar'])
        ->name('tarefas.testar')
        ->middleware('permissao:tarefas,editar');
    // Não há rota de criar comentário: ele viaja no `tarefas.update`, no mesmo
    // envio do cadastro. Corrigir e apagar continuam sendo caminho próprio —
    // mexem no que já foi publicado, e não podem ir de carona no salvar.
    //
    // Sem o id da tarefa no caminho, como os anexos: o comentário já sabe de
    // quem é, e um segundo id no endereço só criaria um par para conferir.
    // Excluir apaga o registro; cancelar encerra com motivo e fica no
    // histórico. São coisas diferentes, e por isso caminhos diferentes.
    Route::delete('tarefas/{tarefa}', [TarefaController::class, 'destroy'])
        ->name('tarefas.destroy')
        ->middleware('permissao:tarefas');

    // Duplicidade (#205): o aviso de parecidas enquanto se cria, e o
    // cancelamento que grava de QUAL tarefa esta é cópia. Marcar é cancelar,
    // e por isso pede a mesma permissão de mover.
    Route::get('tarefas/parecidas', [TarefaController::class, 'parecidas'])
        ->name('tarefas.parecidas')
        ->middleware('permissao:tarefas');
    Route::post('tarefas/{tarefa}/duplicada', [TarefaController::class, 'marcarDuplicada'])
        ->name('tarefas.duplicada')
        ->middleware('permissao:tarefas,editar');

    // Arquivo (#208): tirar do quadro o que não anda agora, sem encerrar.
    // Rota própria, como o bloqueio — a etapa não muda. Quem pode é decidido
    // no `ArquivoDeTarefas` (só triagem), que o MCP também usa.
    Route::post('tarefas/{tarefa}/arquivar', [TarefaController::class, 'arquivar'])
        ->name('tarefas.arquivar')
        ->middleware('permissao:tarefas,editar');
    Route::post('tarefas/{tarefa}/desarquivar', [TarefaController::class, 'desarquivar'])
        ->name('tarefas.desarquivar')
        ->middleware('permissao:tarefas,editar');

    // Posicionar card dentro da coluna. Sem id na rota: o envio traz a coluna
    // inteira, porque arrastar reordena a lista toda na tela.
    Route::post('tarefas/posicionar', [TarefaController::class, 'posicionarNaColuna'])
        ->name('tarefas.posicionar')
        ->middleware('permissao:tarefas,editar');

    // Checklist: criar e reordenar pendem da tarefa (é ela que dá a lista);
    // marcar, corrigir e remover pendem do item, que já sabe de quem é.
    Route::post('tarefas/{tarefa}/itens', [TarefaController::class, 'criarItem'])
        ->name('tarefas.itens.store')
        ->middleware('permissao:tarefas');
    Route::post('tarefas/{tarefa}/itens/ordenar', [TarefaController::class, 'ordenarItens'])
        ->name('tarefas.itens.ordenar')
        ->middleware('permissao:tarefas,editar');
    Route::put('tarefas/itens/{item}', [TarefaController::class, 'atualizarItem'])
        ->name('tarefas.itens.update')
        ->middleware('permissao:tarefas');
    Route::delete('tarefas/itens/{item}', [TarefaController::class, 'excluirItem'])
        ->name('tarefas.itens.destroy')
        ->middleware('permissao:tarefas');

    // Subtarefa: uma rota só, e ela apenas ABRE o formulário — quem cria é o
    // `tarefas.store` de sempre, com a mãe num campo escondido. Houve um POST
    // próprio aqui, para um campo de uma linha que criava só o título; ele saiu
    // junto com o campo, porque criar sem poder descrever nem anexar obrigava a
    // reabrir a tarefa em seguida.
    //
    // Soltar a filha também não tem rota, e de propósito: o vínculo mãe-filha é
    // o que faz a recusa do encerramento existir, e desfazê-lo por um ✕ na lista
    // devolveria pelo lado de fora a saída em massa que o guarda-chuva recusa.
    // Quem não quer mais a filha cancela a filha.
    Route::get('tarefas/{tarefa}/subtarefas/nova', [TarefaController::class, 'formularioDeSubtarefa'])
        ->name('tarefas.subtarefas.form')
        ->middleware('permissao:tarefas');

    // Anexos: anexar pende da tarefa (é ela que ganha o arquivo); ver e
    // remover pendem do anexo, que já sabe de quem é — mesma divisão do
    // checklist, pelo mesmo motivo.
    //
    // VER passa por aqui, e não pelo `/storage` do disco, para o anexo ficar
    // atrás de `auth` e de `permissao:tarefas` como o resto do quadro. O
    // arquivo mora no disco `public` porque é o único que sobrevive à
    // publicação azul/verde (ver `config/filesystems.php`), e não porque a
    // captura de um defeito — ou o log de um cliente — deva ser pública.
    Route::post('tarefas/{tarefa}/anexos', [TarefaController::class, 'anexarArquivo'])
        ->name('tarefas.anexos.store')
        ->middleware('permissao:tarefas');
    Route::get('tarefas/anexos/{anexo}', [TarefaController::class, 'verAnexo'])
        ->name('tarefas.anexos.ver')
        ->middleware('permissao:tarefas');
    Route::delete('tarefas/anexos/{anexo}', [TarefaController::class, 'excluirAnexo'])
        ->name('tarefas.anexos.destroy')
        ->middleware('permissao:tarefas');

    // Comentar tem rota PRÓPRIA, e não é detalhe de arquitetura: o campo é um
    // campo do formulário da tarefa, então por muito tempo quem publicava o
    // comentário era o "Salvar" do rodapé — o botão que grava título e
    // prioridade. A ação mais comum da conversa não tinha botão, e a mais rara
    // (Perguntar) tinha. Com rota própria, cada botão passa a significar uma
    // coisa só.
    //
    // Sem `permissao:tarefas,editar`, como perguntar e bloquear: comentar não
    // move nem encerra nada.
    Route::post('tarefas/{tarefa}/comentarios', [TarefaController::class, 'comentar'])
        ->name('tarefas.comentarios.store')
        ->middleware('permissao:tarefas');
    Route::put('tarefas/comentarios/{comentario}', [TarefaController::class, 'editarComentario'])
        ->name('tarefas.comentarios.update')
        ->middleware('permissao:tarefas');
    Route::delete('tarefas/comentarios/{comentario}', [TarefaController::class, 'excluirComentario'])
        ->name('tarefas.comentarios.destroy')
        ->middleware('permissao:tarefas');

    Route::resource('revendas', RevendaController::class)
        ->middleware('permissao:revendas');
    Route::post('revendas/{revenda}/provisionar', [RevendaController::class, 'provisionar'])
        ->name('revendas.provisionar')
        ->middleware('permissao:revendas');
    // `create` e `show` ficam de fora: o cadastro de cliente acontece no modal
    // da lista (uma tela só), e `show` nunca teve método no controller — a rota
    // gerada apontaria para o nada.
    Route::resource('clientes', ClienteController::class)
        ->except(['create', 'show'])
        ->middleware('permissao:clientes');
    // A licença é de um cliente NUM sistema: o mesmo cliente pode ter licença
    // no AlfaGym e no AlfaControl, com estados diferentes. O sistema é
    // identidade do recurso, por isso vai na URL — os nomes das rotas não
    // mudam, só ganham um argumento.
    //
    // Recurso próprio, `licencas`, e não `clientes,editar` (T-582, 05/11/2026):
    // o financeiro suspende quem não paga, e `clientes,editar` dava junto o
    // cadastro inteiro. As duas ações separam o que mexe com valor do que não
    // mexe, decisão do dono: liberar e renovar levam tipo e valor (`incluir`,
    // um período novo de licença); suspender e reativar só ligam e desligam o
    // acesso (`editar`). A revenda continua barrada no controller
    // (`exigirDecisaoDaAlfa`), qualquer que seja a grade.
    Route::post('clientes/{cliente}/sistemas/{sistema}/licenca/liberar', [ClienteController::class, 'liberarLicenca'])
        ->name('clientes.liberarLicenca')
        ->middleware('permissao:licencas,incluir');
    Route::post('clientes/{cliente}/sistemas/{sistema}/licenca/renovar', [ClienteController::class, 'renovarLicenca'])
        ->name('clientes.renovarLicenca')
        ->middleware('permissao:licencas,incluir');
    Route::post('clientes/{cliente}/sistemas/{sistema}/licenca/bloquear', [ClienteController::class, 'bloquearLicenca'])
        ->name('clientes.bloquearLicenca')
        ->middleware('permissao:licencas,editar');
    Route::post('clientes/{cliente}/sistemas/{sistema}/licenca/desbloquear', [ClienteController::class, 'desbloquearLicenca'])
        ->name('clientes.desbloquearLicenca')
        ->middleware('permissao:licencas,editar');

    // O cadastro herda a MESMA porta que já protege preço e tier: registrar
    // sistema é decisão de quem cuida do catálogo.
    //
    // Sem `index`: `GET /sistemas` servia uma lista de catálogo que nenhuma
    // tela linkava — o menu sempre apontou para `produtos.index`, e o
    // `sistemas.*` do `pattern` está lá só para o item ficar aceso nas telas
    // filhas. Ela respondia 403 no servidor desde 06/08, sombreada pela pasta
    // de marcas, e ninguém notou: é a medida de quanto era usada.
    Route::resource('sistemas', SistemaController::class)->only(['store', 'edit', 'update'])
        ->middleware('permissao:sistemas');
    // `create` sai do recurso para fixar a ação em `incluir`, e não deixá-la
    // ser inferida do verbo. Dentro do resource, o GET do formulário pedia
    // `ler`: o perfil Financeiro, que lê o catálogo e não o edita, abria o
    // cadastro inteiro, preenchia e só descobria que não podia ao enviar — o
    // 403 chegava depois do trabalho, e se lê como sistema quebrado, não como
    // porta que não é sua. É a mesma correção que `usuarios.ativo` já fazia
    // por outro motivo.
    //
    // Fora do recurso porque o `only()` não fixa a ação de UMA rota só: ou o
    // grupo inteiro passa a exigir `incluir` — e aí quem lê o catálogo perde a
    // listagem —, ou a ação continua saindo do verbo.
    //
    // A posição depois do resource é indiferente HOJE: `sistemas/create` tem um
    // segmento e `sistemas/{sistema}/edit` tem três, e o único que leria
    // "create" como id — o `show`, em `GET sistemas/{sistema}` — está fora do
    // `only()`. Se ele voltar, esta linha tem de subir para antes do recurso.
    Route::get('sistemas/create', [SistemaController::class, 'create'])->name('sistemas.create')
        ->middleware('permissao:sistemas,incluir');
    Route::post('sistemas/{sistema}/precos', [PrecoAtacadoController::class, 'store'])->name('precos.store')
        ->middleware('permissao:sistemas');
    Route::delete('precos/{preco}', [PrecoAtacadoController::class, 'destroy'])->name('precos.destroy')
        ->middleware('permissao:sistemas');

    // Cobrança de revendas com boleto (docs/specs/cobranca-revendas-boleto): só com o recurso próprio.
    $cr = \App\Http\Controllers\CobrancaRevendasController::class;
    Route::get('financeiro/cobranca-revendas', [$cr, 'index'])->name('cobranca-revendas.index')->middleware('permissao:cobranca_revendas,ler');
    Route::put('financeiro/cobranca-revendas/{revenda}', [$cr, 'salvarRevenda'])->whereNumber('revenda')->name('cobranca-revendas.revenda')->middleware('permissao:cobranca_revendas,editar');
    Route::put('financeiro/cobranca-revendas/{revenda}/precos', [$cr, 'salvarPrecos'])->whereNumber('revenda')->name('cobranca-revendas.precos')->middleware('permissao:cobranca_revendas,editar');
    Route::post('financeiro/cobranca-revendas/{revenda}/faturavel', [$cr, 'faturavel'])->whereNumber('revenda')->name('cobranca-revendas.faturavel')->middleware('permissao:cobranca_revendas,editar');
    Route::post('financeiro/cobranca-revendas/cobrancas/{cobranca}/emitir', [$cr, 'emitir'])->whereNumber('cobranca')->name('cobranca-revendas.emitir')->middleware(['permissao:cobranca_revendas,incluir', 'throttle:10,1']);
    Route::post('financeiro/cobranca-revendas/cobrancas/{cobranca}/conferir', [$cr, 'conferir'])->whereNumber('cobranca')->name('cobranca-revendas.conferir')->middleware(['permissao:cobranca_revendas,editar', 'throttle:20,1']);

    Route::get('faturamento', [FaturamentoController::class, 'index'])->name('faturamento.index')
        ->middleware('permissao:faturamento');
    Route::post('faturamento/gerar', [FaturamentoController::class, 'gerar'])->name('faturamento.gerar')
        ->middleware('permissao:faturamento');

    Route::resource('cobrancas', CobrancaController::class)
        ->middleware('permissao:cobrancas');
    Route::post('cobrancas/{cobranca}/baixar', [CobrancaController::class, 'baixar'])->name('cobrancas.baixar')
        ->middleware('permissao:cobrancas,editar');
    Route::post('cobrancas/baixar-em-massa', [CobrancaController::class, 'baixarEmMassa'])->name('cobrancas.baixarEmMassa')
        ->middleware('permissao:cobrancas,editar');
    Route::get('cobrancas/{cobranca}/anexos', [CobrancaController::class, 'listarAnexos'])->name('cobrancas.anexos.listar')
        ->middleware('permissao:cobrancas');
    Route::post('cobrancas/{cobranca}/anexos', [CobrancaController::class, 'storeAnexo'])->name('cobrancas.anexos.upload')
        ->middleware('permissao:cobrancas');
    Route::get('cobrancas/anexos/{anexo}/download', [CobrancaController::class, 'downloadAnexo'])->name('cobrancas.anexos.download')
        ->middleware('permissao:cobrancas,imprimir');
    Route::delete('cobrancas/anexos/{anexo}', [CobrancaController::class, 'destroyAnexo'])->name('cobrancas.anexos.destroy')
        ->middleware('permissao:cobrancas');

    Route::resource('contas-pagar', ContaPagarController::class)->except(['show'])
        ->parameters(['contas-pagar' => 'conta_pagar'])
        ->middleware('permissao:contas_pagar');
    Route::post('contas-pagar/{conta_pagar}/baixar', [ContaPagarController::class, 'baixar'])->name('contas-pagar.baixar')
        ->middleware('permissao:contas_pagar,editar');
    Route::post('contas-pagar/baixar-em-massa', [ContaPagarController::class, 'baixarEmMassa'])->name('contas-pagar.baixarEmMassa')
        ->middleware('permissao:contas_pagar,editar');
    Route::get('contas-pagar/{conta_pagar}/anexos', [ContaPagarController::class, 'listarAnexos'])->name('contas-pagar.anexos.listar')
        ->middleware('permissao:contas_pagar');
    Route::post('contas-pagar/{conta_pagar}/anexos', [ContaPagarController::class, 'storeAnexo'])->name('contas-pagar.anexos.upload')
        ->middleware('permissao:contas_pagar');
    Route::get('contas-pagar/anexos/{anexo}/download', [ContaPagarController::class, 'downloadAnexo'])->name('contas-pagar.anexos.download')
        ->middleware('permissao:contas_pagar,imprimir');
    Route::delete('contas-pagar/anexos/{anexo}', [ContaPagarController::class, 'destroyAnexo'])->name('contas-pagar.anexos.destroy')
        ->middleware('permissao:contas_pagar');

    Route::resource('contas-fixas-pagar', ContaFixaPagarController::class)->only(['index', 'store', 'update', 'destroy'])
        ->parameters(['contas-fixas-pagar' => 'conta_fixa_pagar'])
        ->middleware('permissao:contas_pagar');
    Route::post('contas-fixas-pagar/gerar', [ContaFixaPagarController::class, 'gerar'])->name('contas-fixas-pagar.gerar')
        ->middleware('permissao:contas_pagar');
    Route::post('contas-fixas-pagar/{conta_fixa_pagar}/pausar', [ContaFixaPagarController::class, 'pausar'])->name('contas-fixas-pagar.pausar')
        ->middleware('permissao:contas_pagar,editar');

    Route::resource('contas-financeiras', ContaFinanceiraController::class)->except(['show'])
        ->parameters(['contas-financeiras' => 'conta_financeira'])
        ->middleware('permissao:financeiro');
    Route::get('contas-financeiras/{conta_financeira}/extrato', [ContaFinanceiraController::class, 'extrato'])->name('contas-financeiras.extrato')
        ->middleware('permissao:financeiro');

    Route::get('cadastros-auxiliares', [CadastroAuxiliarController::class, 'index'])->name('cadastros-auxiliares.index')
        ->middleware('permissao:financeiro');

    Route::get('usuarios', [UsuarioController::class, 'index'])->name('usuarios.index')
        ->middleware('permissao:usuarios');
    Route::post('usuarios', [UsuarioController::class, 'store'])->name('usuarios.store')
        ->middleware('permissao:usuarios');
    Route::put('usuarios/{usuario}', [UsuarioController::class, 'update'])->name('usuarios.update')
        ->middleware('permissao:usuarios');
    Route::post('usuarios/{usuario}/senha', [UsuarioController::class, 'redefinirSenha'])->name('usuarios.senha')
        ->middleware('permissao:usuarios,editar');
    // Ação fixada em `excluir`, e não inferida do POST: o middleware leria
    // "incluir" pelo verbo, e fechar o acesso de alguém não é incluir nada.
    Route::post('usuarios/{usuario}/ativo', [UsuarioController::class, 'alternarAtivo'])->name('usuarios.ativo')
        ->middleware('permissao:usuarios,excluir');
    Route::delete('usuarios/{usuario}', [UsuarioController::class, 'destroy'])->name('usuarios.destroy')
        ->middleware('permissao:usuarios');
    // A grade de permissões mora na segunda aba de `usuarios.index`; o perfil
    // não tem tela própria, só o salvamento.
    Route::put('perfis/{perfil}/permissoes', [PerfilController::class, 'update'])->name('perfis.permissoes')
        ->middleware('permissao:usuarios');
    // Uma rota só, e de leitura. A auditoria não tem `store`, `update` nem
    // `destroy` de propósito: o modelo recusa alteração, e um endpoint de
    // escrita seria a única porta capaz de fazê-la mentir.
    Route::get('auditoria', [AuditoriaController::class, 'index'])->name('auditoria.index')
        ->middleware('permissao:auditoria');
    // Manutenção e atualizações. Com a aba Erros (#224) a tela passou a ter
    // dado — a mensagem crua do log dos sistemas — e ganhou porta própria,
    // `manutencao`, na régua da Agenda (ver a migração da permissão). No menu
    // continua da matriz (AC-094: revenda não vê o grupo Desenvolvimento).
    //
    // Ignorar e voltar a vigiar fixam `editar`, e não o que o verbo diria:
    // calibrar a lista do vigia não cria nem apaga registro de ninguém — o
    // erro continua contado —, e quem pode ignorar tem de poder desfazer.
    Route::get('manutencao', [ManutencaoController::class, 'index'])->name('manutencao.index')
        ->middleware('permissao:manutencao');
    Route::post('manutencao/erros/{erro}/ignorar', [ManutencaoController::class, 'ignorarErro'])->name('manutencao.erros.ignorar')
        ->middleware('permissao:manutencao,editar');
    Route::post('manutencao/ignorados', [ManutencaoController::class, 'ignorar'])->name('manutencao.ignorados.store')
        ->middleware('permissao:manutencao,editar');
    Route::delete('manutencao/ignorados/{ignorado}', [ManutencaoController::class, 'deixarDeIgnorar'])->name('manutencao.ignorados.destroy')
        ->middleware('permissao:manutencao,editar');
    // As telas do AlfaMonitor (#394): só leitura, por decisão do dono — as
    // ações (reiniciar VPS, sino, cadastros) ficam no monitor. Por isso tudo
    // é GET e nada passa de `ler`, menos exportar o relatório (`imprimir`).
    // A Hostinger tem porta própria (`monitor_hostinger`), conferida dentro
    // do controller porque ela é um bloco da Geral, não uma tela.
    Route::middleware('permissao:monitor')->prefix('monitor')->name('monitor.')->group(function () {
        Route::get('/', [PainelDoMonitorController::class, 'geral'])->name('geral');
        Route::get('acesso', [PainelDoMonitorController::class, 'acesso'])->name('acesso');
        Route::get('servidores/{slug}', [PainelDoMonitorController::class, 'servidor'])->name('servidor')
            ->where('slug', '[A-Za-z0-9._-]+');
        Route::get('clientes', [PainelDoMonitorController::class, 'clientes'])->name('clientes');
        Route::get('clientes/{id}', [PainelDoMonitorController::class, 'cliente'])->name('cliente')
            ->where('id', '[A-Za-z0-9:_-]+');
        Route::get('incidentes', [PainelDoMonitorController::class, 'incidentes'])->name('incidentes');
        Route::get('relatorios', [PainelDoMonitorController::class, 'relatorio'])->name('relatorio');
        Route::get('relatorios/exportar', [PainelDoMonitorController::class, 'exportar'])->name('relatorio.exportar')
            ->middleware('permissao:monitor,imprimir');
    });
    // AlfaRoom, acesso remoto pelo RustDesk (decisão do dono, 10/12/2026).
    // Recurso próprio (`acesso_remoto`): entrar no computador do cliente não
    // vem junto com ler as conversas do Suporte WhatsApp.
    Route::prefix('room')->name('alfaroom.')->controller(\App\Http\Controllers\AcessoRemotoController::class)->group(function () {
        Route::get('acesso-remoto', 'index')->name('acesso-remoto')->middleware('permissao:acesso_remoto,ler');
        Route::post('computadores', 'store')->name('computadores.store')->middleware('permissao:acesso_remoto,incluir');
        Route::put('computadores/{computador}', 'update')->whereNumber('computador')->name('computadores.update')->middleware('permissao:acesso_remoto,editar');
        Route::delete('computadores/{computador}', 'destroy')->whereNumber('computador')->name('computadores.destroy')->middleware('permissao:acesso_remoto,excluir');
        Route::post('computadores/{computador}/acessar', 'acessar')->whereNumber('computador')->name('computadores.acessar')->middleware('permissao:acesso_remoto,editar');
        Route::post('acessos/{acesso}/encerrar', 'encerrar')->whereNumber('acesso')->name('acessos.encerrar')->middleware('permissao:acesso_remoto,editar');
    });
    // As salas (Room, 10/12/2026). O endereço é /room; os nomes das rotas
    // seguem `alfaroom.*` de propósito: são internos, e trocá-los não muda
    // nada para quem usa.
    Route::prefix('room')->name('alfaroom.')->controller(\App\Http\Controllers\ChamadaController::class)->group(function () {
        Route::get('salas', 'index')->name('chamadas')->middleware('permissao:chamadas,ler');
        Route::get('salas/agora', 'agora')->name('chamadas.agora')->middleware('permissao:chamadas,ler');
        Route::post('salas', 'store')->name('chamadas.store')->middleware('permissao:chamadas,incluir');
        Route::get('salas/equipe/{fixa}', 'fixa')->name('chamadas.fixa')->middleware('permissao:chamadas,ler');
        Route::get('salas/{chamada}', 'sala')->name('chamadas.sala')->middleware('permissao:chamadas,ler');
        Route::post('salas/{chamada}/entrada', 'entrada')->name('chamadas.entrada')->middleware('permissao:chamadas,ler');
        Route::post('salas/{chamada}/presenca', 'presenca')->name('chamadas.presenca')->middleware('permissao:chamadas,ler');
        Route::post('salas/{chamada}/recado', 'recado')->name('chamadas.recado')->middleware('permissao:chamadas,ler');
        Route::post('salas/{chamada}/whatsapp', 'convidarPeloSuporte')->name('chamadas.whatsapp')->middleware('permissao:chamadas,incluir');
        Route::post('salas/{chamada}/encerrar', 'encerrar')->name('chamadas.encerrar')->middleware('permissao:chamadas,editar');
    });
    Route::resource('centros-custo', CentroCustoController::class)->only(['store', 'destroy'])
        ->parameters(['centros-custo' => 'centro_custo'])
        ->middleware('permissao:financeiro');
    Route::resource('categorias', CategoriaController::class)->only(['store', 'destroy'])
        ->middleware('permissao:financeiro');
    Route::resource('subcategorias', SubcategoriaController::class)->only(['store', 'destroy'])
        ->middleware('permissao:financeiro');
    Route::resource('contas', ContaController::class)->only(['store', 'destroy'])
        ->middleware('permissao:financeiro');
    Route::resource('fornecedores', FornecedorController::class)->only(['index', 'store', 'destroy'])
        ->parameters(['fornecedores' => 'fornecedor'])
        ->middleware('permissao:financeiro');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
