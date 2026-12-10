<?php

namespace Tests\Feature\AlfaRoom;

use App\Models\AcessoRemoto;
use App\Models\Cliente;
use App\Models\ClienteComputador;
use App\Models\Revenda;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * AlfaRoom, acesso remoto (decisão do dono, 10/12/2026): o número do RustDesk
 * por computador do cliente, o "Acessar" que registra e abre o RustDesk, e o
 * registro de quem acessou, qual cliente e quando.
 */
class AcessoRemotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 14:00:00'));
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

    private function computador(?Cliente $cliente = null, string $apelido = 'Recepção', string $numero = '418220913'): ClienteComputador
    {
        return ClienteComputador::create(['cliente_id' => ($cliente ?? $this->cliente())->id, 'apelido' => $apelido, 'rustdesk_id' => $numero]);
    }

    public function test_cadastra_varios_computadores_por_cliente_e_guarda_so_os_digitos(): void
    {
        $cliente = $this->cliente();
        $admin = User::factory()->create();

        $this->actingAs($admin)->post(route('alfaroom.computadores.store'), ['cliente_id' => $cliente->id, 'apelido' => 'Recepção', 'rustdesk_id' => '418 220 913'])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('alfaroom.computadores.store'), ['cliente_id' => $cliente->id, 'apelido' => 'Caixa 2', 'rustdesk_id' => '902-117-455'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['902117455', '418220913'], $cliente->computadores()->pluck('rustdesk_id')->all());
        $this->assertSame($admin->id, ClienteComputador::first()->criado_por_id);
    }

    public function test_o_numero_agrupa_de_tras_para_a_frente_como_o_rustdesk(): void
    {
        $this->assertSame('1 897 227 645', AcessoRemoto::legivel('1897227645'));
        $this->assertSame('418 220 913', AcessoRemoto::legivel('418220913'));
        $this->assertSame('12 345 678', AcessoRemoto::legivel('12345678'));
    }

    public function test_o_mesmo_numero_nao_entra_duas_vezes_nem_com_espacos(): void
    {
        $this->computador();

        $this->actingAs(User::factory()->create())
            ->post(route('alfaroom.computadores.store'), ['cliente_id' => $this->cliente('Outra')->id, 'apelido' => 'PC', 'rustdesk_id' => '418 220 913'])
            ->assertSessionHasErrors(['rustdesk_id' => 'Este número do RustDesk já está cadastrado em outro computador.']);

        $this->assertSame(1, ClienteComputador::count());
    }

    public function test_acessar_registra_quem_qual_cliente_e_quando_e_manda_abrir_o_rustdesk(): void
    {
        $pc = $this->computador();
        $quem = User::factory()->create(['name' => 'Alexandre']);

        $this->actingAs($quem)->from(route('alfaroom.acesso-remoto'))
            ->post(route('alfaroom.computadores.acessar', $pc))
            ->assertRedirect(route('alfaroom.acesso-remoto'))
            ->assertSessionHas('abrir_rustdesk', 'rustdesk://connection/new/418220913');

        $acesso = AcessoRemoto::sole();
        $this->assertSame([$quem->id, $pc->cliente_id, '418220913', 'Recepção'], [$acesso->user_id, $acesso->cliente_id, $acesso->rustdesk_id, $acesso->apelido]);
        $this->assertTrue($acesso->iniciado_em->eq(now()));
        $this->assertTrue($acesso->estaAberto());

        // A volta abre o RustDesk e mostra o acesso aberto, com quem.
        $this->actingAs($quem)->get(route('alfaroom.acesso-remoto'))
            ->assertOk()
            ->assertSee('rustdesk:\/\/connection\/new\/418220913', false)
            // Só depois do carregamento: no meio dele, o pedido corta a página.
            ->assertSee("window.addEventListener('load'", false)
            ->assertSeeInOrder(['Registro de acessos', 'Academia Força', 'Em andamento', 'Alexandre', 'desde 14:00', 'Encerrar']);
    }

    public function test_encerrar_fecha_o_acesso_e_a_tela_mostra_o_intervalo(): void
    {
        $pc = $this->computador();
        $quem = User::factory()->create();
        $acesso = AcessoRemoto::iniciar($pc, $quem);

        Carbon::setTestNow(now()->addMinutes(17));
        $this->actingAs($quem)->post(route('alfaroom.acessos.encerrar', $acesso))->assertRedirect();

        $this->assertFalse($acesso->fresh()->estaAberto());
        $this->actingAs($quem)->get(route('alfaroom.acesso-remoto'))
            ->assertSee('Encerrado')->assertSee('14:00 – 14:17')->assertDontSee('">Encerrar</button>', false);
    }

    public function test_esquecido_aberto_fecha_sozinho_sem_inventar_duracao(): void
    {
        $pc = $this->computador();
        $antigo = AcessoRemoto::iniciar($pc, User::factory()->create());
        Carbon::setTestNow(now()->addHours(AcessoRemoto::HORAS_ATE_FECHAR_SOZINHO)->addMinute());
        $recente = AcessoRemoto::iniciar($pc, User::factory()->create());

        $this->artisan('alfaroom:fechar-acessos-esquecidos')->assertSuccessful();

        $this->assertTrue($antigo->fresh()->fim_automatico);
        $this->assertFalse($antigo->fresh()->estaAberto());
        $this->assertTrue($recente->fresh()->estaAberto(), 'o acesso de agora continua aberto');

        $this->actingAs(User::factory()->create())->get(route('alfaroom.acesso-remoto'))->assertSee('Sem fim informado');
    }

    public function test_remover_o_computador_nao_apaga_o_historico(): void
    {
        $pc = $this->computador();
        AcessoRemoto::iniciar($pc, User::factory()->create());

        $this->actingAs(User::factory()->create())->delete(route('alfaroom.computadores.destroy', $pc))->assertRedirect();

        $this->assertSame(0, ClienteComputador::count());
        $acesso = AcessoRemoto::sole();
        $this->assertNull($acesso->cliente_computador_id);
        $this->assertSame(['418220913', 'Recepção'], [$acesso->rustdesk_id, $acesso->apelido]);
    }

    public function test_a_busca_acha_por_cliente_e_por_numero_com_espacos(): void
    {
        $this->computador($this->cliente('Academia Força'), 'Recepção', '418220913');
        $this->computador($this->cliente('Clínica Vida'), 'Consultório', '561093278');
        $u = User::factory()->create();

        // Pelo número, e não pelo nome: o nome de todo cliente aparece também
        // na lista do cadastro, ao lado; o número só na tabela.
        $this->actingAs($u)->get(route('alfaroom.acesso-remoto', ['q' => 'clínica']))->assertSee('561 093 278')->assertDontSee('418 220 913');
        $this->actingAs($u)->get(route('alfaroom.acesso-remoto', ['q' => '418 220']))->assertSee('418 220 913')->assertDontSee('561 093 278');
    }

    public function test_a_ficha_do_cliente_mostra_os_computadores_e_o_botao_acessar(): void
    {
        $pc = $this->computador();

        $this->actingAs(User::factory()->create())->get(route('clientes.edit', $pc->cliente))
            ->assertOk()
            ->assertSee('Acesso remoto (RustDesk)')
            ->assertSee('418 220 913')
            ->assertSee(route('alfaroom.computadores.acessar', $pc))
            // Corrigir e remover moram na ficha; a tela do Acesso remoto tem só o Acessar.
            ->assertSee('Remover Recepção?')
            ->assertSee('aria-label="Editar Recepção"', false);

        $this->actingAs(User::factory()->create())->get(route('alfaroom.acesso-remoto'))
            ->assertSee(route('alfaroom.computadores.acessar', $pc))
            ->assertDontSee('Remover Recepção?')
            ->assertDontSee('aria-label="Editar Recepção"', false);
    }

    public function test_sem_a_permissao_nao_ve_a_tela_nem_registra_acesso(): void
    {
        $pc = $this->computador();
        $membro = User::factory()->membro()->create();

        $this->actingAs($membro)->get(route('alfaroom.acesso-remoto'))->assertForbidden();
        $this->actingAs($membro)->post(route('alfaroom.computadores.acessar', $pc))->assertForbidden();
        $this->assertSame(0, AcessoRemoto::count());
    }

    public function test_usuario_de_revenda_nao_entra_nem_com_perfil_de_administrador(): void
    {
        $pc = $this->computador();
        $revenda = Revenda::create(['nome' => 'Revenda X', 'ativo' => true]);
        $usuario = User::factory()->create(['revenda_id' => $revenda->id]);

        $this->actingAs($usuario)->get(route('alfaroom.acesso-remoto'))->assertForbidden();
        $this->actingAs($usuario)->post(route('alfaroom.computadores.acessar', $pc))->assertForbidden();
    }

    public function test_o_menu_mostra_o_alfaroom_para_quem_tem_a_permissao(): void
    {
        $this->actingAs(User::factory()->create())->get(route('alfaroom.acesso-remoto'))
            ->assertSeeInOrder(['AlfaRoom', 'Acesso remoto']);
    }

    public function test_a_migracao_da_a_porta_ao_admin_e_a_quem_edita_o_suporte_e_so(): void
    {
        $migracao = require database_path('migrations/2026_12_10_120100_permissao_do_acesso_remoto.php');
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

        $tem = fn (int $p) => DB::table('perfil_permissao')
            ->join('permissoes', 'permissoes.id', '=', 'perfil_permissao.permissao_id')
            ->where('permissoes.recurso', 'acesso_remoto')->where('perfil_id', $p)->value('editar');

        $this->assertTrue((bool) $tem($admin));
        $this->assertTrue((bool) $tem($atende));
        $this->assertNull($tem($soLe), 'quem só lê as conversas não ganha a porta do computador do cliente');
    }
}
