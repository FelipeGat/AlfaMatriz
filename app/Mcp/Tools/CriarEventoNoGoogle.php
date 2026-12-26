<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\Secretario\EventoPeloAgente;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Evento na agenda do Google da pessoa, em duas chamadas: a primeira só mostra
 * o que será criado; a segunda, com o número da proposta, cria.
 */
class CriarEventoNoGoogle extends FerramentaPessoal
{
    protected string $name = 'criar_evento_google';

    protected string $title = 'Criar evento no Google';

    protected string $description = 'Cria um evento no SEU Google Agenda, sem convidados. Sempre em dois passos: 1) mande título, data e hora e receba o resumo, os conflitos e o número da proposta, sem criar nada; 2) mostre o resumo à pessoa e, SÓ depois do sim dela, chame de novo apenas com "proposta". Para reunião com o time do Matriz use marcar_compromisso.';

    protected array $permissao = ['secretario', 'incluir'];

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'titulo' => $schema->string()->max(200)->description('Passo 1: o assunto.'),
            'data' => $schema->string()->description('Passo 1: AAAA-MM-DD.'),
            'hora' => $schema->string()->description('Passo 1: início, HH:MM.'),
            'duracao_min' => $schema->integer()->min(5)->max(1440)->description('Passo 1: duração em minutos (padrão 60).'),
            'agenda' => $schema->string()->description('Passo 1: nome exato da agenda do Google. Vazio: a padrão da pessoa.'),
            'proposta' => $schema->integer()->description('Passo 2: o número recebido no passo 1, depois do sim da pessoa.'),
        ];
    }

    protected function executar(Request $request, User $usuario): Response
    {
        $eventos = app(EventoPeloAgente::class);

        if (filled($request->get('proposta'))) {
            $d = $request->validate(['proposta' => ['required', 'integer', 'min:1']]);

            return Response::json($eventos->confirmar($usuario, (int) $d['proposta']));
        }

        $d = $request->validate([
            'titulo' => ['required', 'string', 'max:200'],
            'data' => ['required', 'date_format:Y-m-d'],
            'hora' => ['required', 'date_format:H:i'],
            'duracao_min' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'agenda' => ['nullable', 'string', 'max:255'],
        ]);

        return Response::json($eventos->propor($usuario, $d));
    }
}
