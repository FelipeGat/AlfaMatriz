<?php

namespace Tests\Feature\IntegracaoMultiSistema;

use App\Models\Cliente;
use App\Models\Sistema;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * T-689: a tela decide o vínculo pelo `status` do `/clientes`, e não só pelo
 * `ativo`. O cliente que aguarda licença sai com `ativo=false` e
 * `status=pendente` no AlfaControl, no AlfaGym e no AlfaJornada; decidido pelo
 * `ativo`, ele aparecia "sem sistema" justamente quando precisava do Liberar
 * (foi o que aconteceu no teste da T-598, em 19/11/2026). A cobrança continua
 * pelo `ativo`.
 */
class VinculoPendentePeloStatusTest extends TestCase
{
    use RefreshDatabase;

    private Sistema $jornada;

    protected function setUp(): void
    {
        parent::setUp();

        // O Liberar só aparece para sistema que gerencia licença; a factory
        // `alfajornada()` traz só a sincronização.
        $this->jornada = Sistema::factory()->alfajornada()->create([
            'token' => 'chave-jornada',
            'capacidades' => ['sincroniza', 'sincroniza_uso', 'sincroniza_licencas', 'gerencia_licenca'],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            '*jornada.alfasolucoes.cloud/api/matriz/v1/revendas*' => $this->envelope([]),
            '*jornada.alfasolucoes.cloud/api/matriz/v1/clientes*' => $this->envelope([[
                'id_externo' => '3',
                'nome' => 'Cliente Teste T-689',
                'ativo' => false,
                'status' => 'pendente',
            ]]),
            '*jornada.alfasolucoes.cloud/api/matriz/v1/licencas*' => $this->envelope([]),
            '*jornada.alfasolucoes.cloud/api/matriz/v1/uso*' => $this->envelope([]),
        ]);

        $this->artisan('alfa:sincronizar-sistemas', ['--sistema' => 'alfajornada'])->assertSuccessful();
    }

    private function envelope(array $dados): mixed
    {
        return Http::response(['contrato' => '1.0', 'sistema' => 'alfajornada', 'dados' => $dados]);
    }

    private function cliente(): Cliente
    {
        return Cliente::porOrigemExterna($this->jornada, '3');
    }

    public function test_pendente_com_ativo_false_mostra_o_sistema_e_o_liberar(): void
    {
        $cliente = $this->cliente();

        $html = $this->actingAs(User::factory()->create())
            ->get(route('clientes.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('liberar-licenca-'.$cliente->id.'-'.$this->jornada->id, $html);
        $this->assertStringNotContainsString('>nenhum<', preg_replace('/\s+/', '', $html),
            'O vínculo pendente tinha de aparecer na coluna de sistemas.');
        $this->assertStringContainsString(
            route('clientes.liberarLicenca', [$cliente, $this->jornada]),
            $html
        );
    }

    public function test_filtro_por_sistema_inclui_o_pendente(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('clientes.index', ['sistema' => $this->jornada->id]))
            ->assertOk()
            ->assertSee('Cliente Teste T-689');
    }

    public function test_pendente_nao_entra_na_cobranca(): void
    {
        $this->assertSame(0, $this->jornada->clientesAtivosCount());
        $this->assertCount(0, $this->jornada->clientesComVinculoAtivo());
    }

    public function test_vinculo_inativo_sem_pendencia_continua_fora_da_tela(): void
    {
        $vinculo = $this->cliente()->sistemas()->first()->pivot;
        $this->assertTrue($vinculo->aparece());

        $this->cliente()->sistemas()->updateExistingPivot($this->jornada->id, [
            'ativo' => false, 'status_saas' => 'cancelado',
        ]);

        $this->assertFalse($this->cliente()->sistemas()->first()->pivot->aparece());
    }
}
