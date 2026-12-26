<?php

namespace Tests\Feature\Suporte;

use App\Services\AvisoNoTelegram;
use App\Services\Suporte\AvisoNoTelegramDoSuporte;
use Illuminate\Http\Client\Request as Pedido;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * T-822: o suporte avisa num bot e grupo próprios. As chaves do vigia ficam
 * vazias em produção por decisão do dono (08/10/2026); ligar uma não pode
 * ligar a outra, nos dois sentidos.
 */
class TelegramDoSuporteSeparadoDoVigiaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    public function test_suporte_usa_o_proprio_bot_e_grupo(): void
    {
        config([
            'services.telegram' => ['bot_token' => null, 'chat_id_alertas' => null],
            'services.telegram_suporte' => ['bot_token' => 'bot-suporte', 'chat_id_alertas' => '-200'],
        ]);

        $this->assertTrue(app(AvisoNoTelegramDoSuporte::class)->enviar('oi'));
        $this->assertFalse(app(AvisoNoTelegram::class)->configurado(), 'as chaves do suporte não podem ligar o vigia');

        Http::assertSent(fn (Pedido $p) => str_contains($p->url(), '/botbot-suporte/') && $p['chat_id'] === '-200');
        Http::assertSentCount(1);
    }

    public function test_chaves_do_vigia_nao_ligam_o_suporte(): void
    {
        config([
            'services.telegram' => ['bot_token' => 'bot-vigia', 'chat_id_alertas' => '-100'],
            'services.telegram_suporte' => ['bot_token' => null, 'chat_id_alertas' => null],
        ]);

        $this->assertFalse(app(AvisoNoTelegramDoSuporte::class)->enviar('oi'));
        Http::assertNothingSent();
    }
}
