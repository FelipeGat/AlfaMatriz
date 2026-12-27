<?php

use App\Http\Controllers\SessaoController;
use App\Http\Middleware\CabecalhosDeSeguranca;
use App\Http\Middleware\ChecarPermissao;
use App\Http\Middleware\ContaAtiva;
use App\Http\Middleware\PermissoesDaRequisicao;
use App\Http\Middleware\TrocaDeSenhaObrigatoria;
use App\Models\Tarefa;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // O webhook do GitHub (#211), o vigia de logs (#219), o registro do
        // changelog (#225) e os alertas do AlfaMonitor (#394) fora do grupo
        // `web`: ver `routes/github.php`, `routes/vigia.php`,
        // `routes/atualizacoes.php` e `routes/monitor.php`.
        then: function () {
            Route::group([], base_path('routes/github.php'));
            Route::group([], base_path('routes/vigia.php'));
            Route::group([], base_path('routes/atualizacoes.php'));
            Route::group([], base_path('routes/monitor.php'));
            Route::group([], base_path('routes/suporte.php'));
            Route::group([], base_path('routes/central-ia.php'));
            Route::group([], base_path('routes/executivo.php'));
            Route::group([], base_path('routes/central-ia-jarvis.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // O Tailscale Funnel termina o TLS e entrega a requisição em HTTP
        // pela interface local. Sem confiar nesse proxy, o Laravel enxerga
        // "http" e devolve links e cookie de sessão inseguros — o login
        // quebra na URL pública.
        $middleware->trustProxies(at: [
            '127.0.0.1',
            '::1',
        ]);

        // No FIM do grupo `web`, depois de a sessão ter dito quem é a pessoa:
        // é o que garante que o cache de permissão da conta valha por uma
        // requisição e não mais que isso. Ver `PermissoesDaRequisicao`.
        $middleware->appendToGroup('web', PermissoesDaRequisicao::class);

        // Toda tela do painel, autenticada ou não — por isso no grupo `web`
        // e não atrás de `auth`. Ver `CabecalhosDeSeguranca`.
        $middleware->appendToGroup('web', CabecalhosDeSeguranca::class);

        $middleware->alias([
            'permissao' => ChecarPermissao::class,
            'conta-ativa' => ContaAtiva::class,
            'senha-em-dia' => TrocaDeSenhaObrigatoria::class,
            // O escopo do token do MCP (`abilities:mcp`): um token emitido para
            // o agente não serve para nada além do servidor MCP.
            'abilities' => CheckAbilities::class,
            // A API Executiva (`routes/executivo.php`): só JSON, só a conta do Felipe, auditada.
            'executivo.auditoria' => \App\Http\Middleware\ExecutivoAuditoria::class,
            'executivo.json' => \App\Http\Middleware\ExecutivoSoJson::class,
            'executivo.conta' => \App\Http\Middleware\ExecutivoDaConta::class,
            // A entrada do JARVIS na Central (`routes/central-ia-jarvis.php`).
            'central-ia.jarvis.auditoria' => \App\Http\Middleware\CentralIaJarvisAuditoria::class,
            'central-ia.jarvis.conta' => \App\Http\Middleware\CentralIaJarvisDaConta::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Tela parada tempo demais envelhece a sessão, e com ela o token do
        // formulário: o envio chega com um token que não vale mais e o Laravel
        // devolve a página "419 Page Expired", de onde não se sai — foi preciso
        // fechar a aba para conseguir entrar. Aqui o beco vira uma volta ao
        // login, já com token novo e dizendo o que aconteceu.
        //
        // O gancho é no HttpException, e não no TokenMismatchException: o
        // Laravel troca um pelo outro antes de consultar estes callbacks.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || ! $e->getPrevious() instanceof TokenMismatchException) {
                return null;
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Sua sessão expirou. Atualize a página e tente de novo.',
                ], 419);
            }

            return redirect()->route('login')
                ->withInput($request->except('password', '_token'))
                ->withErrors(['sessao' => SessaoController::AVISO_DE_EXPIRACAO]);
        });

        // A tarefa que alguém já excluiu — outra pessoa, ou o próprio segundo
        // clique em "Confirmar exclusão" chegando depois do primeiro. As ações
        // do modal viajam por `fetch` e mostram o `message` da resposta, e o
        // do Laravel é "No query results for model [App\Models\Tarefa] 48":
        // em inglês, com o nome da classe, sem dizer o que fazer.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            $falta = $e->getPrevious();

            if (! $request->expectsJson() || ! $falta instanceof ModelNotFoundException
                || $falta->getModel() !== Tarefa::class) {
                return null;
            }

            return response()->json([
                'message' => 'Esta tarefa não existe mais: já foi excluída. Atualize a página.',
            ], 404);
        });
    })->create();
