<?php

namespace Tests\Feature\Suporte;

use App\Models\SuporteConversa;
use App\Services\Suporte\AlertasDoSuporte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Pedido;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Os avisos do suporte no grupo do Telegram (Felipe, 30/11/2026): 1 hora sem resposta, fila acima de 3 e o
 * resumo de quem ficou sem resposta antes da abertura. Fora do horário, nada além do resumo. Nomes e números fictícios.
 */
class AlertasDoSuporteTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $noTelegram = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // Uma segunda-feira, 10:00, dentro do horário.
        $this->agora('2026-11-09 10:00');
        config(['services.telegram_suporte' => ['bot_token' => 'bot-teste', 'chat_id_alertas' => '-100']]);
        Http::fake(function (Pedido $r) {
            $this->noTelegram[] = (string) $r['text'];

            return Http::response(['ok' => true]);
        });
    }

    private function agora(string $quando): void
    {
        Carbon::setTestNow(Carbon::parse($quando, 'America/Sao_Paulo'));
    }

    private function conversa(string $nome, string $escreveu, string $situacao = 'pedro', ?string $fila = null): SuporteConversa
    {
        $quando = Carbon::parse($escreveu, 'America/Sao_Paulo');

        return SuporteConversa::create(['telefone' => '55279'.random_int(10000000, 99999999), 'nome_perfil' => $nome, 'situacao' => $situacao,
            'ultima_entrada_em' => $quando, 'ultima_mensagem_em' => $quando, 'fila_desde' => $fila ? Carbon::parse($fila, 'America/Sao_Paulo') : null]);
    }

    private function rodar(): int
    {
        return app(AlertasDoSuporte::class)->rodar();
    }

    public function test_mais_de_uma_hora_sem_resposta_avisa_uma_vez_so(): void
    {
        $this->conversa('Colégio Teste', '2026-11-09 08:50');

        $this->assertSame(1, $this->rodar());
        $this->assertStringContainsString('Colégio Teste', $this->noTelegram[0]);
        $this->assertStringContainsString('com o Pedro', $this->noTelegram[0]);

        $this->agora('2026-11-09 10:05');
        $this->assertSame(0, $this->rodar());
        $this->assertCount(1, $this->noTelegram);
    }

    public function test_menos_de_uma_hora_nao_avisa(): void
    {
        $this->conversa('Colégio Teste', '2026-11-09 09:30');

        $this->assertSame(0, $this->rodar());
        $this->assertSame([], $this->noTelegram);
    }

    public function test_conversa_respondida_nao_avisa(): void
    {
        $c = $this->conversa('Colégio Teste', '2026-11-09 08:00');
        $c->update(['ultima_mensagem_em' => Carbon::parse('2026-11-09 08:01', 'America/Sao_Paulo')]);

        $this->assertSame(0, $this->rodar());
    }

    public function test_cliente_que_volta_a_escrever_gera_novo_aviso(): void
    {
        $c = $this->conversa('Colégio Teste', '2026-11-09 08:50');
        $this->rodar();
        $novo = Carbon::parse('2026-11-09 09:10', 'America/Sao_Paulo');
        $c->update(['ultima_entrada_em' => $novo, 'ultima_mensagem_em' => $novo]);
        $this->agora('2026-11-09 10:15');

        $this->assertSame(1, $this->rodar());
        $this->assertCount(2, $this->noTelegram);
    }

    public function test_conversa_na_fila_das_pessoas_fica_com_o_lembrete_e_nao_ganha_o_aviso_de_uma_hora(): void
    {
        $this->conversa('Colégio Teste', '2026-11-09 08:50', 'humano', '2026-11-09 08:50');

        $this->assertSame(0, $this->rodar());
        $this->assertSame([], $this->noTelegram);
    }

    public function test_conversa_do_gestor_nao_conta(): void
    {
        $this->conversa('Colégio Teste', '2026-11-09 08:00', 'gestor');

        $this->assertSame(0, $this->rodar());
    }

    public function test_fila_com_mais_de_tres_avisa_ao_cruzar_e_nao_repete(): void
    {
        foreach (['A', 'B', 'C'] as $n) {
            $this->conversa("Cliente {$n}", '2026-11-09 09:30', 'humano', '2026-11-09 09:30');
        }
        $this->assertSame(0, $this->rodar());

        // A quarta é um cliente que espera o Pedro há mais de 15 min: conta também.
        $this->conversa('Cliente D', '2026-11-09 09:40');
        $this->assertSame(1, $this->rodar());
        $this->assertStringContainsString('4 conversas esperando', $this->noTelegram[0]);

        $this->agora('2026-11-09 10:01');
        $this->assertSame(0, $this->rodar());
        $this->assertCount(1, $this->noTelegram);
    }

    public function test_fila_volta_a_avisar_depois_de_baixar(): void
    {
        $cs = collect(['A', 'B', 'C', 'D'])->map(fn ($n) => $this->conversa("Cliente {$n}", '2026-11-09 09:30', 'humano', '2026-11-09 09:30'));
        $this->rodar();

        $cs[0]->update(['ultima_mensagem_em' => now()]);
        $this->rodar();
        $cs[0]->update(['ultima_mensagem_em' => Carbon::parse('2026-11-09 09:30', 'America/Sao_Paulo')]);

        $this->assertSame(1, $this->rodar());
        $this->assertCount(2, array_filter($this->noTelegram, fn ($t) => str_contains($t, 'conversas esperando')));
    }

    public function test_fora_do_horario_nao_avisa_nada(): void
    {
        $this->conversa('Colégio Teste', '2026-11-09 17:00');
        $this->agora('2026-11-09 19:30');

        $this->assertSame(0, $this->rodar());
        $this->assertSame([], $this->noTelegram);
    }

    public function test_resumo_da_abertura_lista_quem_escreveu_ontem_e_nao_repete(): void
    {
        $this->conversa('Cliente de ontem', '2026-11-08 17:00');
        $this->conversa('Cliente de hoje', '2026-11-09 09:40');
        $this->agora('2026-11-09 08:00');

        $this->assertSame(1, $this->rodar());
        $this->assertStringContainsString('Cliente de ontem', $this->noTelegram[0]);
        $this->assertStringNotContainsString('Cliente de hoje', $this->noTelegram[0]);

        $this->agora('2026-11-09 08:01');
        $this->assertSame(0, $this->rodar());
        $this->assertCount(1, $this->noTelegram);
    }

    public function test_resumo_de_segunda_alcanca_a_sexta_a_noite(): void
    {
        $this->conversa('Cliente de sexta', '2026-11-06 17:40');
        $this->agora('2026-11-09 08:00');

        $this->rodar();
        $this->assertStringContainsString('Cliente de sexta', $this->noTelegram[0]);
    }

    public function test_sem_ninguem_esperando_o_resumo_nao_manda_nada(): void
    {
        $this->agora('2026-11-09 08:00');

        $this->assertSame(0, $this->rodar());
        $this->assertSame([], $this->noTelegram);
    }

    public function test_sem_telegram_configurado_nao_quebra(): void
    {
        config(['services.telegram_suporte' => ['bot_token' => null, 'chat_id_alertas' => null]]);
        $this->conversa('Colégio Teste', '2026-11-09 08:50');

        $this->assertSame(1, $this->rodar());
        $this->assertSame([], $this->noTelegram);
    }
}
