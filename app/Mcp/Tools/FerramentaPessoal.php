<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * As ferramentas do que é SÓ da pessoa: a agenda do Google e os e-mails do Secretário.
 *
 * Além da permissão da tela, exigem a capacidade `secretario` no token, que o
 * `alfa:mcp-token` só dá com `--pessoal`. Sem essa segunda chave, todo token
 * `mcp` já emitido (agente do Telegram, Central, máquinas do time) passaria a
 * ler remetente e assunto de e-mail no dia da publicação, sem ninguém ter
 * decidido isso. Quem não tem a capacidade nem vê a ferramenta na lista.
 *
 * Não há parâmetro de pessoa, de propósito: cada um só alcança o que é seu.
 */
abstract class FerramentaPessoal extends Ferramenta
{
    public const CAPACIDADE = 'secretario';

    public function shouldRegister(): bool
    {
        return self::liberada(auth()->user());
    }

    public function handle(Request $request): Response
    {
        if (! self::liberada($request->user())) {
            return Response::error('Este token não alcança a agenda pessoal nem os e-mails.');
        }

        return parent::handle($request);
    }

    private static function liberada(mixed $usuario): bool
    {
        return $usuario instanceof User && $usuario->tokenCan(self::CAPACIDADE);
    }
}
