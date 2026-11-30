<?php

namespace Tests\Feature\NavegacaoClientes;

use App\Models\Cliente;
use App\Models\Revenda;
use App\Models\Sistema;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T-692: salvar a ficha do cliente ativava todo vínculo, inclusive o pendente
 * e o cancelado. A ficha marcava todos os sistemas ligados, e o salvar gravava
 * `ativo = true` em cada marcado — corrigir o telefone de um cliente pendente
 * do AlfaJornada o fazia ser cobrado sem passar pelo Liberar.
 */
class FichaNaoAtivaVinculoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAs(User::factory()->create());
    }

    private function cliente(): Cliente
    {
        $revenda = Revenda::create(['nome' => 'Invest Soluções', 'ativo' => true]);

        return Cliente::create([
            'nome' => 'Mercado Bom Preço',
            'razao_social' => 'Mercado Bom Preço',
            'revenda_id' => $revenda->id,
            'ativo' => true,
        ]);
    }

    /** O corpo mínimo que `clientes.update` aceita, mais os sistemas marcados. */
    private function salvar(Cliente $cliente, array $sistemas): void
    {
        $this->put(route('clientes.update', $cliente), [
            'revenda_id' => $cliente->revenda_id,
            'tipo_pessoa' => 'PJ',
            'razao_social' => $cliente->razao_social,
            'tipo_cliente' => 'AVULSO',
            'sistemas' => $sistemas,
        ])->assertRedirect(route('clientes.index'));
    }

    private function vinculo(Cliente $cliente, Sistema $sistema): object
    {
        return $cliente->sistemas()->where('sistemas.id', $sistema->id)->first()->pivot;
    }

    public function test_a_ficha_so_marca_os_vinculos_ativos(): void
    {
        $gym = Sistema::factory()->alfagym()->create(['nome' => 'AlfaGym']);
        $jornada = Sistema::factory()->alfajornada()->create(['nome' => 'AlfaJornada']);
        $control = Sistema::factory()->alfacontrol()->create(['nome' => 'AlfaControl']);

        $cliente = $this->cliente();
        $cliente->sistemas()->attach($gym->id, ['ativo' => true]);
        $cliente->sistemas()->attach($jornada->id, ['ativo' => false, 'status_saas' => 'pendente']);
        $cliente->sistemas()->attach($control->id, ['ativo' => false, 'cancelado_em' => '2026-10-01']);

        $html = $this->get(route('clientes.edit', $cliente))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/name="sistemas\[\]" value="'.$gym->id.'"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="sistemas\[\]" value="'.$jornada->id.'"[^>]*checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/name="sistemas\[\]" value="'.$control->id.'"[^>]*checked/', $html);
        $this->assertStringContainsString('pendente — liberar pela licença', $html);
    }

    public function test_salvar_a_ficha_nao_ativa_vinculo_pendente_nem_cancelado(): void
    {
        $gym = Sistema::factory()->alfagym()->create();
        $jornada = Sistema::factory()->alfajornada()->create();
        $control = Sistema::factory()->alfacontrol()->create();

        $cliente = $this->cliente();
        $cliente->sistemas()->attach($gym->id, ['ativo' => true]);
        $cliente->sistemas()->attach($jornada->id, ['ativo' => false, 'status_saas' => 'pendente']);
        $cliente->sistemas()->attach($control->id, ['ativo' => false, 'cancelado_em' => '2026-10-01']);

        // A ficha como ela abre agora: só o ativo marcado.
        $this->salvar($cliente, [$gym->id]);

        $this->assertTrue((bool) $this->vinculo($cliente, $gym)->ativo);

        $pendente = $this->vinculo($cliente, $jornada);
        $this->assertFalse((bool) $pendente->ativo, 'Salvar a ficha ativou o vínculo pendente.');
        $this->assertNull($pendente->cancelado_em, 'O pendente não marcado virou cancelado.');

        $cancelado = $this->vinculo($cliente, $control);
        $this->assertFalse((bool) $cancelado->ativo, 'Salvar a ficha religou o vínculo cancelado.');
        $this->assertSame('2026-10-01', substr((string) $cancelado->cancelado_em, 0, 10), 'A data do cancelamento mudou.');
    }

    public function test_marcar_o_pendente_na_ficha_nao_o_ativa(): void
    {
        $jornada = Sistema::factory()->alfajornada()->create();

        $cliente = $this->cliente();
        $cliente->sistemas()->attach($jornada->id, ['ativo' => false, 'status_saas' => 'pendente']);

        // Quem ativa o pendente é o Liberar — nem marcando de propósito ele passa.
        $this->salvar($cliente, [$jornada->id]);

        $this->assertFalse((bool) $this->vinculo($cliente, $jornada)->ativo);
    }

    public function test_desmarcar_continua_cancelando_o_ativo(): void
    {
        $gym = Sistema::factory()->alfagym()->create();

        $cliente = $this->cliente();
        $cliente->sistemas()->attach($gym->id, ['ativo' => true]);

        $this->salvar($cliente, []);

        $vinculo = $this->vinculo($cliente, $gym);
        $this->assertFalse((bool) $vinculo->ativo);
        $this->assertSame(now()->toDateString(), substr((string) $vinculo->cancelado_em, 0, 10));
    }

    public function test_remarcar_o_cancelado_de_proposito_religa(): void
    {
        $control = Sistema::factory()->alfacontrol()->create();

        $cliente = $this->cliente();
        $cliente->sistemas()->attach($control->id, ['ativo' => false, 'cancelado_em' => '2026-10-01']);

        $this->salvar($cliente, [$control->id]);

        $vinculo = $this->vinculo($cliente, $control);
        $this->assertTrue((bool) $vinculo->ativo);
        $this->assertNull($vinculo->cancelado_em);
    }
}
