<?php

namespace Tests\Feature\AlfaRoom;

use App\Models\Chamada;
use App\Models\ChamadaParticipante;
use App\Models\Cliente;
use App\Models\ClienteComputador;
use App\Models\ClienteTelefone;
use App\Models\Notificacao;
use App\Models\Revenda;
use App\Models\SuporteConversa;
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
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.convite']]], 200),
            '*' => Http::response([], 200),
        ]);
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
            'tipo' => 'suporte',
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

    public function test_criar_e_entrar_leva_direto_a_sala_com_o_link_e_o_whatsapp_do_cliente(): void
    {
        $cliente = $this->cliente();
        ClienteTelefone::create(['cliente_id' => $cliente->id, 'telefone' => '(27) 99876-5432', 'principal' => true]);
        $admin = User::factory()->create();

        $this->actingAs($admin)->post(route('alfaroom.chamadas.store'), ['cliente_id' => $cliente->id, 'tipo' => 'treinamento', 'abrir_acesso' => '1'])
            ->assertRedirect(route('alfaroom.chamadas.sala', ['chamada' => Chamada::sole(), 'entrar' => 1]));

        $chamada = Chamada::sole();
        $this->assertMatchesRegularExpression('/^[a-z2-9]{4}-[a-z2-9]{3}-[a-z2-9]{3}$/', $chamada->codigo);
        $this->assertSame('treinamento', $chamada->tipo);
        // O acesso remoto só anda com o suporte.
        $this->assertFalse($chamada->abrir_acesso);
        $this->assertSame($admin->id, $chamada->criada_por_id);

        $this->actingAs($admin)->get(route('alfaroom.chamadas.sala', ['chamada' => $chamada, 'entrar' => 1]))
            ->assertOk()
            ->assertSee('\\u0022entrarJa\\u0022:true', false)
            ->assertSee(url('sala/'.$chamada->codigo))
            ->assertSee('https://wa.me/5527998765432?text=', false)
            ->assertSee('Enviar pelo meu WhatsApp');

        $this->actingAs($admin)->get(route('alfaroom.chamadas'))
            ->assertOk()
            ->assertSee('Academia Força')
            ->assertSee('ninguém dentro agora')
            ->assertSee('Vazia');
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
        // O chat passa pela sala.
        $this->assertTrue($passe['video']['canPublishData']);
        $this->assertContains('screen_share', $passe['video']['canPublishSources']);
        $this->assertSame(['convidado' => true], json_decode($passe['metadata'], true));
        $this->assertSame(now()->addHours(Chamada::HORAS_ATE_FECHAR_SOZINHO)->timestamp, $passe['exp']);

        $entrada = ChamadaParticipante::sole();
        $this->assertSame('Maria', $entrada->nome);
        $this->assertNull($entrada->user_id);
        // A chave da presença vai ao navegador dele; aqui fica só o hash.
        $this->assertSame(40, strlen($resposta->json('chave')));
        $this->assertSame(hash('sha256', $resposta->json('chave')), $entrada->chave);
        $this->assertNotNull($entrada->visto_em);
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
            ->assertSee('Academia Força · Suporte')
            ->assertSee('Entrar na sala')
            ->assertSee('Convidar')
            ->assertSee('As mensagens somem quando a chamada acaba.');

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
            ->assertSee('Acessar a máquina')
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

    public function test_o_menu_mostra_salas_no_room(): void
    {
        $this->actingAs(User::factory()->create())->get(route('alfaroom.chamadas'))
            ->assertSeeInOrder(['Room', 'Salas', 'Acesso remoto']);
        $this->assertStringStartsWith(url('room/salas'), route('alfaroom.chamadas'));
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

    public function test_o_cliente_chega_sozinho_e_quem_criou_a_sala_e_avisado_no_sino_uma_vez(): void
    {
        $chamada = $this->chamada();

        $this->getJson(route('alfaroom.convidado.estado', $chamada->codigo))
            ->assertOk()->assertJson(['aberta' => true, 'equipe_dentro' => false, 'recado' => null]);

        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria Souza'])->assertOk();

        $aviso = Notificacao::sole();
        $this->assertSame($chamada->criada_por_id, $aviso->destinatario_id);
        $this->assertSame('room', $aviso->tipo);
        $this->assertTrue($aviso->sonora);
        $this->assertSame('Maria Souza entrou e está esperando', $aviso->titulo);
        $this->assertSame('Academia Força · Suporte', $aviso->meta);
        $this->assertStringContainsString('/room/salas/'.$chamada->codigo.'?entrar=1', $aviso->rota);

        // O segundo a chegar (ou o mesmo voltando) não toca de novo.
        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'João'])->assertOk();
        $this->assertSame(1, Notificacao::count());

        // A lista mostra a espera, com o "já vou" e o Entrar.
        $this->actingAs($chamada->criadaPor)->get(route('alfaroom.chamadas.agora'))
            ->assertOk()
            ->assertSee('esperando há 1 min')
            ->assertSee('ninguém da Alfa na sala')
            ->assertSee('Avisar que já vou');
    }

    public function test_quem_volta_por_outra_aba_conta_uma_vez_na_lista(): void
    {
        $chamada = $this->chamada();

        // A entrada velha fica viva até o sinal vencer (fechar o navegador nem sempre avisa).
        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria Souza'])->assertOk();
        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'maria souza '])->assertOk();

        $this->actingAs($chamada->criadaPor)->get(route('alfaroom.chamadas.agora'))
            ->assertOk()
            ->assertSee('Maria está esperando')
            ->assertDontSee('Maria e Maria');
    }

    public function test_com_alguem_da_alfa_na_sala_o_cliente_ve_e_ninguem_e_avisado(): void
    {
        $chamada = $this->chamada();
        $admin = User::factory()->create(['name' => 'Rossini Santos']);
        $this->actingAs($admin)->postJson(route('alfaroom.chamadas.entrada', $chamada))->assertOk();
        auth()->logout();

        $this->getJson(route('alfaroom.convidado.estado', $chamada->codigo))->assertJson(['equipe_dentro' => true]);
        $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria'])->assertOk();

        $this->assertSame(0, Notificacao::count());
        $this->actingAs($admin)->get(route('alfaroom.chamadas.agora'))
            ->assertSee('Ao vivo · 2')
            ->assertSee('Rossini e Maria')
            ->assertDontSee('Avisar que já vou');
    }

    public function test_a_presenca_vence_sem_sinal_e_sair_tira_da_sala_na_hora(): void
    {
        $chamada = $this->chamada();
        $chave = $this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria'])->json('chave');
        $this->assertSame(1, $chamada->presentes()->count());

        // Sem sinal por mais de 50 s, saiu.
        Carbon::setTestNow(now()->addSeconds(Chamada::SEGUNDOS_DE_PRESENCA + 5));
        $this->assertSame(0, $chamada->presentes()->count());

        // O sinal devolve a presença e o recado de quem atende.
        $this->postJson(route('alfaroom.convidado.presenca', $chamada->codigo), ['chave' => $chave])
            ->assertOk()->assertJson(['equipe_dentro' => false, 'recado' => null]);
        $this->assertSame(1, $chamada->presentes()->count());

        $this->actingAs($chamada->criadaPor)->post(route('alfaroom.chamadas.recado', $chamada))->assertRedirect();
        auth()->logout();
        $this->postJson(route('alfaroom.convidado.presenca', $chamada->codigo), ['chave' => $chave])
            ->assertJsonPath('recado', strtok($chamada->criadaPor->name, ' ').': “Já vou, um minuto.”');

        $this->postJson(route('alfaroom.convidado.presenca', $chamada->codigo), ['chave' => $chave, 'saindo' => true])->assertOk();
        $this->assertSame(0, $chamada->presentes()->count());
        // O sinal atrasado de quem já saiu não o põe de volta.
        $this->postJson(route('alfaroom.convidado.presenca', $chamada->codigo), ['chave' => $chave])->assertOk();
        $this->assertSame(0, $chamada->presentes()->count());

        // Chave inventada não mexe em ninguém.
        $this->postJson(route('alfaroom.convidado.presenca', $chamada->codigo), ['chave' => str_repeat('x', 40)])->assertNotFound();
    }

    public function test_o_sinal_de_quem_atende_so_vale_para_a_propria_entrada(): void
    {
        $chamada = $this->chamada();
        $admin = User::factory()->create();
        $chave = $this->actingAs($admin)->postJson(route('alfaroom.chamadas.entrada', $chamada))->json('chave');

        $this->actingAs(User::factory()->create())->postJson(route('alfaroom.chamadas.presenca', $chamada), ['chave' => $chave, 'saindo' => true])->assertNotFound();
        $this->assertSame(1, $chamada->presentes()->count());

        $this->actingAs($admin)->postJson(route('alfaroom.chamadas.presenca', $chamada), ['chave' => $chave, 'saindo' => true])->assertOk();
        $this->assertSame(0, $chamada->presentes()->count());
    }

    public function test_as_salas_da_equipe_nascem_no_primeiro_clique_e_nao_abrem_por_fora(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->get(route('alfaroom.chamadas'))
            ->assertOk()
            ->assertSeeInOrder(['Nova sala com cliente', 'Salas da equipe', 'Reunião', 'Áudio']);
        $this->assertSame(2, Chamada::whereNotNull('fixa')->count());

        $reuniao = Chamada::where('fixa', 'reuniao')->sole();
        $this->actingAs($admin)->get(route('alfaroom.chamadas.fixa', 'reuniao'))
            ->assertRedirect(route('alfaroom.chamadas.sala', ['chamada' => $reuniao, 'entrar' => 1]));
        $this->assertSame(2, Chamada::whereNotNull('fixa')->count());

        $this->actingAs($admin)->get(route('alfaroom.chamadas.sala', $reuniao))
            ->assertOk()
            ->assertSee('Sala da equipe')
            ->assertSee('\\u0022arranjo\\u0022:\\u0022grade\\u0022', false)
            ->assertDontSee('Encerrar para todos')
            ->assertDontSee('Convidar');

        // Não fecha por esquecimento nem por "Encerrar".
        Carbon::setTestNow(now()->addDay());
        Artisan::call('alfaroom:fechar-acessos-esquecidos');
        $this->actingAs($admin)->post(route('alfaroom.chamadas.encerrar', $reuniao))->assertRedirect(route('alfaroom.chamadas'));
        $this->assertNull($reuniao->fresh()->encerrada_em);

        // Sem link de fora.
        auth()->logout();
        $this->get(route('alfaroom.convidado', $reuniao->codigo))->assertSee('Link não encontrado');
        $this->postJson(route('alfaroom.convidado.entrada', $reuniao->codigo), ['nome' => 'Intruso'])->assertStatus(410);
    }

    public function test_a_sala_de_audio_so_libera_a_voz(): void
    {
        $chamada = $this->chamada(null, ['tipo' => 'audio']);

        $passe = $this->passe($this->postJson(route('alfaroom.convidado.entrada', $chamada->codigo), ['nome' => 'Maria'])->json('passe'));
        $this->assertSame(['microphone'], $passe['video']['canPublishSources']);

        $this->get(route('alfaroom.convidado', $chamada->codigo))->assertSee('Chamada de áudio')->assertSee('\\u0022video\\u0022:false', false);
    }

    public function test_no_treinamento_o_cliente_entra_de_microfone_fechado(): void
    {
        $chamada = $this->chamada(null, ['tipo' => 'treinamento']);

        $this->get(route('alfaroom.convidado', $chamada->codigo))
            ->assertSee('Treinamento')
            ->assertSee('\\u0022mic\\u0022:false', false)
            ->assertSee('\\u0022arranjo\\u0022:\\u0022palco\\u0022', false);
    }

    public function test_o_convite_sai_pelo_whatsapp_do_suporte_quando_o_cliente_escreveu_nas_ultimas_24_h(): void
    {
        config([
            'services.whatsapp_suporte' => ['phone_number_id' => '111222', 'token' => 't', 'app_secret' => 's', 'verify_token' => 'v', 'graph_version' => 'v20.0'],
            'services.suporte_gestor.url' => null,
        ]);
        $cliente = $this->cliente();
        $conversa = SuporteConversa::create(['telefone' => '5527998765432', 'cliente_id' => $cliente->id, 'ultima_entrada_em' => now()->subHours(2)]);
        $chamada = $this->chamada($cliente);
        $admin = User::factory()->create();

        $this->actingAs($admin)->get(route('alfaroom.chamadas.sala', $chamada))->assertSee('Enviar pelo WhatsApp do suporte');

        $this->actingAs($admin)->postJson(route('alfaroom.chamadas.whatsapp', $chamada))
            ->assertOk()->assertJsonPath('message', 'Convite enviado pelo WhatsApp do suporte.');

        $mensagem = $conversa->mensagens()->sole();
        $this->assertStringContainsString($chamada->link(), $mensagem->texto);
        $this->assertSame($admin->id, $mensagem->autor_id);
        $this->assertSame('humano', $conversa->fresh()->situacao);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com') && $r['to'] === '5527998765432');

        // Passadas 24 h da última mensagem do cliente, o WhatsApp oficial não deixa: a tela oferece o próprio.
        $conversa->update(['ultima_entrada_em' => now()->subHours(25)]);
        $this->actingAs($admin)->get(route('alfaroom.chamadas.sala', $chamada))
            ->assertDontSee('Enviar pelo WhatsApp do suporte')
            ->assertSee('nas últimas 24 h');
        $this->actingAs($admin)->postJson(route('alfaroom.chamadas.whatsapp', $chamada))->assertStatus(422);
        $this->assertSame(1, $conversa->mensagens()->count());
    }

    public function test_a_migracao_da_segunda_rodada_troca_atendimento_por_suporte_e_volta(): void
    {
        $chamada = $this->chamada();
        DB::table('chamadas')->where('id', $chamada->id)->update(['tipo' => 'atendimento']);
        $migracao = require database_path('migrations/2026_12_11_090000_salas_do_room.php');

        DB::table('chamadas')->where('id', $chamada->id)->update(['tipo' => 'atendimento']);
        // A coluna já existe (RefreshDatabase rodou tudo): só a troca de dados é conferida aqui.
        DB::table('chamadas')->where('tipo', 'atendimento')->update(['tipo' => 'suporte']);
        $this->assertSame('suporte', $chamada->fresh()->tipo);

        $migracao->down();
        $this->assertSame('atendimento', $chamada->fresh()->tipo);
        $migracao->up();
        $this->assertSame('suporte', $chamada->fresh()->tipo);
        $this->assertSame('Room — salas de voz, vídeo e tela, com clientes e da equipe', DB::table('permissoes')->where('recurso', 'chamadas')->value('descricao'));
    }
}
