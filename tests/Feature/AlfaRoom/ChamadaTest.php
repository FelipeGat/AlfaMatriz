<?php

namespace Tests\Feature\AlfaRoom;

use App\Models\Chamada;
use App\Models\ChamadaParticipante;
use App\Models\Cliente;
use App\Models\ClienteComputador;
use App\Models\ClienteTelefone;
use App\Models\Revenda;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AlfaRoom, chamada (10/12/2026): o link que vai ao cliente pelo WhatsApp, a
 * sala sem login do lado dele, o passe do LiveKit e o encerramento que tira
 * todo mundo e mata o link. Sem gravação: o que fica é quem entrou e quando.
 */
class ChamadaTest extends TestCase
{
    use RefreshDatabase;

    private const SEGREDO = 'segredo-de-teste-com-32-caracteres!!';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 14:00:00'));
        config([
            'alfaroom.livekit.url' => 'wss://livekit.teste:7443',
            'alfaroom.livekit.api' => '',
            'alfaroom.livekit.key' => 'alfaroom-teste',
            'alfaroom.livekit.secret' => self::SEGREDO,
        ]);
        Http::fake(['*' => Http::response([], 200)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function cliente(string $nome = 'Academia Força'): Cliente
    {
        return Cliente::create(['nome' => $nome, 'ativo' => true, 'cidade' => 'Vitória']);
    }

    private function chamada(?Cliente $cliente = null, array $extra = []): Chamada
    {
        return Chamada::create($extra + [
            'codigo' => Chamada::novoCodigo(),
            'cliente_id' => ($cliente ?? $this->cliente())->id,
            'tipo' => 'atendimento',
            'criada_por_id' => User::factory()->create()->id,
            'iniciada_em' => now(),
        ]);
    }

    /** Lê o corpo do JWT e confere a assinatura com o segredo do LiveKit. */
    private function passe(string $jwt): array
    {
        [$cabeca, $corpo, $assinatura] = explode('.', $jwt);
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $this->assertSame($b64(hash_hmac('sha256', "{$cabeca}.{$corpo}", self::SEGREDO, true)), $assinatura, 'assinatura do passe');

        return json_decode(base64_decode(strtr($corpo, '-_', '+/')), true);
    }

    public function test_gerar_link_cria_a_chamada_e_mostra_o_link_com_o_whatsapp_do_cliente(): void
    {
        $cliente = $this->cliente();
        ClienteTelefone::create(['cliente_id' => $cliente->id, 'telefone' => '(27) 99876-5432', 'principal' => true]);
        $admin = User::factory()->create();

        $this->actingAs($admin)->post(route('alfaroom.chamadas.store'), ['cliente_id' => $cliente->id, 'tipo' => 'treinamento', 'abrir_acesso' => '1'])
            ->assertRedirect(route('alfaroom.chamadas'));

        $chamada = Chamada::sole();
        $this->assertMatchesRegularExpression('/^[a-z2-9]{4}-[a-z2-9]{3}-[a-z2-9]{3}$/', $chamada->codigo);
        $this->assertSame('treinamento', $chamada->tipo);
        $this->assertTrue($chamada->abrir_acesso);
        $this->assertSame($admin->id, $chamada->criada_por_id);

        $this->actingAs($admin)->get(route('alfaroom.chamadas'))
            ->assertOk()
            ->assertSee('Link pronto')
            ->assertSee(url('sala/'.$chamada->codigo))
            ->assertSee('https://wa.me/5527998765432?text=', false)
            ->assertSee('Em andamento');
    }

    public function test_o_cliente_abre_o_link_sem_login_e_entra_com_o_nome(): void
    {
        $chamada = $this->chamada();

        $this->get(route('alfaroom.convidado', $chamada->codigo))
            ->assertOk()
            ->assertSee('Chamada de suporte')
            ->assertSee('Seu nome')
            ->assertSee('livekit-client-2.24.1.umd.js');

        $resposta = $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria'])
            ->assertOk()
            ->assertJsonPath('url', 'wss://livekit.teste:7443');

        $passe = $this->passe($resposta->json('passe'));
        $this->assertSame('alfaroom-teste', $passe['iss']);
        $this->assertSame('Maria', $passe['name']);
        $this->assertSame('alfaroom-'.$chamada->codigo, $passe['video']['room']);
        $this->assertTrue($passe['video']['roomJoin']);
        $this->assertFalse($passe['video']['canPublishData']);
        $this->assertContains('screen_share', $passe['video']['canPublishSources']);
        $this->assertSame(['convidado' => true], json_decode($passe['metadata'], true));
        $this->assertSame(now()->addHours(Chamada::HORAS_ATE_FECHAR_SOZINHO)->timestamp, $passe['exp']);

        $entrada = ChamadaParticipante::sole();
        $this->assertSame('Maria', $entrada->nome);
        $this->assertNull($entrada->user_id);
    }

    public function test_o_cliente_precisa_dizer_o_nome(): void
    {
        $chamada = $this->chamada();

        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => ''])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Escreva seu nome para entrar.');
        $this->assertSame(0, ChamadaParticipante::count());
    }

    public function test_encerrar_tira_todos_da_sala_e_o_link_para_de_abrir(): void
    {
        $chamada = $this->chamada();
        $admin = User::factory()->create();

        $this->actingAs($admin)->post(route('alfaroom.chamadas.encerrar', $chamada))
            ->assertRedirect(route('alfaroom.chamadas'));

        $this->assertNotNull($chamada->fresh()->encerrada_em);
        $this->assertFalse($chamada->fresh()->fim_automatico);
        Http::assertSent(fn ($r) => $r->url() === 'https://livekit.teste:7443/twirp/livekit.RoomService/DeleteRoom'
            && $r['room'] === 'alfaroom-'.$chamada->codigo
            && ($this->passe(substr($r->header('Authorization')[0], 7))['video']['roomCreate'] ?? false) === true);

        auth()->logout();
        $this->get(route('alfaroom.convidado', $chamada->codigo))->assertOk()->assertSee('Esta chamada já terminou')->assertDontSee('Seu nome');
        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria'])->assertStatus(410);
        $this->assertSame(0, ChamadaParticipante::count());
    }

    public function test_link_inventado_nao_abre_nada(): void
    {
        $this->get(route('alfaroom.convidado', 'abcd-efg-hjk'))->assertOk()->assertSee('Link não encontrado');
        $this->postJson(route('alfaroom.convidado.entrada', 'abcd-efg-hjk'), ['nome' => 'X'])->assertStatus(410);
    }

    public function test_quem_atende_entra_com_o_proprio_nome_e_fica_registrado(): void
    {
        $chamada = $this->chamada();
        $admin = User::factory()->create(['name' => 'Rossini Santos']);

        $this->actingAs($admin)->get(route('alfaroom.chamadas.sala', $chamada))
            ->assertOk()
            ->assertSee('Academia Força · Atendimento')
            ->assertSee('Entrar na chamada')
            ->assertSee('Chamar mais alguém');

        $passe = $this->passe($this->actingAs($admin)->postJson(route('alfaroom.chamadas.entrada', $chamada))->assertOk()->json('passe'));
        $this->assertSame('u'.$admin->id, $passe['sub']);
        $this->assertSame('Rossini Santos', $passe['name']);
        $this->assertSame(['convidado' => false], json_decode($passe['metadata'], true));
        $this->assertSame($admin->id, ChamadaParticipante::sole()->user_id);
    }

    public function test_a_sala_mostra_o_acesso_remoto_do_cliente_e_com_um_computador_abre_junto(): void
    {
        $cliente = $this->cliente();
        $pc = ClienteComputador::create(['cliente_id' => $cliente->id, 'apelido' => 'Recepção', 'rustdesk_id' => '1897227645']);
        $chamada = $this->chamada($cliente, ['abrir_acesso' => true]);
        $admin = User::factory()->create();

        $this->actingAs($admin)->get(route('alfaroom.chamadas.sala', $chamada))
            ->assertSee('Acesso remoto deste cliente')
            ->assertSee('1 897 227 645')
            ->assertSee('Acessar a máquina')
            ->assertSee(str_replace('/', '\/', route('alfaroom.computadores.acessar', $pc)), false);

        // Da sala o Acessar vem por fetch: devolve o endereço do RustDesk em vez de recarregar a página.
        $this->actingAs($admin)->postJson(route('alfaroom.computadores.acessar', $pc))
            ->assertOk()
            ->assertJsonPath('url', 'rustdesk://connection/new/1897227645');
    }

    public function test_so_a_sala_libera_camera_microfone_e_o_servidor_da_chamada(): void
    {
        $chamada = $this->chamada();

        $sala = $this->get(route('alfaroom.convidado', $chamada->codigo));
        $this->assertStringContainsString('camera=(self), microphone=(self)', $sala->headers->get('Permissions-Policy'));
        $this->assertStringContainsString("connect-src 'self' wss://livekit.teste:7443 https://livekit.teste:7443", $sala->headers->get('Content-Security-Policy'));

        $outra = $this->actingAs(User::factory()->create())->get(route('alfaroom.chamadas'));
        $this->assertStringContainsString('camera=(), microphone=()', $outra->headers->get('Permissions-Policy'));
        $this->assertStringContainsString("connect-src 'self';", $outra->headers->get('Content-Security-Policy'));
    }

    public function test_sem_servidor_configurado_a_tela_avisa_e_ninguem_entra(): void
    {
        config(['alfaroom.livekit.url' => '']);
        $chamada = $this->chamada();

        $this->actingAs(User::factory()->create())->get(route('alfaroom.chamadas'))->assertSee('O servidor de chamada ainda não está configurado');
        $this->postJson(route('alfaroom.chamadas.entrada', $chamada))->assertStatus(503);
        auth()->logout();
        $this->get(route('alfaroom.convidado', $chamada->codigo))->assertDontSee('Seu nome');
        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria'])->assertStatus(503);
    }

    public function test_esquecida_aberta_fecha_sozinha_e_o_link_morre(): void
    {
        $velha = $this->chamada(null, ['iniciada_em' => now()->subHours(5)]);
        $nova = $this->chamada(null, ['iniciada_em' => now()->subHour()]);

        Artisan::call('alfaroom:fechar-acessos-esquecidos');

        $this->assertTrue($velha->fresh()->fim_automatico);
        $this->assertNotNull($velha->fresh()->encerrada_em);
        $this->assertNull($nova->fresh()->encerrada_em);
        $this->postJson(route('alfaroom.convidado.entrada', $velha->codigo), ['nome' => 'Maria'])->assertStatus(410);
        $this->actingAs(User::factory()->create())->get(route('alfaroom.chamadas'))->assertSee('Sem fim informado');
    }

    public function test_sem_a_permissao_e_de_revenda_nao_entram(): void
    {
        $chamada = $this->chamada();
        $membro = User::factory()->membro()->create();

        $this->actingAs($membro)->get(route('alfaroom.chamadas'))->assertForbidden();
        $this->actingAs($membro)->postJson(route('alfaroom.chamadas.entrada', $chamada))->assertForbidden();

        $revenda = Revenda::create(['nome' => 'Revenda X', 'ativo' => true]);
        $deRevenda = User::factory()->create(['revenda_id' => $revenda->id]);
        $this->actingAs($deRevenda)->get(route('alfaroom.chamadas'))->assertForbidden();
        $this->actingAs($deRevenda)->postJson(route('alfaroom.chamadas.entrada', $chamada))->assertForbidden();
        $this->assertSame(0, ChamadaParticipante::count());
    }

    public function test_o_menu_mostra_chamadas_no_alfaroom(): void
    {
        $this->actingAs(User::factory()->create())->get(route('alfaroom.chamadas'))
            ->assertSeeInOrder(['AlfaRoom', 'Acesso remoto', 'Chamadas']);
    }

    public function test_a_migracao_da_a_porta_ao_admin_e_a_quem_edita_o_suporte_e_so(): void
    {
        $migracao = require database_path('migrations/2026_12_10_150100_permissao_das_chamadas.php');
        $migracao->down();

        $perfil = fn (string $slug) => (int) (DB::table('perfis')->where('slug', $slug)->value('id')
            ?? DB::table('perfis')->insertGetId(['slug' => $slug, 'nome' => $slug, 'created_at' => now(), 'updated_at' => now()]));
        $admin = $perfil('admin');
        $atende = $perfil('suporte_whatsapp');
        $soLe = $perfil('so_le_suporte');
        $suporte = DB::table('permissoes')->where('recurso', 'suporte')->value('id');
        DB::table('perfil_permissao')->where('permissao_id', $suporte)->whereIn('perfil_id', [$atende, $soLe])->delete();
        DB::table('perfil_permissao')->insert([
            ['perfil_id' => $atende, 'permissao_id' => $suporte, 'ler' => true, 'incluir' => false, 'editar' => true, 'imprimir' => false, 'excluir' => false],
            ['perfil_id' => $soLe, 'permissao_id' => $suporte, 'ler' => true, 'incluir' => false, 'editar' => false, 'imprimir' => false, 'excluir' => false],
        ]);

        $migracao->up();
        $migracao->up();

        $tem = fn (int $p) => DB::table('perfil_permissao')
            ->join('permissoes', 'permissoes.id', '=', 'perfil_permissao.permissao_id')
            ->where('permissoes.recurso', 'chamadas')->where('perfil_id', $p)->value('incluir');

        $this->assertTrue((bool) $tem($admin));
        $this->assertTrue((bool) $tem($atende));
        $this->assertNull($tem($soLe));
        $this->assertSame(1, DB::table('permissoes')->where('recurso', 'chamadas')->count());
    }
}
