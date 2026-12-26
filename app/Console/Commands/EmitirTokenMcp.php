<?php

namespace App\Console\Commands;

use App\Mcp\Servers\AlfaMatrizServer;
use App\Mcp\Tools\FerramentaPessoal;
use Illuminate\Console\Command;

/**
 * Emite (ou revoga) o token com que um agente fala com o servidor MCP por HTTP.
 *
 * Pela linha de comando, e não por uma tela, de propósito: quem emite um token
 * está dando a um programa o poder de agir em nome de uma pessoa, e isso é
 * decisão de quem administra o servidor, não de quem usa o painel. O token
 * aparece UMA vez, aqui — o banco guarda só o hash, como o Sanctum manda.
 *
 * A capacidade é `mcp`, e só ela: a rota exige `abilities:mcp`, e um token sem
 * outra capacidade não abre nenhuma porta que um dia venha a aceitar token.
 * `--pessoal` soma `secretario` (agenda do Google e e-mails da própria pessoa) e
 * por isso vence: a rota responde pela internet, e chave esquecida não pode
 * continuar lendo e-mail para sempre.
 */
class EmitirTokenMcp extends Command
{
    protected $signature = 'alfa:mcp-token
                            {email : E-mail de quem o agente vai representar}
                            {--nome=agente : Um nome para reconhecer o token (ex.: lxc-dev, mac-rossini)}
                            {--pessoal : Alcança também a agenda do Google e os e-mails da pessoa; vale 90 dias}
                            {--revogar : Revoga todos os tokens MCP dessa pessoa em vez de emitir (com --pessoal, só os pessoais)}';

    private const DIAS_DO_PESSOAL = 90;

    protected $description = 'Emite ou revoga o token do servidor MCP para uma pessoa';

    public function handle(): int
    {
        try {
            $usuario = AlfaMatrizServer::usuarioDoProcesso($this->argument('email'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('revogar')) {
            $quantos = $usuario->tokens()
                ->when($this->option('pessoal'), fn ($q) => $q->where('abilities', 'like', '%"'.FerramentaPessoal::CAPACIDADE.'"%'))->delete();
            $this->info("{$quantos} token(s) de {$usuario->name} revogado(s).");

            return self::SUCCESS;
        }

        $pessoal = (bool) $this->option('pessoal');
        $token = $usuario->createToken((string) $this->option('nome'), $pessoal ? ['mcp', FerramentaPessoal::CAPACIDADE] : ['mcp'],
            $pessoal ? now()->addDays(self::DIAS_DO_PESSOAL) : null)->plainTextToken;

        $this->info("Token MCP de {$usuario->name} ({$this->option('nome')}). Ele só aparece agora:");
        $this->line($token);
        $this->newLine();
        $this->comment('Use como cabeçalho "Authorization: Bearer <token>" na rota /mcp.');

        return self::SUCCESS;
    }
}
