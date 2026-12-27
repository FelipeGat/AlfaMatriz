<?php

use App\Http\Controllers\CentralIaJarvisController;
use Illuminate\Support\Facades\Route;

/*
 * A entrada do JARVIS na Central de IA (docs/specs/central-ia-jarvis): entregar
 * um pedido a um chat de assunto liberado e saber como ele está.
 *
 * Porta própria, e não a API Executiva ampliada: aquela é só de leitura de
 * propósito. O token é outro (`alfa:central-ia-jarvis-token`), com a capacidade
 * `central-ia:pedir` e nenhuma outra. Não há rota que confirme código: a
 * confirmação que a máquina pede é da pessoa, pelo Telegram ou pela tela.
 */
Route::prefix('api/jarvis/central')
    ->middleware(['central-ia.jarvis.auditoria', 'executivo.json', 'throttle:60,1', 'auth:sanctum', 'abilities:central-ia:pedir', 'central-ia.jarvis.conta'])
    ->group(function () {
        Route::get('/assuntos', [CentralIaJarvisController::class, 'assuntos'])->name('central-ia.jarvis.assuntos');
        Route::post('/pedidos', [CentralIaJarvisController::class, 'pedir'])->name('central-ia.jarvis.pedir');
        Route::get('/pedidos/{cliente}', [CentralIaJarvisController::class, 'situacao'])->name('central-ia.jarvis.situacao');
    });
