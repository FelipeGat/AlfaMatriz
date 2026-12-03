<?php

namespace Tests\Feature\Suporte;

use App\Models\SuporteConversa;
use App\Models\User;
use App\Services\Suporte\CanalWhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Envio iniciado pela equipe, ramo direto na Meta (03/12/2026). */
class IniciarPorModeloTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp_suporte.phone_number_id' => '123', 'services.whatsapp_suporte.token' => 't',
            'services.suporte_gestor.url' => null, 'services.suporte_gestor.token' => null]);
    }

    private function meta(int $status = 200, ?array $corpo = null): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($corpo ?? ['messages' => [['id' => 'wamid.x']]], $status)]);
    }

    private function conversa(array $extra = []): SuporteConversa
    {
        return SuporteConversa::create(array_merge(['telefone' => '5527900000010', 'consentimento_em' => now(), 'consentimento_origem' => 'ligação'], $extra));
    }

    private function enviar(SuporteConversa $c): mixed
    {
        return app(CanalWhatsApp::class)->iniciarPorModelo($c, 'aviso_visita', 'pt_BR', ['Ana'], 'Olá, Ana', User::factory()->create());
    }

    public function test_envia_grava_modelo_e_autor(): void
    {
        $this->meta();
        $m = $this->enviar($this->conversa());

        $this->assertSame('aviso_visita', $m->modelo);
        $this->assertSame('enviada', $m->status);
        $this->assertNotNull($m->autor_id);
        Http::assertSent(fn ($r) => $r['type'] === 'template' && $r['template']['name'] === 'aviso_visita'
            && $r['template']['components'][0]['parameters'][0]['text'] === 'Ana');
    }

    public function test_sem_consentimento_recusa_sem_chamar_a_meta(): void
    {
        $this->meta();
        $this->expectException(ValidationException::class);
        try {
            $this->enviar($this->conversa(['consentimento_em' => null]));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_janela_aberta_recusa(): void
    {
        $this->expectException(ValidationException::class);
        $this->enviar($this->conversa(['ultima_entrada_em' => now()->subHour()]));
    }

    public function test_limite_diario(): void
    {
        $this->meta();
        config(['services.whatsapp_suporte.limite_iniciadas_dia' => 1]);
        $this->enviar($this->conversa());
        $this->expectException(ValidationException::class);
        $this->enviar(SuporteConversa::create(['telefone' => '5527900000011', 'consentimento_em' => now()]));
    }

    public function test_recusa_da_meta_registra_falha_e_levanta(): void
    {
        $this->meta(400, ['error' => ['message' => 'template reprovado']]);
        $c = $this->conversa();
        try {
            $this->enviar($c);
            $this->fail('devia recusar');
        } catch (ValidationException) {
        }
        $this->assertSame('falhou', $c->mensagens()->first()->status);
    }
}
