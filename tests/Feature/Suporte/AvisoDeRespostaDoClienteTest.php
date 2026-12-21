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
 * Aviso no Telegram quando o cliente responde (Felipe, 20/12/2026): com o Pedro, cada mensagem e cada resposta;
 * a qualquer hora. Nomes e números fictícios.
 */
class AvisoDeRespostaDoClienteTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $noTelegram = [];

    private int $saidas = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // Domingo 22:00, fora do horário da equipe: o aviso sai mesmo assim.
        Carbon::setTestNow(Carbon::parse('2026-12-20 22:00', 'America/Sao_Paulo'));
        config(['services.telegram_suporte' => ['bot_token' => 'bot-teste', 'chat_id_alertas' => '-100'],
            'services.whatsapp_suporte.phone_number_id' => 'pn1']);
        Http::fake(function (Pedido $r) {
            if (str_contains($r->url(), 'api.telegram.org')) {
                $this->noTelegram[] = (string) $r['text'];
            }

            return Http::response(['ok' => true, 'messages' => [['id' => 'saida-'.++$this->saidas]]]);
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

    public function test_com_o_pedro_cada_mensagem_do_cliente_avisa(): void
    {
        $this->chegou('5527911112222', 'w1');
        $this->chegou('5527911112222', 'w2', 'Alô?');

        $this->assertCount(2, $this->noTelegram);
        $this->assertStringContainsString('Nova mensagem do cliente', $this->noTelegram[1]);
        $this->assertStringContainsString('Alô?', $this->noTelegram[1]);
    }

    public function test_com_uma_pessoa_a_rajada_avisa_uma_vez_so(): void
    {
        $this->chegou('5527911112222', 'w1');
        SuporteConversa::first()->update(['situacao' => 'humano', 'ultima_mensagem_em' => now()->addMinute()]);
        $this->chegou('5527911112222', 'w2', 'Obrigado, mas ainda não funciona');
        $this->chegou('5527911112222', 'w3', 'Alô?');

        $this->assertCount(2, $this->noTelegram);
        $this->assertStringContainsString('ainda não funciona', $this->noTelegram[1]);
    }

    public function test_resposta_do_pedro_avisa_e_a_da_pessoa_nao(): void
    {
        config(['services.whatsapp_suporte.token' => 't']);
        $this->chegou('5527911112222', 'w1');
        $canal = app(CanalWhatsApp::class);

        $canal->enviar(SuporteConversa::first(), 'Já estou olhando', 'pedro');
        $canal->enviar(SuporteConversa::first(), 'Aqui é a equipe', 'humano_matriz');

        $this->assertCount(2, $this->noTelegram);
        $this->assertStringContainsString('Nova resposta do Pedro', $this->noTelegram[1]);
        $this->assertStringContainsString('Já estou olhando', $this->noTelegram[1]);
    }

    public function test_volta_do_menu_do_gestor_avisa(): void
    {
        $c = CanalWhatsApp::conversaDoTelefone('5527911112222');
        $c->update(['situacao' => 'gestor']);
        $this->chegou('5527911112222', 'w1', 'Voltei');
        $this->assertCount(0, $this->noTelegram);

        app(CanalWhatsApp::class)->aplicarEstadoDoGestor($c->id, [$c->telefone => ['conversa_id' => 7, 'com_pedro' => true]]);

        $this->assertCount(1, $this->noTelegram);
        $this->assertStringContainsString('Voltei', $this->noTelegram[0]);
    }

    public function test_telegram_fora_do_ar_nao_derruba_o_recebimento(): void
    {
        Http::fake(fn () => Http::response(['ok' => false], 500));
        $this->chegou('5527911112222', 'w1');

        $this->assertSame(1, SuporteConversa::count());
        $this->assertSame(1, SuporteConversa::first()->mensagens()->count());
    }
}
