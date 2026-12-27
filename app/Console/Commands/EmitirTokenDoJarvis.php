<?php

namespace App\Console\Commands;

use App\Mcp\Servers\AlfaMatrizServer;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Emite (ou revoga) o token da entrada do JARVIS na Central de IA.
 *
 * O desenho do `alfa:executivo-token`: uma conta só, uma capacidade só
 * (`central-ia:pedir`), com validade, e aparece uma vez. Emitir revoga o
 * anterior: há um JARVIS, e chave velha esquecida é chave que ninguém vigia.
 */
class EmitirTokenDoJarvis extends Command
{
    public const CAPACIDADE = 'central-ia:pedir';

    protected $signature = 'alfa:central-ia-jarvis-token
                            {email? : E-mail da conta; sem ele, a configurada em central_ia.jarvis.conta, que é a única aceita}
                            {--so-token : Escreve só o token, para outro programa ler}
                            {--revogar : Revoga em vez de emitir}';

    protected $description = 'Emite ou revoga o token da entrada do JARVIS na Central de IA';

    public function handle(): int
    {
        $email = (string) ($this->argument('email') ?? config('central_ia.jarvis.conta'));

        try {
            if (strcasecmp($email, (string) config('central_ia.jarvis.conta')) !== 0) {
                throw new RuntimeException('A entrada do JARVIS serve só a conta configurada; '.$email.' não é ela.');
            }
            $usuario = AlfaMatrizServer::usuarioDoProcesso($email);
            if (! $this->option('revogar') && ! $usuario->canPermissao('central_ia_agentes', 'incluir')) {
                throw new RuntimeException("{$usuario->name} não pode acionar agentes: o token não abriria nada.");
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $antigos = $usuario->tokens()->get()->filter(fn ($t) => $t->abilities === [self::CAPACIDADE])->each->delete()->count();
        if ($this->option('revogar')) {
            $this->info("{$antigos} token(s) do JARVIS de {$usuario->name} revogado(s).");

            return self::SUCCESS;
        }

        $dias = max(1, (int) config('central_ia.jarvis.validade_dias'));
        $token = $usuario->createToken('jarvis', [self::CAPACIDADE], now()->addDays($dias))->plainTextToken;
        if ($this->option('so-token')) {
            $this->line($token);

            return self::SUCCESS;
        }
        $this->info("Token do JARVIS de {$usuario->name}, válido por {$dias} dias. Só aparece agora:");
        $this->line($token);

        return self::SUCCESS;
    }
}
