<?php

namespace Tests\Feature\IntegracaoMultiSistema;

use App\Models\Cliente;
use App\Models\Revenda;
use App\Models\Sistema;
use App\Models\User;
use App\Services\GerenciadorLicencaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * T-657: a renovação que entra NA FILA (começa depois do fim da licença em
 * vigor, como no AlfaHealth e no AlfaJornada) não pode tomar o lugar da vigente
 * no vínculo. Antes, a linha de Clientes passava a mostrar o período da fila e
 * suspender/reativar/renovar agiam sobre o id dela até a sincronização seguinte.
 */
class RenovacaoNaFilaTest extends TestCase
{
    use RefreshDatabase;

    private Sistema $gym;

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-24 10:00:00');

        $this->gym = Sistema::factory()->alfagym()->create(['token' => 'chave-gym']);
        $revenda = Revenda::create(['nome' => 'Grupo Teste', 'ativo' => true]);

        $this->cliente = Cliente::create([
            'nome' => 'Grupo Teste', 'revenda_id' => $revenda->id, 'ativo' => true,
        ]);

        // A licença em vigor: anual, até 24/11/2027.
        $this->cliente->sistemas()->attach($this->gym->id, [
            'ativo' => true, 'status_saas' => 'ativo',
            'licenca_status' => 'ativa', 'plano' => 'anual',
            'licenca_inicio_em' => '2026-11-24', 'licenca_fim_em' => '2027-11-24',
            'licenca_id_externo' => '1',
        ]);

        $this->cliente->ancorarEm($this->gym, '6');
    }

    private function respostaDoRenovar(string $inicio, string $fim): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/api/matriz/v1/licencas/1/renovar' => Http::response([
                'contrato' => '1.0', 'sistema' => 'alfagym',
                'dados' => [
                    'id_externo' => '4', 'cliente_id_externo' => '6',
                    'status' => 'ativa', 'plano' => 'mensal',
                    'inicio_em' => $inicio, 'fim_em' => $fim,
                ],
            ], 201),
            '*/api/matriz/v1/licencas/*/bloquear' => Http::response([
                'contrato' => '1.0', 'sistema' => 'alfagym',
                'dados' => ['id_externo' => '6', 'status' => 'bloqueado'],
            ]),
        ]);
    }

    private function pivo(): object
    {
        return $this->cliente->fresh()->sistemas()->where('sistemas.id', $this->gym->id)->first()->pivot;
    }

    public function test_renovacao_na_fila_mantem_a_licenca_em_vigor_no_vinculo(): void
    {
        $this->respostaDoRenovar('2027-12-26', '2028-01-26');

        $this->actingAs(User::factory()->create())
            ->post(route('clientes.renovarLicenca', [$this->cliente, $this->gym]), ['tipo' => 'mensal'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Renovação agendada: começa quando a licença em vigor terminar (26/12/2027 a 26/01/2028).');

        $pivo = $this->pivo();
        $this->assertSame('anual', $pivo->plano);
        $this->assertSame('1', $pivo->licenca_id_externo);
        $this->assertStringStartsWith('2027-11-24', (string) $pivo->licenca_fim_em);
    }

    public function test_depois_da_renovacao_na_fila_suspender_age_sobre_a_licenca_em_vigor(): void
    {
        $this->respostaDoRenovar('2027-12-26', '2028-01-26');
        $this->actingAs(User::factory()->create());

        $gerenciador = new GerenciadorLicencaService($this->gym);
        $gerenciador->renovar($this->cliente->fresh(), ['tipo' => 'mensal', 'valor' => null, 'obs' => null]);
        $gerenciador->bloquear($this->cliente->fresh());

        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/api/matriz/v1/licencas/1/bloquear'));
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/api/matriz/v1/licencas/4/bloquear'));
    }

    /**
     * Renovação que já começou (o AlfaGym encerra a atual e emite a nova na
     * hora) continua trocando o vínculo para a licença nova.
     */
    public function test_renovacao_que_ja_vale_continua_substituindo_a_licenca(): void
    {
        $this->respostaDoRenovar('2026-11-24', '2026-12-24');

        $this->actingAs(User::factory()->create())
            ->post(route('clientes.renovarLicenca', [$this->cliente, $this->gym]), ['tipo' => 'mensal'])
            ->assertRedirect()
            ->assertSessionHas('status', 'Licença renovada com sucesso.');

        $pivo = $this->pivo();
        $this->assertSame('mensal', $pivo->plano);
        $this->assertSame('4', $pivo->licenca_id_externo);
    }
}
