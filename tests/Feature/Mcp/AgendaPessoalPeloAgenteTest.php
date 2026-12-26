<?php

namespace Tests\Feature\Mcp;

use App\Models\SecretarioEmail;
use App\Models\SecretarioEmailConta;
use App\Models\SecretarioGoogleAgenda;
use App\Models\SecretarioGoogleConta;
use App\Models\SecretarioGoogleEvento;
use App\Models\SecretarioItem;
use App\Models\SecretarioProposta;
use App\Models\User;
use App\Services\Secretario\Propostas;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Secretario\GoogleNosTestes;
use Tests\Feature\Secretario\SecretarioNosTestes;
use Tests\TestCase;

/**
 * A agenda pessoal e os e-mails pela porta HTTP do MCP, em nome da pessoa.
 * Sexta, 16/10/2026, 10:00.
 */
class AgendaPessoalPeloAgenteTest extends TestCase
{
    use GoogleNosTestes, RefreshDatabase, SecretarioNosTestes;

    private const PESSOAIS = ['ver_minha_agenda', 'criar_evento_google', 'ver_meus_emails'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00', 'America/Sao_Paulo'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-16 10:00', 'America/Sao_Paulo'));
        $this->configurarGoogle();
    }

    private function rpc(User $u, array $capacidades, string $metodo, array $params = [])
    {
        // Cada chamada é um pedido novo: sem isto o guarda devolve o usuário do pedido anterior.
        $this->app['auth']->forgetGuards();

        return $this->withToken($u->createToken('t', $capacidades)->plainTextToken)
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $metodo, 'params' => $params], ['Accept' => 'application/json, text/event-stream']);
    }

    /** @return array{0: bool, 1: mixed} se foi erro, e o conteúdo */
    private function usar(User $u, string $nome, array $args = []): array
    {
        $r = $this->rpc($u, ['mcp', 'secretario'], 'tools/call', ['name' => $nome, 'arguments' => $args]);
        $texto = (string) $r->json('result.content.0.text');

        return [(bool) $r->json('result.isError'), json_decode($texto, true) ?? $texto];
    }

    /** O Google que guarda o que recebeu e, como o de verdade, recusa código repetido. */
    private function googleQueGuarda(): \stdClass
    {
        $g = (object) ['eventos' => [], 'perdeResposta' => false, 'leituraFalha' => false, 'encurta' => false];
        $this->fakeGoogle(['www.googleapis.com/calendar/v3/calendars/*' => function (Request $r) use ($g) {
            if ($r->method() === 'POST') {
                $id = $r->data()['id'];
                if (isset($g->eventos[$id])) {
                    return Http::response(['error' => ['code' => 409]], 409);
                }
                $g->eventos[$id] = $r->data() + ['htmlLink' => 'https://www.google.com/calendar/event?eid=x', 'status' => 'confirmed'];
                if ($g->encurta) {
                    $g->eventos[$id]['end'] = $g->eventos[$id]['start'];
                }

                return $g->perdeResposta ? Http::response([], 500) : Http::response($g->eventos[$id]);
            }
            $partes = explode('/events', explode('?', $r->url())[0]);
            if (($partes[1] ?? '') === '') {
                return Http::response(['items' => array_values($g->eventos)]);
            }
            $e = $g->leituraFalha ? null : ($g->eventos[ltrim($partes[1], '/')] ?? null);

            return $e ? Http::response($e) : Http::response([], $g->leituraFalha ? 500 : 404);
        }]);

        return $g;
    }

    public function test_token_comum_nao_ve_nem_usa_as_pessoais(): void
    {
        $u = $this->dono(telegram: false);
        $nomes = $this->rpc($u, ['mcp'], 'tools/list')->json('result.tools.*.name');
        $this->assertSame([], array_intersect(self::PESSOAIS, $nomes));
        foreach (self::PESSOAIS as $nome) {
            $r = $this->rpc($u, ['mcp'], 'tools/call', ['name' => $nome, 'arguments' => []]);
            $this->assertStringContainsString('not found', (string) $r->json('error.message'), $nome);
        }

        $nomes = $this->rpc($u, ['mcp', 'secretario'], 'tools/list')->json('result.tools.*.name');
        $this->assertSame([], array_diff(self::PESSOAIS, $nomes));
        $this->assertContains('criar_tarefa', $nomes);
    }

    public function test_capacidade_nao_substitui_a_permissao_da_tela(): void
    {
        $u = User::factory()->semPerfil()->create();
        foreach (self::PESSOAIS as $nome) {
            [$erro, $texto] = $this->usar($u, $nome, ['titulo' => 'X', 'data' => '2026-10-20', 'hora' => '10:00']);
            $this->assertTrue($erro);
            $this->assertStringContainsString('não tem permissão', $texto);
        }
    }

    public function test_minha_agenda_traz_titulos_e_so_os_meus(): void
    {
        $this->eventosGoogle['felipe@gmail.com'] = [['id' => 'g1', 'status' => 'confirmed', 'summary' => 'Reunião comercial', 'start' => ['dateTime' => '2026-10-17T10:00:00-03:00'], 'end' => ['dateTime' => '2026-10-17T11:00:00-03:00']]];
        $this->fakeGoogle();
        $u = $this->dono(telegram: false);
        $this->conectarGoogle($u);
        $outro = User::factory()->create();
        SecretarioItem::create(['user_id' => $outro->id, 'tipo' => 'lembrete', 'titulo' => 'Segredo do outro', 'quando' => '2026-10-17 09:00:00', 'origem' => 'matriz']);

        [$erro, $r] = $this->usar($u, 'ver_minha_agenda', ['de' => '2026-10-17', 'dias' => 1]);

        $this->assertFalse($erro);
        $this->assertSame(['Reunião comercial'], array_column($r['itens'], 'titulo'));
        $this->assertSame('ok', $r['google']['estado']);
        $this->assertStringNotContainsString('SECRETO', json_encode($r));

        SecretarioGoogleConta::where('user_id', $u->id)->update(['sincronizado_em' => now()->subHours(5)]);
        [, $r] = $this->usar($u, 'ver_minha_agenda');
        $this->assertStringContainsString('pode faltar evento', $r['google']['aviso']);
    }

    public function test_evento_so_nasce_com_a_proposta_e_e_conferido_no_google(): void
    {
        $g = $this->googleQueGuarda();
        $u = $this->dono(telegram: false);
        $this->conectarGoogle($u);

        [$erro, $p] = $this->usar($u, 'criar_evento_google', ['titulo' => 'Visita técnica', 'data' => '2026-10-20', 'hora' => '14:00', 'agenda' => 'vixcard']);
        $this->assertFalse($erro);
        $this->assertStringContainsString('agenda VixCard', $p['resumo']);
        $this->assertSame([], $g->eventos, 'Nada criado antes do sim');

        [$erro, $r] = $this->usar($u, 'criar_evento_google', ['proposta' => $p['proposta']]);
        $this->assertFalse($erro);
        $this->assertTrue($r['conferido']);
        $this->assertStringContainsString('Conferido: está no Google', $r['mensagem']);

        $this->usar($u, 'criar_evento_google', ['proposta' => $p['proposta']]);
        $this->assertCount(1, $g->eventos, 'Confirmar de novo não cria outro');
        $this->assertArrayNotHasKey('attendees', array_values($g->eventos)[0]);
    }

    public function test_resposta_perdida_nao_vira_evento_duplicado(): void
    {
        $g = $this->googleQueGuarda();
        $u = $this->dono(telegram: false);
        $this->conectarGoogle($u);
        [, $p] = $this->usar($u, 'criar_evento_google', ['titulo' => 'Visita', 'data' => '2026-10-20', 'hora' => '14:00']);

        // Criou, a resposta se perdeu e nem reler deu: diz que não sabe.
        $g->perdeResposta = $g->leituraFalha = true;
        [$erro, $texto] = $this->usar($u, 'criar_evento_google', ['proposta' => $p['proposta']]);
        $this->assertTrue($erro);
        $this->assertStringContainsString('resposta incerta', $texto);

        // Tentar de novo acha o que já existe, em vez de criar outro.
        $g->perdeResposta = $g->leituraFalha = false;
        [$erro, $r] = $this->usar($u, 'criar_evento_google', ['proposta' => $p['proposta']]);
        $this->assertFalse($erro);
        $this->assertTrue($r['conferido']);
        $this->assertCount(1, $g->eventos);
        $this->assertSame(1, SecretarioItem::where('origem', 'google')->count());
    }

    public function test_evento_mudado_no_google_apos_resposta_perdida_nao_e_adotado(): void
    {
        $g = $this->googleQueGuarda();
        $g->encurta = $g->perdeResposta = true;
        $u = $this->dono(telegram: false);
        $this->conectarGoogle($u);
        [, $p] = $this->usar($u, 'criar_evento_google', ['titulo' => 'Visita', 'data' => '2026-10-20', 'hora' => '14:00']);
        foreach ([1, 2] as $vez) {
            $this->assertTrue($this->usar($u, 'criar_evento_google', ['proposta' => $p['proposta']])[0]);
        }
        $this->assertCount(1, $g->eventos);
        $this->assertSame(0, SecretarioItem::where('origem', 'google')->count());
    }

    public function test_conflito_depois_da_meia_noite_aparece(): void
    {
        $this->googleQueGuarda();
        $u = $this->dono(telegram: false);
        $this->conectarGoogle($u);
        SecretarioGoogleEvento::create(['user_id' => $u->id, 'agenda_id' => SecretarioGoogleAgenda::where('user_id', $u->id)->value('id'), 'google_id' => 'x',
            'titulo' => 'Plantão', 'inicio' => '2026-10-21 01:00:00', 'fim' => '2026-10-21 01:30:00', 'dia_inteiro' => false]);
        [, $p] = $this->usar($u, 'criar_evento_google', ['titulo' => 'Virada', 'data' => '2026-10-20', 'hora' => '23:00', 'duracao_min' => 180]);
        $this->assertStringContainsString('Conflita com: 01:00 Plantão', $p['resumo']);
    }

    public function test_so_diz_conferido_se_o_evento_e_o_pedido(): void
    {
        $g = $this->googleQueGuarda();
        $g->encurta = true;
        $u = $this->dono(telegram: false);
        $this->conectarGoogle($u);
        [, $p] = $this->usar($u, 'criar_evento_google', ['titulo' => 'Visita', 'data' => '2026-10-20', 'hora' => '14:00']);
        [$erro, $r] = $this->usar($u, 'criar_evento_google', ['proposta' => $p['proposta']]);
        $this->assertFalse($erro);
        $this->assertFalse($r['conferido']);
        $this->assertStringContainsString('não consegui conferir', $r['mensagem']);
    }

    public function test_recusas_do_evento(): void
    {
        $g = $this->googleQueGuarda();
        $u = $this->dono(telegram: false);
        $args = ['titulo' => 'Visita', 'data' => '2026-10-20', 'hora' => '14:00'];

        [$erro, $texto] = $this->usar($u, 'criar_evento_google', $args);
        $this->assertTrue($erro);
        $this->assertStringContainsString('não está conectado', $texto);

        $conta = $this->conectarGoogle($u);
        [$erro, $texto] = $this->usar($u, 'criar_evento_google', ['agenda' => 'Elabore'] + $args);
        $this->assertTrue($erro);
        $this->assertStringContainsString('Não há agenda "Elabore"', $texto);
        SecretarioGoogleAgenda::create(['user_id' => $u->id, 'google_id' => 'outra', 'nome' => 'VIXCARD', 'primaria' => false, 'incluida' => true]);
        [$erro, $texto] = $this->usar($u, 'criar_evento_google', ['agenda' => 'VixCard'] + $args);
        $this->assertTrue($erro);
        $this->assertStringContainsString('mais de uma agenda', $texto);
        [$erro, $texto] = $this->usar($u, 'criar_evento_google', ['data' => '2026-10-15'] + $args);
        $this->assertTrue($erro);
        $this->assertStringContainsString('já passou', $texto);

        // Proposta de outra pessoa, ou nascida em outro canal, não se confirma por aqui.
        [, $p] = $this->usar($u, 'criar_evento_google', $args);
        $outro = $this->dono(telegram: false);
        $this->assertTrue($this->usar($outro, 'criar_evento_google', ['proposta' => $p['proposta']])[0]);
        SecretarioProposta::whereKey($p['proposta'])->update(['origem' => 'matriz']);
        $this->assertTrue($this->usar($u, 'criar_evento_google', ['proposta' => $p['proposta']])[0]);

        $conta->update(['situacao' => SecretarioGoogleConta::MAQUINA]);
        [$erro, $texto] = $this->usar($u, 'criar_evento_google', $args);
        $this->assertTrue($erro);
        $this->assertStringContainsString('só lê a sua agenda', $texto);
        $this->assertSame([], $g->eventos);
    }

    public function test_sim_do_telegram_nao_confirma_a_proposta_do_agente(): void
    {
        $g = $this->googleQueGuarda();
        $u = $this->dono(telegram: false);
        $this->conectarGoogle($u);
        [, $p] = $this->usar($u, 'criar_evento_google', ['titulo' => 'Visita', 'data' => '2026-10-20', 'hora' => '14:00']);

        $this->assertNull(app(Propostas::class)->responder($u, 'sim'));
        $this->assertSame([], $g->eventos);
        app(Propostas::class)->criar($u, 'me lembra amanhã às 9h de ligar', 'telegram');
        $this->assertSame(SecretarioProposta::PENDENTE, SecretarioProposta::find($p['proposta'])->status);
    }

    public function test_emails_so_os_meus_sem_corpo_e_com_totais(): void
    {
        $u = $this->dono(telegram: false);
        [$erro, $texto] = $this->usar($u, 'ver_meus_emails');
        $this->assertTrue($erro);
        $this->assertStringContainsString('Nenhuma caixa', $texto);

        foreach ([$u, $this->dono(telegram: false)] as $n => $pessoa) {
            $conta = SecretarioEmailConta::create(['user_id' => $pessoa->id, 'rotulo' => 'VixCard', 'host' => 'h', 'porta' => 993, 'seguranca' => 'ssl', 'usuario' => 'f@vix.local', 'senha' => 'SENHA-SECRETA', 'lida_em' => now()->subMinutes(5)]);
            SecretarioEmail::create(['user_id' => $pessoa->id, 'conta_id' => $conta->id, 'pasta' => 'INBOX', 'uidvalidity' => 1, 'uid' => 1, 'message_id' => "m{$n}", 'de_nome' => 'Maria', 'de_email' => 'maria@fora.com',
                'assunto' => $n ? 'Do outro' : 'Contrato', 'recebido_em' => now()->subHour(), 'tipo' => 'outro', 'urgencia' => 'alta', 'pede_retorno' => true, 'enviado' => false, 'respondido' => false]);
        }

        [$erro, $r] = $this->usar($u, 'ver_meus_emails');
        $this->assertFalse($erro);
        $this->assertSame([1, 1, 1], [$r['total_recebidos'], $r['total_importantes'], $r['total_aguardando']]);
        $this->assertSame('Contrato', $r['importantes'][0]['assunto']);
        $this->assertStringNotContainsString('Do outro', json_encode($r));
        $this->assertStringNotContainsString('SECRETA', json_encode($r));
    }

    public function test_token_pessoal_vence_e_se_revoga_sozinho(): void
    {
        $u = User::factory()->create(['email' => 'dono@alfa.test']);
        $this->artisan('alfa:mcp-token', ['email' => $u->email, '--nome' => 'comum'])->assertSuccessful();
        $this->artisan('alfa:mcp-token', ['email' => $u->email, '--nome' => 'jarvis', '--pessoal' => true])->assertSuccessful();
        $this->assertNull($u->tokens()->where('name', 'comum')->sole()->expires_at);
        $pessoal = $u->tokens()->where('name', 'jarvis')->sole();
        $this->assertSame(['mcp', 'secretario'], $pessoal->abilities);
        $this->assertTrue($pessoal->expires_at->isSameDay(now()->addDays(90)));

        $this->artisan('alfa:mcp-token', ['email' => $u->email, '--revogar' => true, '--pessoal' => true])->assertSuccessful();
        $this->assertSame(['comum'], $u->tokens()->pluck('name')->all());
    }
}
