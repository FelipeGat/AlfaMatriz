<?php

namespace Tests\Feature\Suporte;

use App\Models\CentralIaRunner;
use App\Models\Cliente;
use App\Models\ClienteTelefone;
use App\Models\Sistema;
use App\Models\SuporteAvaliacao;
use App\Models\SuporteConversa;
use App\Models\SuporteMensagem;
use App\Models\SuportePedido;
use App\Models\SuporteTutorialEnvio;
use App\Models\User;
use App\Services\Suporte\AcessoInterno;
use App\Services\Suporte\CanalWhatsApp;
use App\Services\Suporte\Conhecimento;
use App\Services\Suporte\Contexto;
use App\Services\Suporte\TutoriaisDoPedro;
use Database\Seeders\PerfilPermissaoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Pedido;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * O registro e o envio dos vídeos tutoriais do Pedro (docs/specs/pedro-tutoriais-em-video, FASE 1), com o
 * Gestor falso. Dados fictícios: "Academia Exemplo", "Joana", telefones 55279999000xx.
 */
class PedroTutoriaisTest extends TestCase
{
    use RefreshDatabase;

    private User $felipe;

    private Cliente $academia;

    /** @var list<array{acao: string, dados: array, multipart: bool}> */
    private array $aoGestor = [];

    /** A resposta do Gestor falso ao enviar-video: [status, corpo]. */
    private array $respostaDoVideo = [200, ['wamid' => 'wamid.VIDEO1', 'mensagem_id' => 9]];

    /** A resposta do Gestor falso ao enviar (texto), quando o teste quer uma recusa: [status, corpo]. */
    private ?array $respostaDoTexto = null;

    private const OFERECIDOS = [
        ['sistema' => 'AlfaGym', 'codigo' => 'GYM-004', 'titulo' => 'Cadastrar um novo aluno', 'status' => 'rascunho'],
        ['sistema' => 'AlfaGym', 'codigo' => 'GYM-M01', 'titulo' => 'Entrar no app', 'status' => 'aprovado'],
        ['sistema' => 'AlfaGym', 'codigo' => 'GYM-M13', 'titulo' => 'Recurso novo do app', 'status' => 'aguardando_versao_do_app'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00', 'America/Sao_Paulo'));
        config(['services.whatsapp_suporte' => ['phone_number_id' => '1179318548601637', 'token' => null, 'app_secret' => 'segredo-app', 'verify_token' => 'v', 'graph_version' => 'v20.0'],
            'services.suporte_gestor' => ['url' => 'https://gestor.teste', 'token' => 'segredo-integracao'],
            'services.suporte_pedro.conta' => 'felipe@teste.local', 'services.suporte_pedro.responsaveis' => ['rossini@teste.local']]);
        Http::fake(function (Pedido $r) {
            if (preg_match('#/conversas/\d+/([\w-]+)$#', $r->url(), $m)) {
                $this->aoGestor[] = ['acao' => $m[1], 'dados' => $r->data(), 'multipart' => $r->isMultipart(), 'pedido' => $r];

                return match (true) {
                    $m[1] === 'enviar-video' => Http::response($this->respostaDoVideo[1], $this->respostaDoVideo[0]),
                    $m[1] === 'enviar' && $this->respostaDoTexto !== null => Http::response($this->respostaDoTexto[1], $this->respostaDoTexto[0]),
                    default => Http::response(['wamid' => 'wamid.T'.count($this->aoGestor), 'mensagem_id' => 1]),
                };
            }

            return Http::response([], 404);
        });
        (new PerfilPermissaoSeeder)->run();
        $this->felipe = User::factory()->create(['email' => 'felipe@teste.local']);
        User::factory()->create(['name' => 'Rossini', 'email' => 'rossini@teste.local']);
        CentralIaRunner::create(['user_id' => $this->felipe->id, 'maquina' => 'wsl', 'agentes' => ['claude'], 'projetos' => [], 'visto_em' => now()]);

        $this->academia = Cliente::create(['nome' => 'Academia Exemplo', 'ativo' => true]);
        ClienteTelefone::create(['cliente_id' => $this->academia->id, 'telefone' => '(27) 99999-0001', 'principal' => true]);
        $this->academia->sistemas()->attach(Sistema::factory()->create(['nome' => 'AlfaGym', 'slug' => 'alfagym', 'natureza' => 'produto'])->id, ['ativo' => true]);
        $this->academia->sistemas()->attach(Sistema::factory()->create(['nome' => 'AlfaJornada', 'slug' => 'alfajornada', 'natureza' => 'produto'])->id, ['ativo' => false]);
    }

    /** A conversa da Joana, do número do cadastro da academia, já identificada e no 4042-4157 pelo Gestor. */
    private function conversa(array $outros = []): SuporteConversa
    {
        return SuporteConversa::create($outros + ['telefone' => '5527999990001', 'cliente_id' => $this->academia->id, 'solicitante_nome' => 'Joana',
            'gestor_conversa_id' => 55, 'gestor_setor' => 'aguardando_menu', 'ultima_entrada_em' => now()]);
    }

    private function servico(): TutoriaisDoPedro
    {
        return app(TutoriaisDoPedro::class);
    }

    private function envio(SuporteConversa $c, array $outros = []): SuporteTutorialEnvio
    {
        return SuporteTutorialEnvio::create($outros + ['conversa_id' => $c->id, 'sistema' => 'AlfaGym', 'codigo' => 'GYM-004', 'titulo' => 'Cadastrar um novo aluno',
            'status_no_catalogo' => 'rascunho', 'situacao' => 'reservado', 'maquina' => 'wsl', 'reservado_em' => now()]);
    }

    private function runner(?User $u = null): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u ?? $this->felipe, ['central-ia-runner']);
    }

    private function video(int $kb = 900): UploadedFile
    {
        return UploadedFile::fake()->create('tutorial-whatsapp.mp4', $kb, 'video/mp4');
    }

    private function chamadas(string $acao): array
    {
        return array_values(array_filter($this->aoGestor, fn ($p) => $p['acao'] === $acao));
    }

    /** @return list<string> */
    private function arquivosEmStorage(): array
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(storage_path(), \FilesystemIterator::SKIP_DOTS));
        $lista = [];
        foreach ($it as $f) {
            if ($f->isFile() && ! str_contains($f->getPathname(), DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR)) {
                $lista[] = $f->getPathname();
            }
        }
        sort($lista);

        return $lista;
    }

    public function test_migracao_sobe_e_desce_sem_tocar_outra_tabela(): void
    {
        $tabelas = fn () => collect(Schema::getTables())->pluck('name')->sort()->values()->all();
        $antes = $tabelas();
        $this->assertContains('suporte_tutorial_envios', $antes);
        $migracao = require database_path('migrations/2026_12_26_100000_suporte_tutorial_envios.php');

        $migracao->down();
        $this->assertSame(array_values(array_diff($antes, ['suporte_tutorial_envios'])), $tabelas());

        $migracao->up();
        $this->assertSame($antes, $tabelas());
        $this->assertTrue(Schema::hasColumns('suporte_tutorial_envios', ['conversa_id', 'pedido_id', 'abertura_id', 'sistema', 'codigo', 'titulo', 'status_no_catalogo',
            'a_pedido', 'situacao', 'motivo', 'maquina', 'reservado_em', 'enviado_em', 'mensagem_id', 'desfecho', 'desfecho_em']));
    }

    public function test_so_quem_disse_quem_e_recebe_e_os_sistemas_so_do_cadastro(): void
    {
        $c = $this->conversa();
        $this->assertSame(['sistemas' => ['AlfaGym'], 'consulta' => '', 'contexto' => 'cliente'], $this->servico()->paraOPedido($c), 'o AlfaJornada inativo fica de fora');

        // Quem só disse o nome: sem o que o cliente tem.
        $pelo = $this->conversa(['telefone' => '5527999990002']);
        $this->assertNull($this->servico()->paraOPedido($pelo)['sistemas']);
        $this->assertSame('cliente', $this->servico()->paraOPedido($pelo)['contexto']);

        // Ainda sem identificação (FR-003): nada.
        $this->assertNull($this->servico()->paraOPedido($this->conversa(['telefone' => '5527999990003', 'solicitante_nome' => null])));

        // Cadastro sem sistema ativo: o cadastro não diz, vale o que a pessoa disser.
        $this->academia->sistemas()->updateExistingPivot($this->academia->sistemas()->where('nome', 'AlfaGym')->value('sistemas.id'), ['ativo' => false]);
        $this->assertNull($this->servico()->paraOPedido($c->fresh())['sistemas']);

        // A casa pede o vídeo conversando (FR-019).
        app(Conhecimento::class)->gravarAjuste(AcessoInterno::AJUSTE, '+55 27 99999-0009 | Joana | suporte');
        $casa = SuporteConversa::create(['telefone' => '5527999990009', 'ultima_entrada_em' => now()]);
        $this->assertSame(['sistemas' => null, 'consulta' => '', 'contexto' => 'casa'], $this->servico()->paraOPedido($casa));
    }

    public function test_consulta_e_o_atendimento_de_agora_com_o_audio_transcrito_e_o_mais_recente_primeiro(): void
    {
        $c = $this->conversa();
        $c->mensagens()->create(['direcao' => 'entrada', 'tipo' => 'text', 'texto' => 'a catraca travou ontem', 'enviada_em' => now()->subDay()]);
        SuporteAvaliacao::create(['conversa_id' => $c->id]);
        $this->travel(1)->minutes();
        $c->mensagens()->create(['direcao' => 'entrada', 'tipo' => 'text', 'texto' => 'bom dia', 'enviada_em' => now()]);
        $c->mensagens()->create(['direcao' => 'pedro', 'tipo' => 'text', 'texto' => 'Bom dia, Joana.', 'enviada_em' => now()]);
        $c->mensagens()->create(['direcao' => 'entrada', 'tipo' => 'audio', 'texto' => '[áudio]', 'transcricao' => 'como eu cadastro um aluno novo', 'enviada_em' => now()]);

        $this->assertSame("como eu cadastro um aluno novo\nbom dia", $this->servico()->paraOPedido($c)['consulta']);

        $c->mensagens()->create(['direcao' => 'entrada', 'tipo' => 'text', 'texto' => str_repeat('a', 2500), 'enviada_em' => now()]);
        $this->assertSame(TutoriaisDoPedro::CONSULTA_MAXIMA, mb_strlen($this->servico()->paraOPedido($c)['consulta']));
    }

    public function test_so_vira_envio_a_escolha_que_estava_na_lista_numa_resposta_que_saiu(): void
    {
        $c = $this->conversa();
        $m = $c->mensagens()->create(['direcao' => 'entrada', 'tipo' => 'text', 'texto' => 'como cadastro um aluno novo?', 'enviada_em' => now()]);
        $p = SuportePedido::create(['conversa_id' => $c->id, 'ate_mensagem_id' => $m->id, 'situacao' => 'concluido']);
        $aceitar = fn (array $bloco, bool $saiu = true, ?SuporteConversa $conversa = null) => $this->servico()->aceitar($conversa ?? $c, $p, $bloco + ['acao' => 'responder'], self::OFERECIDOS, $saiu);

        $this->assertNull($aceitar(['tutorial' => 'GYM-101']), 'código fora da lista oferecida (FR-016)');
        $this->assertNull($aceitar(['tutorial' => 'gym-004']), 'código fora do formato');
        $this->assertNull($aceitar(['tutorial' => 'GYM-M13']), 'aguardando versão do app nunca (FR-006)');
        $this->assertNull($aceitar(['tutorial' => 'GYM-004', 'acao' => 'transferir']), 'passar a uma pessoa não manda vídeo');
        $this->assertNull($aceitar(['tutorial' => 'GYM-004'], false), 'sem o texto, sem o vídeo (FR-005)');
        $this->assertNull($aceitar(['tutorial' => 'GYM-004'], true, $this->conversa(['telefone' => '5527999990003', 'solicitante_nome' => null])), 'não identificado (FR-003)');
        $this->assertSame(0, SuporteTutorialEnvio::count());

        $e = $this->servico()->aceitar($c, $p, ['tutorial' => 'GYM-004', 'acao' => 'abrir_atendimento'], self::OFERECIDOS, true, null);
        $this->assertSame(['pendente', 'AlfaGym', 'GYM-004', 'Cadastrar um novo aluno', 'rascunho', false, $p->id],
            [$e->situacao, $e->sistema, $e->codigo, $e->titulo, $e->status_no_catalogo, $e->a_pedido, $e->pedido_id]);
        // O código do app do aluno tem letra (GYM-M01).
        $this->assertNotNull($aceitar(['tutorial' => 'GYM-M01']));
    }

    public function test_a_casa_pede_o_video_conversando_e_sem_chamado(): void
    {
        app(Conhecimento::class)->gravarAjuste(AcessoInterno::AJUSTE, '+55 27 99999-0009 | Joana | suporte');
        $casa = SuporteConversa::create(['telefone' => '5527999990009', 'ultima_entrada_em' => now()]);

        $this->assertNull($this->servico()->aceitar($casa, null, ['tutorial' => 'GYM-004', 'acao' => 'abrir_atendimento'], self::OFERECIDOS, true));
        $this->assertNotNull($this->servico()->aceitar($casa, null, ['tutorial' => 'GYM-004', 'acao' => 'responder'], self::OFERECIDOS, true));
    }

    public function test_o_mesmo_video_nao_sai_de_novo_no_atendimento_a_nao_ser_a_pedido(): void
    {
        $c = $this->conversa();
        $bloco = ['tutorial' => 'GYM-004', 'acao' => 'responder'];
        $primeiro = $this->servico()->aceitar($c, null, $bloco, self::OFERECIDOS, true);
        $this->assertNotNull($primeiro);

        $this->assertNull($this->servico()->aceitar($c, null, $bloco + ['reenviar_video' => true], self::OFERECIDOS, true), 'o primeiro ainda está a caminho');
        $primeiro->update(['situacao' => 'enviado', 'enviado_em' => now()]);
        $this->assertNull($this->servico()->aceitar($c, null, $bloco, self::OFERECIDOS, true), 'FR-009');

        $deNovo = $this->servico()->aceitar($c, null, $bloco + ['reenviar_video' => true], self::OFERECIDOS, true);
        $this->assertTrue($deNovo->a_pedido, 'o cliente pediu de novo (edge case)');

        // Falha também não volta sozinha: o Pedro não tenta de novo sem o cliente pedir.
        $deNovo->update(['situacao' => 'falhou']);
        $this->assertNull($this->servico()->aceitar($c, null, $bloco, self::OFERECIDOS, true));

        // Atendimento novo (depois do encerramento): o vídeo pode sair de novo.
        $this->travel(1)->minutes();
        SuporteAvaliacao::create(['conversa_id' => $c->id]);
        $this->travel(1)->minutes();
        $this->assertNotNull($this->servico()->aceitar($c, null, $bloco, self::OFERECIDOS, true));
    }

    public function test_linha_do_chamado_diz_o_tutorial_indicado(): void
    {
        $this->assertSame('Tutorial indicado: GYM-004 — Cadastrar um novo aluno (passo a passo e vídeo pelo WhatsApp).',
            TutoriaisDoPedro::linhaDoChamado('GYM-004', 'Cadastrar um novo aluno'));
    }

    public function test_desfecho_vai_no_ultimo_enviado_e_sem_retorno_e_calculado(): void
    {
        $c = $this->conversa();
        $antigo = $this->envio($c, ['situacao' => 'enviado', 'enviado_em' => now()->subMinutes(10), 'desfecho' => 'nao_resolveu']);
        $falhou = $this->envio($c, ['situacao' => 'falhou']);
        $ultimo = $this->envio($c, ['situacao' => 'enviado', 'enviado_em' => now()->subMinutes(2)]);

        $this->assertNull($this->servico()->desfecho($c, 'talvez'));
        $this->assertSame('aguardando', TutoriaisDoPedro::desfechoDe($ultimo));
        $this->assertSame($ultimo->id, $this->servico()->desfecho($c, 'resolveu')->id);
        $this->assertSame(['resolveu', 'nao_resolveu'], [$ultimo->fresh()->desfecho, $antigo->fresh()->desfecho]);
        $this->assertNull($this->servico()->desfecho($c, 'resolveu'), 'nenhum enviado sem desfecho');
        $this->assertNull(TutoriaisDoPedro::desfechoDe($falhou), 'o que não saiu não tem desfecho');

        // Enviado, sem resposta sobre o vídeo, e o atendimento encerrou: sem retorno (FR-012).
        $semResposta = $this->envio($c, ['situacao' => 'enviado', 'enviado_em' => now()]);
        $this->travel(5)->minutes();
        SuporteAvaliacao::create(['conversa_id' => $c->id]);
        $this->assertSame('sem_retorno', TutoriaisDoPedro::desfechoDe($semResposta));
        $this->assertSame('resolveu', TutoriaisDoPedro::desfechoDe($ultimo->fresh()));
    }

    public function test_maquina_reserva_ate_tres_pendentes(): void
    {
        $c = $this->conversa();
        foreach (range(1, 4) as $n) {
            $this->envio($c, ['situacao' => 'pendente', 'maquina' => null, 'reservado_em' => null, 'codigo' => 'GYM-00'.$n]);
        }
        $this->envio($c, ['codigo' => 'GYM-009']);

        $this->runner();
        $r = $this->postJson(route('suporte.runner.tutoriais'), ['maquina' => 'wsl'])->assertOk()->json('envios');
        $this->assertSame(['GYM-001', 'GYM-002', 'GYM-003'], array_column($r, 'codigo'));
        $this->assertSame(['id', 'sistema', 'codigo', 'titulo', 'casa'], array_keys($r[0]));
        $this->assertFalse($r[0]['casa']);
        $this->assertSame(['reservado', 'wsl'], [SuporteTutorialEnvio::find($r[0]['id'])->situacao, SuporteTutorialEnvio::find($r[0]['id'])->maquina]);
        $this->assertSame('pendente', SuporteTutorialEnvio::where('codigo', 'GYM-004')->value('situacao'));
    }

    public function test_rotas_so_para_a_conta_do_pedro_e_a_maquina_dela(): void
    {
        $e = $this->envio($this->conversa());
        $outra = User::factory()->create(['email' => 'outra@teste.local']);
        CentralIaRunner::create(['user_id' => $outra->id, 'maquina' => 'mac', 'agentes' => ['claude'], 'projetos' => [], 'visto_em' => now()]);

        $this->runner($outra);
        $this->postJson(route('suporte.runner.tutoriais'), ['maquina' => 'mac'])->assertForbidden();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'mac', 'arquivo' => $this->video()], ['Accept' => 'application/json'])->assertForbidden();

        $this->runner();
        $this->postJson(route('suporte.runner.tutoriais'), ['maquina' => 'mac'])->assertNotFound();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'mac', 'arquivo' => $this->video()], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame([], $this->aoGestor);
        $this->assertSame('reservado', $e->fresh()->situacao);
    }

    public function test_video_passa_ao_gestor_sem_ficar_guardado_e_vira_mensagem_na_conversa(): void
    {
        $c = $this->conversa();
        $e = $this->envio($c);
        $antes = $this->arquivosEmStorage();

        $this->runner();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])
            ->assertOk()->assertExactJson(['ok' => true, 'situacao' => 'enviado']);

        $video = $this->chamadas('enviar-video');
        $this->assertCount(1, $video);
        $this->assertTrue($video[0]['multipart']);
        $this->assertTrue($video[0]['pedido']->hasFile('video', null, 'tutorial.mp4'));
        $campos = collect($video[0]['dados'])->filter(fn ($p) => ! isset($p['filename']))->mapWithKeys(fn ($p) => [$p['name'] => $p['contents']])->all();
        $this->assertSame(['legenda' => 'Vídeo: Cadastrar um novo aluno', 'autor' => 'Pedro (assistente)', 'chave' => 'tut-'.$e->id], $campos, 'os nomes do contrato');
        $this->assertSame('Bearer segredo-integracao', $video[0]['pedido']->header('Authorization')[0]);
        $this->assertStringEndsWith('/api/integracao/matriz/whatsapp/conversas/55/enviar-video', $video[0]['pedido']->url());

        $e->refresh();
        $m = SuporteMensagem::find($e->mensagem_id);
        $this->assertSame(['enviado', null], [$e->situacao, $e->motivo]);
        $this->assertNotNull($e->enviado_em);
        $this->assertSame(['pedro', 'tutorial', '[vídeo do tutorial GYM-004] Cadastrar um novo aluno', 'wamid.VIDEO1', 'enviada'], [$m->direcao, $m->tipo, $m->texto, $m->wamid, $m->status]);
        $this->assertSame([], $this->chamadas('enviar'), 'sucesso não manda frase');
        $this->assertSame($antes, $this->arquivosEmStorage(), 'o vídeo não fica no Matriz (FR-017)');

        // O mesmo resultado de novo (a máquina caiu e repetiu): 404, e nada sai outra vez (FR-015).
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])->assertNotFound();
        $this->assertCount(1, $this->chamadas('enviar-video'));
    }

    public function test_recusa_da_meta_vira_falha_com_motivo_e_frase_curta_ao_cliente(): void
    {
        $e = $this->envio($this->conversa());
        $this->respostaDoVideo = [502, ['motivo' => 'meta_recusou']];

        $this->runner();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])
            ->assertOk()->assertExactJson(['ok' => false, 'situacao' => 'falhou']);

        $this->assertSame(['falhou', 'O WhatsApp recusou a mensagem.', null], [$e->fresh()->situacao, $e->fresh()->motivo, $e->fresh()->mensagem_id]);
        $frase = $this->chamadas('enviar');
        $this->assertCount(1, $frase);
        $this->assertSame(TutoriaisDoPedro::NAO_ENVIADO, $frase[0]['dados']['texto']);
        $this->assertStringNotContainsString(' te ', ' '.TutoriaisDoPedro::NAO_ENVIADO.' ', 'no jeito do Pedro (Contexto::HUMANO)');
    }

    public function test_janela_fechada_no_gestor_nao_tenta_a_frase(): void
    {
        $e = $this->envio($this->conversa());
        $this->respostaDoVideo = [409, ['motivo' => 'janela_fechada']];

        $this->runner();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('falhou', $e->fresh()->situacao);
        $this->assertSame(CanalWhatsApp::motivoDoGestor('janela_fechada'), $e->fresh()->motivo);
        $this->assertSame([], $this->chamadas('enviar'));
        $this->assertSame(0, SuporteMensagem::count(), 'nenhuma mensagem falha na conversa');
    }

    public function test_janela_fechada_aqui_nem_chama_o_gestor(): void
    {
        $e = $this->envio($this->conversa(['ultima_entrada_em' => now()->subHours(25)]));

        $this->runner();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(['falhou', CanalWhatsApp::motivoDoGestor('janela_fechada')], [$e->fresh()->situacao, $e->fresh()->motivo]);
        $this->assertSame([], $this->aoGestor);
    }

    public function test_menu_do_gestor_tira_a_conversa_do_pedro_sem_frase(): void
    {
        $c = $this->conversa();
        $e = $this->envio($c);
        $this->respostaDoVideo = [409, ['motivo' => 'tempo_limite_passou']];

        $this->runner();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(['falhou', 'gestor'], [$e->fresh()->situacao, $c->fresh()->situacao]);
        $this->assertSame([], $this->chamadas('enviar'));
    }

    public function test_sem_o_gestor_nao_envia(): void
    {
        config(['services.suporte_gestor' => ['url' => null, 'token' => null]]);
        $e = $this->envio($this->conversa());

        $this->runner();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])
            ->assertOk()->assertExactJson(['ok' => false, 'situacao' => 'nao_enviado']);

        $this->assertSame(['nao_enviado', 'sem o Gestor'], [$e->fresh()->situacao, $e->fresh()->motivo]);
        $this->assertSame([], $this->aoGestor);
    }

    public function test_maquina_diz_que_nao_mandou_e_o_cliente_ouve_a_frase(): void
    {
        $e = $this->envio($this->conversa());

        $this->runner();
        $this->postJson(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'nao_enviado' => 'fora de uso no catálogo'])
            ->assertOk()->assertExactJson(['ok' => false, 'situacao' => 'nao_enviado']);

        $this->assertSame(['nao_enviado', 'fora de uso no catálogo'], [$e->fresh()->situacao, $e->fresh()->motivo]);
        $this->assertSame([], $this->chamadas('enviar-video'));
        $this->assertSame([TutoriaisDoPedro::NAO_ENVIADO], array_column(array_column($this->chamadas('enviar'), 'dados'), 'texto'));
    }

    public function test_conversa_que_ja_esta_com_uma_pessoa_nao_recebe_o_video(): void
    {
        $e = $this->envio($this->conversa(['situacao' => 'humano', 'humano_ate' => now()->addHours(2)]));

        $this->runner();
        $this->post(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'arquivo' => $this->video()], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('nao_enviado', $e->fresh()->situacao);
        $this->assertSame([], $this->aoGestor, 'nem o vídeo nem a frase');
    }

    public function test_resultado_invalido_ou_de_envio_ja_tratado(): void
    {
        $c = $this->conversa();
        $e = $this->envio($c);
        $this->runner();
        $resultado = fn (int $id, array $campos) => $this->post(route('suporte.runner.tutorial-feito', $id), ['maquina' => 'wsl'] + $campos, ['Accept' => 'application/json']);

        $resultado($e->id, [])->assertUnprocessable()->assertJsonValidationErrors(['arquivo', 'nao_enviado']);
        $resultado($e->id, ['arquivo' => $this->video(TutoriaisDoPedro::ARQUIVO_MAXIMO_KB + 1)])->assertUnprocessable()->assertJsonValidationErrors('arquivo');
        $resultado($e->id, ['arquivo' => UploadedFile::fake()->create('nota.txt', 10, 'text/plain')])->assertUnprocessable()->assertJsonValidationErrors('arquivo');
        $resultado($e->id, ['arquivo' => $this->video(), 'nao_enviado' => 'arquivo ausente'])->assertUnprocessable();
        $resultado($e->id, ['nao_enviado' => str_repeat('x', 256)])->assertUnprocessable();
        $this->assertSame('reservado', $e->fresh()->situacao);

        foreach (['pendente', 'enviado', 'falhou', 'nao_enviado'] as $situacao) {
            $outro = $this->envio($c, ['situacao' => $situacao]);
            $resultado($outro->id, ['arquivo' => $this->video()])->assertNotFound();
        }
        $resultado(999999, ['arquivo' => $this->video()])->assertNotFound();
        $this->assertSame([], $this->aoGestor);
    }

    public function test_prazos_de_quem_nao_pegou_e_de_quem_pegou_e_sumiu(): void
    {
        $c = $this->conversa();
        $semMaquina = $this->envio($c, ['situacao' => 'pendente', 'maquina' => null, 'reservado_em' => null]);
        $this->travel(3)->minutes();
        $noPrazo = $this->envio($c, ['situacao' => 'pendente', 'maquina' => null, 'reservado_em' => null, 'codigo' => 'GYM-015']);
        $sumiu = $this->envio($c, ['reservado_em' => now()->subMinutes(11), 'codigo' => 'GYM-021']);
        $reservadoAgora = $this->envio($c, ['reservado_em' => now()->subMinutes(5), 'codigo' => 'GYM-101']);
        $c->update(['ultima_entrada_em' => now()]);

        $this->assertSame(2, $this->servico()->vencidos(app(CanalWhatsApp::class)));

        $this->assertSame(['nao_enviado', TutoriaisDoPedro::SEM_MAQUINA], [$semMaquina->fresh()->situacao, $semMaquina->fresh()->motivo]);
        $this->assertSame(['falhou', TutoriaisDoPedro::SEM_RETORNO], [$sumiu->fresh()->situacao, $sumiu->fresh()->motivo]);
        $this->assertSame(['pendente', 'reservado'], [$noPrazo->fresh()->situacao, $reservadoAgora->fresh()->situacao]);
        // Só quem nenhuma máquina pegou ouve a frase: o que sumiu pode ter saído (Decision 5).
        $this->assertSame([TutoriaisDoPedro::NAO_ENVIADO], array_column(array_column($this->chamadas('enviar'), 'dados'), 'texto'));
        $this->assertSame(0, $this->servico()->vencidos(app(CanalWhatsApp::class)), 'uma vez só');
    }

    public function test_o_comando_do_pedro_vence_os_envios(): void
    {
        $e = $this->envio($this->conversa(), ['situacao' => 'pendente', 'maquina' => null, 'reservado_em' => null]);
        $this->travel(3)->minutes();

        $this->artisan('suporte:pedro')->assertSuccessful();

        $this->assertSame('nao_enviado', $e->fresh()->situacao);
    }
    // ── A equipe pede o vídeo (FR-023, Felipe em 26/12/2026) ──────────────────

    /** A conversa da Joana, da lista de acesso interno, no 4042-4157 pelo Gestor. */
    private function daCasa(array $outros = []): SuporteConversa
    {
        app(Conhecimento::class)->gravarAjuste(AcessoInterno::AJUSTE, '+55 27 99999-0009 | Joana | suporte');

        return SuporteConversa::create($outros + ['telefone' => '5527999990009', 'gestor_conversa_id' => 77, 'gestor_setor' => 'aguardando_menu', 'ultima_entrada_em' => now()]);
    }

    public function test_migracao_da_marca_da_casa_sobe_e_desce(): void
    {
        $migracao = require database_path('migrations/2026_12_26_120000_envio_de_tutorial_da_casa.php');
        $this->assertTrue(Schema::hasColumn('suporte_tutorial_envios', 'da_casa'));
        $migracao->down();
        $this->assertFalse(Schema::hasColumn('suporte_tutorial_envios', 'da_casa'));
        $this->assertTrue(Schema::hasColumns('suporte_tutorial_envios', ['a_pedido', 'situacao']), 'o resto da tabela fica');
        $migracao->up();
        $this->assertFalse(SuporteTutorialEnvio::create(['conversa_id' => $this->conversa()->id, 'sistema' => 'AlfaGym', 'codigo' => 'GYM-004', 'titulo' => 'x',
            'status_no_catalogo' => 'rascunho'])->fresh()->da_casa, 'o que já existe é do cliente');
    }

    public function test_a_equipe_recebe_tambem_o_que_espera_o_app_e_pode_pedir_de_novo(): void
    {
        $casa = $this->daCasa();
        $bloco = ['tutorial' => 'GYM-M13', 'acao' => 'responder'];
        $e = $this->servico()->aceitar($casa, null, $bloco, self::OFERECIDOS, true);
        $this->assertSame(['aguardando_versao_do_app', true, true], [$e->status_no_catalogo, $e->da_casa, $e->a_pedido], 'todo envio da equipe é a pedido');

        $this->assertNull($this->servico()->aceitar($casa, null, $bloco, self::OFERECIDOS, true), 'com o primeiro a caminho, não sai outro');
        $e->update(['situacao' => 'enviado', 'enviado_em' => now()]);
        $this->assertNotNull($this->servico()->aceitar($casa, null, $bloco, self::OFERECIDOS, true), 'pediu de novo, sai de novo');

        // O cliente continua sem o que espera o app (FR-006), e o envio dele não é da casa.
        $c = $this->conversa();
        $this->assertNull($this->servico()->aceitar($c, null, $bloco, self::OFERECIDOS, true));
        $doCliente = $this->servico()->aceitar($c, null, ['tutorial' => 'GYM-004', 'acao' => 'responder'], self::OFERECIDOS, true);
        $this->assertSame([false, false], [$doCliente->da_casa, $doCliente->a_pedido]);
    }

    public function test_a_escolha_da_equipe_le_so_as_ultimas_mensagens(): void
    {
        $casa = $this->daCasa();
        foreach (['abre um chamado de catraca', 'cadastro de aluno', 'mensalidade', 'treino', 'recibo', 'me manda o vídeo do recibo'] as $texto) {
            $casa->mensagens()->create(['direcao' => 'entrada', 'tipo' => 'text', 'texto' => $texto, 'enviada_em' => now()]);
        }

        $this->assertSame("me manda o vídeo do recibo\nrecibo\ntreino\nmensalidade", $this->servico()->paraOPedido($casa)['consulta'],
            'a conversa da equipe quase nunca se encerra: o pedido de antes puxaria outro tutorial');
    }

    public function test_a_equipe_pede_o_video_e_ele_sai_depois_do_texto(): void
    {
        $casa = $this->daCasa();
        $m = $casa->mensagens()->create(['wamid' => 'wamid.E1', 'direcao' => 'entrada', 'tipo' => 'text', 'texto' => 'me manda o vídeo da tela nova de treinos, o GYM-M13', 'enviada_em' => now()]);
        SuportePedido::create(['conversa_id' => $casa->id, 'ate_mensagem_id' => $m->id, 'situacao' => 'pendente']);

        $this->runner();
        $job = $this->postJson(route('suporte.runner.proxima'), ['maquina' => 'wsl'])->assertOk()->json();
        $this->assertSame(['sistemas' => null, 'consulta' => 'me manda o vídeo da tela nova de treinos, o GYM-M13', 'contexto' => 'casa'], $job['tutoriais']);
        $this->assertStringContainsString("\n\n".Contexto::TUTORIAIS."\n\n", $job['prompt'], 'a máquina põe a seção aqui');
        $this->assertStringContainsString('VÍDEOS TUTORIAIS (quando ele pedir o vídeo', $job['prompt']);
        $this->assertStringContainsString('"tutorial": "o código do tutorial de TUTORIAIS EM VÍDEO', $job['prompt']);
        $this->assertStringContainsString('mandar o vídeo tutorial de um sistema', $job['prompt'], 'está no que ele faz pela equipe');

        $bloco = '<<<PEDRO {"resposta": "Joana, o GYM-M13 ainda aguarda a versão do app. Passo a passo: 1. Abra o app. 2. Toque em Treinos. O vídeo vai em seguida.",'
            .' "acao": "responder", "resumo": "pediu o vídeo do GYM-M13", "tutorial": "gym-m13"} PEDRO>>>';
        $this->postJson(route('suporte.runner.resposta', $job['id']), ['maquina' => 'wsl', 'texto' => $bloco, 'tutoriais' => self::OFERECIDOS])
            ->assertOk()->assertExactJson(['ok' => true, 'tutorial' => true]);

        $e = SuporteTutorialEnvio::sole();
        $this->assertSame(['GYM-M13', 'aguardando_versao_do_app', true, 'pendente', $job['id'], null], [$e->codigo, $e->status_no_catalogo, $e->da_casa, $e->situacao, $e->pedido_id, $e->abertura_id]);
        $this->assertCount(1, $this->chamadas('enviar'), 'o texto já saiu, e o vídeo vem depois');
        $this->assertSame(0, \App\Models\SuporteGestorAbertura::count(), 'sem chamado');
        $this->postJson(route('suporte.runner.tutoriais'), ['maquina' => 'wsl'])->assertOk()->assertJsonPath('envios.0.casa', true)->assertJsonPath('envios.0.codigo', 'GYM-M13');
    }

    public function test_sem_a_lista_oferecida_ou_com_o_texto_recusado_nao_nasce_envio(): void
    {
        $casa = $this->daCasa();
        $bloco = '<<<PEDRO {"resposta": "Segue o passo a passo. O vídeo vai em seguida.", "acao": "responder", "resumo": "vídeo", "tutorial": "GYM-004"} PEDRO>>>';
        $pedido = function () use ($casa) {
            $m = $casa->mensagens()->create(['wamid' => 'wamid.'.uniqid(), 'direcao' => 'entrada', 'tipo' => 'text', 'texto' => 'o vídeo do GYM-004', 'enviada_em' => now()]);

            return SuportePedido::create(['conversa_id' => $casa->id, 'ate_mensagem_id' => $m->id, 'situacao' => 'reservado', 'maquina' => 'wsl', 'reservado_em' => now()]);
        };

        $this->runner();
        // A máquina antiga (sem a pasta) não manda a lista: a IA não inventa tutorial (FR-016).
        $this->postJson(route('suporte.runner.resposta', $pedido()->id), ['maquina' => 'wsl', 'texto' => $bloco])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(0, SuporteTutorialEnvio::count());

        // O texto não saiu (o Gestor recusou): o vídeo também não sai.
        $this->respostaDoTexto = [409, ['motivo' => 'janela_fechada']];
        $this->postJson(route('suporte.runner.resposta', $pedido()->id), ['maquina' => 'wsl', 'texto' => $bloco, 'tutoriais' => self::OFERECIDOS])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(0, SuporteTutorialEnvio::count());
    }

    public function test_o_pedido_do_cliente_ainda_nao_leva_tutoriais(): void
    {
        $c = $this->conversa();
        $m = $c->mensagens()->create(['wamid' => 'wamid.C1', 'direcao' => 'entrada', 'tipo' => 'text', 'texto' => 'como cadastro um aluno novo?', 'enviada_em' => now()]);
        SuportePedido::create(['conversa_id' => $c->id, 'ate_mensagem_id' => $m->id, 'situacao' => 'pendente']);

        $this->runner();
        $job = $this->postJson(route('suporte.runner.proxima'), ['maquina' => 'wsl'])->assertOk()->json();
        $this->assertArrayNotHasKey('tutoriais', $job, 'o cliente ganha os dele junto das regras de cliente (FASE 4)');
        $this->assertStringNotContainsString(Contexto::TUTORIAIS, $job['prompt']);
        $this->assertStringNotContainsString('VÍDEOS TUTORIAIS', $job['prompt']);
    }

    public function test_a_lista_oferecida_passa_pelo_contrato(): void
    {
        $this->runner();
        $resposta = fn (array $tutoriais) => $this->postJson(route('suporte.runner.resposta', 999), ['maquina' => 'wsl', 'texto' => 'x', 'tutoriais' => $tutoriais]);

        $resposta(array_fill(0, 6, self::OFERECIDOS[0]))->assertUnprocessable()->assertJsonValidationErrors('tutoriais');
        $resposta([['codigo' => 'gym 4'] + self::OFERECIDOS[0]])->assertUnprocessable()->assertJsonValidationErrors('tutoriais.0.codigo');
        $resposta([['status' => 'arquivado'] + self::OFERECIDOS[0]])->assertUnprocessable()->assertJsonValidationErrors('tutoriais.0.status');
        $resposta([['titulo' => str_repeat('t', 161)] + self::OFERECIDOS[0]])->assertUnprocessable()->assertJsonValidationErrors('tutoriais.0.titulo');
    }

    public function test_a_equipe_ouve_o_codigo_e_o_motivo_quando_o_video_nao_sai(): void
    {
        $casa = $this->daCasa();
        $e = $this->envio($casa, ['da_casa' => true, 'a_pedido' => true, 'codigo' => 'GYM-M13', 'titulo' => 'Recurso novo do app', 'status_no_catalogo' => 'aguardando_versao_do_app']);

        $this->runner();
        $this->postJson(route('suporte.runner.tutorial-feito', $e->id), ['maquina' => 'wsl', 'nao_enviado' => 'arquivo ausente'])->assertOk()->assertExactJson(['ok' => false, 'situacao' => 'nao_enviado']);

        $this->assertSame(['Não consegui enviar o vídeo do GYM-M13 agora (arquivo ausente). Ele está na pasta VIDEOS TUTORIAIS do OneDrive, em AlfaGym.'],
            array_column(array_column($this->chamadas('enviar'), 'dados'), 'texto'));

        // Pendente que nenhuma máquina pegou: o motivo vem do prazo.
        $outro = $this->envio($casa, ['da_casa' => true, 'situacao' => 'pendente', 'maquina' => null, 'reservado_em' => null]);
        $outro->forceFill(['created_at' => now()->subHour()])->save();
        $this->servico()->vencidos(app(CanalWhatsApp::class));
        $this->assertStringContainsString('do GYM-004 agora ('.TutoriaisDoPedro::SEM_MAQUINA.')', (string) array_column(array_column($this->chamadas('enviar'), 'dados'), 'texto')[1]);
    }

    public function test_o_codigo_do_tutorial_e_lido_do_bloco_e_o_video_aparece_no_historico(): void
    {
        $ler = fn (string $json) => Contexto::ler('<<<PEDRO '.$json.' PEDRO>>>');
        $this->assertSame(['GYM-M13', false], array_values(array_intersect_key($ler('{"resposta": "ok", "acao": "responder", "tutorial": " gym-m13 "}'), array_flip(['tutorial', 'reenviar_video']))));
        $this->assertNull($ler('{"resposta": "ok", "acao": "responder", "tutorial": "GYM 4"}')['tutorial']);
        $this->assertNull($ler('{"resposta": "ok", "acao": "responder", "tutorial": null}')['tutorial']);
        $this->assertNull($ler('{"resposta": "ok", "acao": "responder"}')['tutorial']);
        $this->assertTrue($ler('{"resposta": "ok", "acao": "responder", "tutorial": "GYM-004", "reenviar_video": true}')['reenviar_video']);

        // O Pedro sabe que o vídeo já foi: a conversa o mostra com o código e o título (FR-013).
        $casa = $this->daCasa();
        $casa->mensagens()->create(['direcao' => 'entrada', 'tipo' => 'text', 'texto' => 'manda o GYM-004', 'enviada_em' => now()]);
        $casa->mensagens()->create(['direcao' => 'pedro', 'tipo' => 'tutorial', 'texto' => '[vídeo do tutorial GYM-004] Cadastrar um novo aluno', 'status' => 'enviada', 'enviada_em' => now()]);
        $this->assertStringContainsString("CLIENTE: manda o GYM-004\nPEDRO: [vídeo do tutorial GYM-004] Cadastrar um novo aluno", app(Contexto::class)->prompt($casa->fresh()));
    }
}
