<?php

namespace App\Console\Commands;

use App\Models\SuporteClienteApelido;
use App\Services\Suporte\DiretorioGestor;
use Illuminate\Console\Command;

/**
 * Cadastro de apelido de cliente fora da tela (docs/specs/apelido-de-cliente): o cadastro inicial vai por
 * comando, e não por seeder, porque dado que vale em produção não nasce de `db:seed`. Idempotente.
 */
class SuporteApelido extends Command
{
    protected $signature = 'suporte:apelido {cliente : nº do cliente no Gestor} {apelido} {--complemento=}';

    protected $description = 'Cadastra o apelido de um cliente do Gestor para o Pedro (ex.: "Ipês" = torre Ipês)';

    public function handle(DiretorioGestor $diretorio): int
    {
        $cliente = $diretorio->cliente((int) $this->argument('cliente'));
        if (! $cliente) {
            $this->error('Esse cliente não está no retrato do Gestor; confira o número.');

            return self::FAILURE;
        }
        $chave = SuporteClienteApelido::chave((string) $this->argument('apelido'));
        $existente = SuporteClienteApelido::where('apelido_chave', $chave)->first();
        if ($existente && (int) $existente->gestor_cliente_id !== (int) $cliente['id']) {
            $this->error("Esse apelido já aponta para o cliente {$existente->gestor_cliente_id}: o mesmo texto não pode ter dois donos.");

            return self::FAILURE;
        }
        $a = $existente ?? new SuporteClienteApelido;
        $a->fill(['gestor_cliente_id' => $cliente['id'], 'apelido' => trim((string) $this->argument('apelido')), 'complemento' => $this->option('complemento') ?: null])->save();
        $this->info("Apelido \"{$a->apelido}\" salvo para ".($cliente['fantasia'] ?? $cliente['nome'] ?? $cliente['razao'] ?? '').'.');

        return self::SUCCESS;
    }
}
