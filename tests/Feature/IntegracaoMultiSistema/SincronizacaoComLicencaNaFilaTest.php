<?php

namespace Tests\Feature\IntegracaoMultiSistema;

use App\Models\Cliente;
use App\Models\Sistema;
use App\Services\SincronizadorSistemaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * O sistema manda todas as licenças do cliente. A sincronização gravava a
 * última da lista, e depois de uma renovação antecipada essa é a que ainda não
 * começou: o AlfaGym recusava suspender ("Licença 37 não é a vigente").
 */
class SincronizacaoComLicencaNaFilaTest extends TestCase
{
    use RefreshDatabase;

    private const VENCIDA = ['id_externo' => '20', 'status' => 'vencida', 'inicio_em' => '2026-11-25', 'fim_em' => '2026-12-24'];

    private const DE_HOJE = ['id_externo' => '36', 'status' => 'ativa', 'inicio_em' => '2026-12-25', 'fim_em' => '2027-01-24'];

    private const DA_FILA = ['id_externo' => '37', 'status' => 'ativa', 'inicio_em' => '2027-01-25', 'fim_em' => '2027-02-24'];

    private const DEPOIS_DA_FILA = ['id_externo' => '38', 'status' => 'ativa', 'inicio_em' => '2027-02-25', 'fim_em' => '2027-03-24'];

    /** @return array<string, array{list<array<string, mixed>>, string}> */
    public static function listas(): array
    {
        return [
            'a da fila por último' => [[self::VENCIDA, self::DE_HOJE, self::DA_FILA], '36'],
            'a da fila primeiro' => [[self::DA_FILA, self::DE_HOJE, self::VENCIDA], '36'],
            'duas na fila' => [[self::DE_HOJE, self::DA_FILA, self::DEPOIS_DA_FILA], '36'],
            'venceu e a próxima não começou' => [[self::VENCIDA, self::DA_FILA], '20'],
            'nenhuma começou' => [[self::DEPOIS_DA_FILA, self::DA_FILA], '37'],
            'o sistema diz qual é a vigente' => [[['vigente' => false] + self::DE_HOJE, ['vigente' => true] + self::DA_FILA], '37'],
            'começa hoje, com hora' => [[self::VENCIDA, ['inicio_em' => '2026-12-26T00:00:00-03:00', 'id_externo' => '40'] + self::DE_HOJE, self::DA_FILA], '40'],
        ];
    }

    /** @param  list<array<string, mixed>>  $licencas */
    #[DataProvider('listas')]
    public function test_o_vinculo_guarda_a_licenca_que_vale_hoje(array $licencas, string $esperada): void
    {
        $this->travelTo('2026-12-26 10:00:00');
        $gym = Sistema::factory()->alfagym()->create(['token' => 'chave', 'base_url' => 'https://gym.exemplo']);
        $cliente = Cliente::create(['nome' => 'Academia Teste', 'ativo' => true]);
        $cliente->ancorarEm($gym, '25');

        Http::preventStrayRequests();
        Http::fake(fn ($pedido) => Http::response([
            'contrato' => '1.0', 'sistema' => 'alfagym',
            'pagina' => ['numero' => 1, 'tamanho' => 200, 'total_itens' => 1, 'total_paginas' => 1],
            'dados' => str_contains($pedido->url(), '/licencas')
                ? array_map(fn ($l) => $l + ['cliente_id_externo' => '25', 'plano' => 'mensal'], $licencas)
                : [],
        ]));

        $this->assertTrue((new SincronizadorSistemaService($gym))->sincronizar()['ok']);

        $this->assertSame($esperada, $cliente->sistemas()->first()->pivot->licenca_id_externo);
    }
}
