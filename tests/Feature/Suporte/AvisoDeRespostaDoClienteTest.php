<?php

namespace Tests\Feature\Suporte;

use App\Models\SuporteConversa;
use App\Services\Suporte\AcessoInterno;
use App\Services\Suporte\CanalWhatsApp;
use App\Services\Suporte\Conhecimento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Pedido;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Aviso no Telegram quando o cliente responde (Felipe, 20/12/2026): só a primeira mensagem depois de uma
 * resposta, a qualquer hora. Nomes e números fictícios.
 */
class AvisoDeRespostaDoClienteTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $noTelegram = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // Domingo 22:00, fora do horário da equipe: o aviso sai mesmo assim.
        Carbon::setTestNow(Carbon::parse('2026-12-20 22:00', 'America/Sao_Paulo'));
        config(['services.telegram' => ['bot_token' => 'bot-teste', 'chat_id_alertas' => '-100'],
            'services.whatsapp_suporte.phone_number_id' => 'pn1']);
        Http::fake(function (Pedido $r) {
            $this->noTelegram[] = (string) $r['text'];

            return Http::response(['ok' => true]);
        });
    }

    private function chegou(string $telefone, string $id, string $texto = 'Oi, preciso de ajuda'): void
    {
        app(CanalWhatsApp::class)->receber(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => 'pn1'],
            'contacts' => [['wa_id' => $telefone, 'profile' => ['name' => 'Cliente Teste']]],
            'messages' => [['id' => $id, 'from' => $telefone, 'type' => 'text', 'text' => ['body' => $texto], 'timestamp' => (string) now()->timestamp]],
        ]]]]]]);
    }

    public function test_conversa_nova_avisa_mesmo_fora_do_horario(): void
    {
        $this->chegou('5527911112222', 'w1');

        $this->assertCount(1, $this->noTelegram);
        $this->assertStringContainsString('Cliente Teste', $this->noTelegram[0]);
        $this->assertStringContainsString('Oi, preciso de ajuda', $this->noTelegram[0]);
    }

    public function test_numero_da_lista_interna_tambem_avisa(): void
    {
        app(Conhecimento::class)->gravarAjuste(AcessoInterno::AJUSTE, '+55 27 91111-2222 | Teste | suporte');

        $this->chegou('5527911112222', 'w1');

        $this->assertCount(1, $this->noTelegram);
    }

    public function test_rajada_do_cliente_avisa_uma_vez_so(): void
    {
        $this->chegou('5527911112222', 'w1');
        $this->chegou('5527911112222', 'w2', 'Alô?');

        $this->assertCount(1, $this->noTelegram);
    }

    public function test_nova_mensagem_depois_de_resposta_avisa_de_novo(): void
    {
        $this->chegou('5527911112222', 'w1');
        SuporteConversa::first()->update(['ultima_mensagem_em' => now()->addMinute()]);
        $this->chegou('5527911112222', 'w2', 'Obrigado, mas ainda não funciona');

        $this->assertCount(2, $this->noTelegram);
        $this->assertStringContainsString('ainda não funciona', $this->noTelegram[1]);
    }

    public function test_telegram_fora_do_ar_nao_derruba_o_recebimento(): void
    {
        Http::fake(fn () => Http::response(['ok' => false], 500));
        $this->chegou('5527911112222', 'w1');

        $this->assertSame(1, SuporteConversa::count());
        $this->assertSame(1, SuporteConversa::first()->mensagens()->count());
    }
}
