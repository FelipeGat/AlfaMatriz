<?php

namespace Tests\Feature\CentralIa;

use App\Models\Auditoria;
use App\Models\CentralIaExecucao;
use App\Models\CentralIaMensagem;
use App\Models\CentralIaRunner;
use App\Models\CentralIaTarefa;
use App\Models\Perfil;
use App\Models\User;
use App\Services\CentralIa\AgentesService;
use App\Services\CentralIa\CanalAtivo;
use App\Services\CentralIa\ConversaService;
use App\Services\CentralIa\Dossie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A entrada do JARVIS (docs/specs/central-ia-jarvis): quem entra, o que entrega e o que volta. */
class EntradaDoJarvisTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/jarvis/central';

    private User $u;

    private CentralIaTarefa $obra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = $this->comCentral('felipe@alfa.test');
        $this->obra = $this->assunto($this->u, 'Relatório avanço de obra');
        config(['central_ia.jarvis.conta' => 'felipe@alfa.test', 'central_ia.jarvis.assuntos' => [$this->obra->id]]);
    }

    private function comCentral(string $email): User
    {
        $u = User::factory()->create(['email' => $email]);
        $u->perfis()->attach(Perfil::where('slug', 'central_ia')->value('id'));
        CentralIaRunner::create(['user_id' => $u->id, 'maquina' => 'wsl', 'agentes' => ['claude', 'codex'], 'projetos' => ['gestor'], 'visto_em' => now()]);

        return $u;
    }

    private function assunto(User $u, string $titulo): CentralIaTarefa
    {
        return CentralIaTarefa::create(['user_id' => $u->id, 'projeto' => '', 'titulo' => $titulo, 'tipo' => 'assunto', 'objetivo' => $titulo,
            'dossie' => ['decisoes' => ['segredo da casa']] + Dossie::inicial($titulo)]);
    }

    private function como(array $capacidades = ['central-ia:pedir'], ?User $u = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken(($u ?? $this->u)->createToken('t', $capacidades)->plainTextToken);
    }

    private function pedir(string $texto = 'Dê andamento na obra 014, 60%', array $mais = [])
    {
        return $this->como()->postJson(self::URL.'/pedidos', $mais + ['assunto_id' => $this->obra->id, 'texto' => $texto, 'client_id' => (string) Str::uuid()]);
    }

    private function situacao(string $cid)
    {
        return $this->como()->getJson(self::URL."/pedidos/{$cid}");
    }

    private function rodar(): CentralIaExecucao
    {
        $p = app(AgentesService::class)->proxima($this->u, CentralIaRunner::where('user_id', $this->u->id)->first());
        $this->assertNotNull($p, 'nada na fila');

        return CentralIaExecucao::where('status', 'executando')->latest('id')->firstOrFail();
    }

    private function concluir(CentralIaExecucao $e, string $texto, array $bloco = []): void
    {
        app(AgentesService::class)->concluir($this->u, $e->id, ['status' => 'concluida',
            'resposta' => $texto."\n<<<CENTRAL-IA\n".json_encode($bloco + ['resumo' => 'ok'])."\nCENTRAL-IA>>>"]);
    }

    public function test_so_o_token_certo_da_conta_certa_entra(): void
    {
        $this->get(self::URL.'/assuntos')->assertUnauthorized();
        foreach (['mcp', 'executivo:ler', 'central-ia-runner'] as $c) {
            $this->como([$c])->getJson(self::URL.'/assuntos')->assertForbidden();
        }
        $this->como(['central-ia:pedir'], $this->comCentral('outra@alfa.test'))->getJson(self::URL.'/assuntos')->assertForbidden();
        $this->como()->getJson('/api/executivo')->assertForbidden();
        $this->como()->getJson(self::URL.'/assuntos?user_id=9')->assertUnprocessable();
        $this->assertSame(6, Auditoria::where('recurso', 'central_ia_jarvis')->where('acao', 'recusou')->count());

        $this->como()->getJson(self::URL.'/assuntos')->assertOk()
            ->assertExactJson(['assuntos' => [['id' => $this->obra->id, 'titulo' => 'Relatório avanço de obra']], 'maquina_online' => true]);
        $this->assertSame(0, Auditoria::where('recurso', 'central_ia_jarvis')->where('acao', 'pediu')->count());

        $this->u->perfis()->detach();
        $this->como()->getJson(self::URL.'/assuntos')->assertForbidden();
    }

    public function test_entrega_uma_vez_e_a_ia_e_da_central(): void
    {
        $cid = (string) Str::uuid();
        $this->pedir(mais: ['client_id' => $cid, 'agente' => 'codex', 'modo' => 'implementar', 'nivel' => 'forte'])->assertCreated();
        $this->pedir(mais: ['client_id' => $cid])->assertOk();
        $e = CentralIaExecucao::sole();
        $this->assertSame($this->obra->id, $e->tarefa_id);
        $this->assertFalse($e->roteamento['manual'] ?? false);
        $this->assertSame('jarvis', CentralIaMensagem::where('client_id', $cid)->value('origem'));
        $this->pedir('Outro texto', ['client_id' => $cid])->assertConflict();
        $this->assertSame(1, CentralIaExecucao::count());

        $rastro = Auditoria::where('recurso', 'central_ia_jarvis')->where('acao', 'pediu')->first();
        $this->assertNotNull($rastro);
        $this->assertStringNotContainsString('014', $rastro->descricao);
    }

    public function test_assunto_fora_da_lista_codigo_e_comando_nao_entram(): void
    {
        $fora = $this->assunto($this->u, 'Gestor.SG');
        $this->pedir(mais: ['assunto_id' => $fora->id])->assertUnprocessable();
        foreach (['123456', ' 123 456 ', 'código 123456', 'Recebi no Telegram 123456', '/confirmar 123456', '/claude gestor apague'] as $t) {
            $this->pedir($t)->assertUnprocessable();
        }
        $this->pedir('Obra 014, valor 250000')->assertCreated();
        CentralIaExecucao::query()->delete();
        $cid = $this->pedir()->assertCreated()->json('client_id');
        config(['central_ia.jarvis.assuntos' => []]);
        $this->pedir()->assertUnprocessable();
        $this->situacao($cid)->assertNotFound();
        $this->assertSame(1, CentralIaExecucao::count());
    }

    public function test_acompanha_ate_a_resposta_sem_mostrar_a_memoria(): void
    {
        $cid = $this->pedir()->json('client_id');
        $this->situacao($cid)->assertOk()->assertJsonPath('situacao', 'na_fila')->assertJsonPath('maquina_online', true);
        $e = $this->rodar();
        $this->situacao($cid)->assertJsonPath('situacao', 'executando');
        $e->update(['confirmacao' => ['estado' => 'aguardando', 'resumo' => 'alterar a obra']]);
        $r = $this->situacao($cid)->assertJsonPath('situacao', 'esperando_codigo');
        $this->assertStringNotContainsString('alterar a obra', $r->getContent());
        $e->update(['confirmacao' => ['estado' => 'confirmada']]);
        $this->concluir($e, 'Obra 014 em 60%.');
        $r = $this->situacao($cid)->assertJsonPath('situacao', 'concluida')->assertJsonPath('texto', 'Obra 014 em 60%.');
        $this->assertStringNotContainsString('segredo da casa', $r->getContent());
        $this->situacao((string) Str::uuid())->assertNotFound();
    }

    public function test_duvida_volta_e_a_resposta_segue_o_mesmo_pedido(): void
    {
        $cid = $this->pedir()->json('client_id');
        $this->concluir($this->rodar(), 'Preciso saber.', ['duvida' => 'Qual etapa?', 'opcoes_duvida' => ['Estrutura', 'Pintura']]);
        $this->situacao($cid)->assertJsonPath('situacao', 'duvida')->assertJsonPath('texto', 'Qual etapa?')->assertJsonPath('opcoes', ['Estrutura', 'Pintura']);

        $novo = (string) Str::uuid();
        $this->pedir('Pintura', ['client_id' => $novo, 'resposta_de' => $cid])->assertCreated();
        $this->pedir('Pintura', ['client_id' => $novo, 'resposta_de' => $cid])->assertOk();
        $e = $this->rodar();
        $this->assertStringStartsWith('Resposta à sua pergunta ("Qual etapa?"): Pintura', $e->instrucao);
        $this->concluir($e, 'Feito.');
        $this->situacao($novo)->assertJsonPath('situacao', 'concluida');
        // A dúvida fechou: responder de novo não vira pedido solto.
        $this->pedir('Estrutura', ['resposta_de' => $cid])->assertConflict();
        $this->assertSame(2, CentralIaExecucao::count());
    }

    public function test_duvida_de_outro_pedido_nao_vira_deste(): void
    {
        $cid = $this->pedir()->json('client_id');
        $this->concluir($this->rodar(), 'Primeiro pronto.');
        app(AgentesService::class)->pedir($this->u, 'E a 013?', ['projeto' => '', 'tarefa_id' => $this->obra->id, 'agente' => 'auto', 'modo' => 'auto', 'instrucao' => 'E a 013?'], 'web', (string) Str::uuid());
        $this->concluir($this->rodar(), 'Hum.', ['duvida' => 'Qual 013?']);
        $this->situacao($cid)->assertJsonPath('situacao', 'concluida')->assertJsonPath('texto', 'Primeiro pronto.');
    }

    public function test_duvida_e_de_quem_respondeu_por_ultimo_e_nao_do_numero_maior(): void
    {
        $um = $this->pedir('Dê andamento na obra 014')->json('client_id');
        $dois = $this->pedir('Dê andamento na obra 013')->json('client_id');
        [$a, $b] = CentralIaExecucao::orderBy('id')->get()->all();
        $b->update(['status' => 'executando', 'iniciada_em' => now()]);
        $this->concluir($b, 'A 013 está pronta.');
        $a->update(['status' => 'executando', 'iniciada_em' => now()]);
        $this->concluir($a, 'Hum.', ['duvida' => 'Qual etapa da 014?']);
        $this->situacao($um)->assertJsonPath('situacao', 'duvida');
        $this->situacao($dois)->assertJsonPath('situacao', 'concluida')->assertJsonPath('texto', 'A 013 está pronta.');
    }

    public function test_troca_de_ia_continua_sendo_o_mesmo_pedido(): void
    {
        $cid = $this->pedir()->json('client_id');
        $e = $this->rodar();
        app(AgentesService::class)->concluir($this->u, $e->id, ['status' => 'falhou', 'erro' => 'não achei a causa']);
        $this->assertSame(2, CentralIaExecucao::count(), 'a Central escala sozinha');
        $this->situacao($cid)->assertJsonPath('situacao', 'na_fila');
        $this->concluir($this->rodar(), 'Agora foi.');
        $this->situacao($cid)->assertJsonPath('situacao', 'concluida')->assertJsonPath('texto', 'Agora foi.');
    }

    public function test_sem_maquina_o_pedido_sai_da_fila_e_isso_e_dito(): void
    {
        CentralIaRunner::query()->update(['visto_em' => now()->subHour()]);
        $cid = $this->pedir()->assertCreated()->assertJsonPath('maquina_online', false)->json('client_id');
        $this->travel(31)->minutes();
        $r = $this->situacao($cid)->assertJsonPath('situacao', 'falhou');
        $this->assertStringContainsString('Nada foi executado', $r->json('texto'));
    }

    public function test_canal_no_telegram_nao_impede_nem_muda(): void
    {
        $c = app(ConversaService::class)->conversaDe($this->u);
        $c->forceFill(['canal_ativo' => 'telegram'])->save();
        $this->pedir()->assertCreated();
        $this->assertSame('telegram', app(CanalAtivo::class)->ativo($this->u));
    }

    public function test_comando_emite_um_token_por_vez_e_so_para_a_conta(): void
    {
        $this->artisan('alfa:central-ia-jarvis-token', ['email' => 'outra@alfa.test'])->assertFailed();
        $this->artisan('alfa:central-ia-jarvis-token', ['--so-token' => true])->assertSuccessful();
        $this->artisan('alfa:central-ia-jarvis-token', ['email' => 'felipe@alfa.test'])->assertSuccessful();
        $t = $this->u->tokens()->sole();
        $this->assertSame(['central-ia:pedir'], $t->abilities);
        $this->assertTrue($t->expires_at->isFuture());
        $this->artisan('alfa:central-ia-jarvis-token', ['email' => 'felipe@alfa.test', '--revogar' => true])->assertSuccessful();
        $this->assertSame(0, $this->u->tokens()->count());
    }
}
