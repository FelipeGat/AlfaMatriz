<?php

namespace Tests\Feature\IntegracaoMultiSistema;

use App\Models\Cliente;
use App\Models\Sistema;
use App\Models\User;
use App\Services\SincronizadorSistemaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * T-651: o AlfaHealth (slug `alfamed`) entra no ciclo com o mesmo
 * contrato dos outros sistemas, e a API dele nasce na T-650.
 *
 * Estes testes são o lado da Matriz desse contrato: o que ela pergunta, o que
 * espera de volta e o que faz com isso. Sem `sincroniza_modulos` nem
 * `sincroniza_uso`, o ciclo só pode bater em `/revendas`, `/clientes` e
 * `/licencas` — `preventStrayRequests` é o que garante.
 */
class SincronizacaoDoAlfaHealthTest extends TestCase
{
    use RefreshDatabase;

    private Sistema $health;

    protected function setUp(): void
    {
        parent::setUp();

        $this->health = Sistema::factory()->alfamed()->create(['token' => 'chave-health']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $clientes
     * @param  array<int, array<string, mixed>>  $licencas
     */
    private function fakeDoHealth(array $clientes = [], array $licencas = [], bool $comRevendas = true): void
    {
        $envelope = fn (array $dados) => Http::response([
            'contrato' => '1.0', 'sistema' => 'alfamed', 'dados' => $dados,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*health.alfasolucoes.cloud/api/matriz/v1/revendas*' => $comRevendas
                ? $envelope([])
                : Http::response(['erro' => ['mensagem' => 'Rota não encontrada.']], 404),
            '*health.alfasolucoes.cloud/api/matriz/v1/clientes*' => $envelope($clientes),
            '*health.alfasolucoes.cloud/api/matriz/v1/licencas*' => $envelope($licencas),
        ]);
    }

    public function test_o_ciclo_traz_o_cliente_e_a_licenca_do_alfahealth(): void
    {
        $this->fakeDoHealth(
            clientes: [[
                'id_externo' => '15', 'nome' => 'Clínica Vida Plena',
                'razao_social' => 'Vida Plena Serviços Médicos LTDA',
                'cpf_cnpj' => '11.222.333/0001-81', 'cidade' => 'Goiânia', 'uf' => 'GO',
                'email' => null, 'telefone' => null,
                // Pendente sai com ativo=true (lição da T-632): ativo=false
                // esconderia da lista justamente quem espera o Liberar.
                'ativo' => true, 'status' => 'pendente',
            ]],
            licencas: [[
                'id_externo' => '40', 'cliente_id_externo' => '15',
                'status' => 'ativa', 'plano' => 'mensal', 'valor' => 350.0,
                'inicio_em' => '2026-11-01', 'fim_em' => '2026-12-01',
            ]],
        );

        $resultado = (new SincronizadorSistemaService($this->health))->sincronizar();

        $this->assertTrue($resultado['ok'], $resultado['motivo'] ?? '');

        $cliente = Cliente::porOrigemExterna($this->health, '15');
        $this->assertNotNull($cliente);
        $this->assertSame('11222333000181', $cliente->cpf_cnpj);

        $vinculo = $cliente->sistemas()->where('sistemas.id', $this->health->id)->first()->pivot;
        $this->assertSame('pendente', $vinculo->status_saas);
        $this->assertSame('ativa', $vinculo->licenca_status);
        $this->assertSame('40', $vinculo->licenca_id_externo);

        // Só as três rotas do contrato, todas com a chave do AlfaHealth.
        Http::assertSentCount(3);
        Http::assertSent(fn ($req) => $req->hasHeader('X-Matriz-Key', 'chave-health'));
    }

    /**
     * O ciclo lê `/revendas` sempre, antes dos clientes. O AlfaHealth não tem
     * revenda, mas a rota precisa existir (vazia): sem ela o ciclo inteiro
     * para e o sistema aparece como "parou de sincronizar".
     */
    public function test_sem_a_rota_de_revendas_o_ciclo_para(): void
    {
        $this->fakeDoHealth(comRevendas: false);

        $resultado = (new SincronizadorSistemaService($this->health))->sincronizar();

        $this->assertFalse($resultado['ok']);
        $this->assertNotNull($this->health->fresh()->sincronizacao_caiu_em);
    }

    public function test_bloquear_pela_matriz_chama_a_api_do_alfahealth(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*health.alfasolucoes.cloud/api/matriz/v1/licencas/40/bloquear' => Http::response([
                'contrato' => '1.0', 'sistema' => 'alfamed', 'dados' => ['status' => 'bloqueado'],
            ]),
        ]);

        $cliente = Cliente::create(['nome' => 'Clínica Vida Plena', 'ativo' => true]);
        $cliente->ancorarEm($this->health, '15');
        $cliente->sistemas()->attach($this->health->id, [
            'ativo' => true, 'status_saas' => 'ativo',
            'licenca_status' => 'ativa', 'licenca_id_externo' => '40',
        ]);

        $this->actingAs(User::factory()->create())
            ->post(route('clientes.bloquearLicenca', [$cliente, $this->health]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $vinculo = $cliente->sistemas()->where('sistemas.id', $this->health->id)->first()->pivot;
        $this->assertSame('bloqueado', $vinculo->status_saas);

        Http::assertSent(fn ($req) => $req->url() === 'https://health.alfasolucoes.cloud/api/matriz/v1/licencas/40/bloquear'
            && $req->hasHeader('X-Matriz-Key', 'chave-health'));
    }
}
