<?php

namespace App\Http\Middleware;

use App\Mcp\Servers\AlfaMatrizServer;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Depois do token: a conta certa, com o acesso que ela tem AGORA. O token só diz
 * de quem é; quem perdeu a permissão da Central, ou foi desativado, para na hora.
 */
class CentralIaJarvisDaConta
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        try {
            if (! $usuario || strcasecmp((string) $usuario->email, (string) config('central_ia.jarvis.conta')) !== 0) {
                throw new RuntimeException('Esta conta não tem acesso à entrada do JARVIS.');
            }
            AlfaMatrizServer::conferir($usuario);
            $usuario->esquecerPermissoes();
            if (! $usuario->canPermissao('central_ia_agentes', 'incluir')) {
                throw new RuntimeException('Sua conta não pode acionar agentes.');
            }
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        if ($request->hasAny(['user_id', 'usuario', 'usuario_id', 'user'])) {
            return response()->json(['message' => 'Esta entrada serve só a conta do dono do token.'], 422);
        }

        return $next($request);
    }
}
