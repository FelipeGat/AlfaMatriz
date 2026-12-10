<?php

namespace App\Console\Commands;

use App\Models\AcessoRemoto;
use App\Models\Chamada;
use Illuminate\Console\Command;

/**
 * Fecha o acesso remoto que ficou aberto porque ninguém clicou em "Encerrar".
 *
 * Sem isto, o "em andamento" da tela do AlfaRoom ficaria aceso para sempre e
 * deixaria de dizer alguma coisa. Marca `fim_automatico` para a tela mostrar
 * "sem fim informado" em vez de uma duração que ninguém mediu.
 */
class FecharAcessosEsquecidos extends Command
{
    protected $signature = 'alfaroom:fechar-acessos-esquecidos';

    protected $description = 'Fecha os acessos remotos e as chamadas abertos há mais de '.AcessoRemoto::HORAS_ATE_FECHAR_SOZINHO.' horas (esqueceram de encerrar)';

    public function handle(): int
    {
        $fechados = AcessoRemoto::fecharEsquecidos();
        // A chamada esquecida aberta também: senão o link antigo no WhatsApp
        // continuaria abrindo a sala.
        $chamadas = Chamada::fecharEsquecidas();

        $this->info("{$fechados} acesso(s) e {$chamadas} chamada(s) fechado(s).");

        return self::SUCCESS;
    }
}
