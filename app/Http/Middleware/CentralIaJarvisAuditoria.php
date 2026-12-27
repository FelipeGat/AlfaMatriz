<?php

namespace App\Http\Middleware;

use App\Models\Auditoria;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O rastro da entrada do JARVIS: todo pedido entregue e toda recusa, inclusive
 * de quem não tem token — por isso fica antes de `auth:sanctum`. A consulta que
 * dá certo não é gravada: o JARVIS pergunta a cada minuto enquanto o agente
 * trabalha, e isso enterraria o que a auditoria existe para mostrar.
 */
class CentralIaJarvisAuditoria
{
    public function handle(Request $request, Closure $next): Response
    {
        $resposta = $next($request);
        $deuCerto = $resposta->getStatusCode() < 400;

        if (! $deuCerto || ! $request->isMethod('GET')) {
            $usuario = $request->user();
            $token = $usuario?->currentAccessToken();
            Auditoria::registrar(
                'central_ia_jarvis',
                $deuCerto ? 'pediu' : 'recusou',
                null,
                $request->method().' /'.$request->path().' → '.$resposta->getStatusCode()
                    .($token && isset($token->id) ? ' (token #'.$token->id.')' : ($usuario ? '' : ' (sem identificação)')),
                null,
                $usuario ?? 'JARVIS (sem identificação)',
            );
        }

        return $resposta;
    }
}
