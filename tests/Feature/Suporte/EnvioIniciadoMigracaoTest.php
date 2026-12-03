<?php

namespace Tests\Feature\Suporte;

use App\Models\SuporteConversa;
use App\Models\SuporteMensagem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Base do envio iniciado pela equipe (03/12/2026): as colunas existem e a conversa antiga segue válida. */
class EnvioIniciadoMigracaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_colunas_existem(): void
    {
        $this->assertTrue(Schema::hasColumns('suporte_conversas', ['consentimento_em', 'consentimento_origem']));
        $this->assertTrue(Schema::hasColumn('suporte_mensagens', 'modelo'));
    }

    public function test_conversa_sem_consentimento_continua_valida(): void
    {
        $c = SuporteConversa::create(['telefone' => '5527900000001']);
        $m = SuporteMensagem::create(['conversa_id' => $c->id, 'direcao' => 'pedro', 'texto' => 'oi']);

        $this->assertNull($c->fresh()->consentimento_em);
        $this->assertNull($c->fresh()->consentimento_origem);
        $this->assertNull($m->fresh()->modelo);
    }

    public function test_consentimento_e_modelo_gravam_e_voltam_tipados(): void
    {
        $c = SuporteConversa::create(['telefone' => '5527900000002', 'consentimento_em' => '2026-12-03 10:00:00', 'consentimento_origem' => 'pediu por ligação']);
        $m = SuporteMensagem::create(['conversa_id' => $c->id, 'direcao' => 'humano_matriz', 'modelo' => 'aviso_visita']);

        $this->assertSame('2026-12-03', $c->fresh()->consentimento_em->format('Y-m-d'));
        $this->assertSame('pediu por ligação', $c->fresh()->consentimento_origem);
        $this->assertSame('aviso_visita', $m->fresh()->modelo);
    }

    public function test_limite_diario_padrao_e_20(): void
    {
        $this->assertSame(20, config('services.whatsapp_suporte.limite_iniciadas_dia'));
    }
}
