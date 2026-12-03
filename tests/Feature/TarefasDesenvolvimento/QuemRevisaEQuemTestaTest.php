<?php

namespace Tests\Feature\TarefasDesenvolvimento;

use App\Models\Notificacao;
use App\Models\Tarefa;
use App\Models\User;
use App\Services\FluxoTarefaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quem revisa e quem testa é escolhido por tarefa, no movimento (US-087).
 *
 * O processo tem três atores — dev, revisor, testador — e os papéis rodam. O
 * quadro só conhecia dois lados, e o interlocutor ficava preso: apontado o
 * revisor, a pergunta do staging continuava indo para ele. Agora quem move
 * para um portão de exame pode apontar quem fica com a bola, e cada portão
 * recomeça a conversa.
 */
class QuemRevisaEQuemTestaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Uma tarefa de desenvolvimento em Em andamento, do próprio admin que a
     * move — o caso da pergunta original: "e se EU fizer e outro revisar?".
     *
     * @return array{0: Tarefa, 1: User}
     */
    private function minhaTarefaEmAndamento(): array
    {
        $dono = User::factory()->create(['name' => 'Rossini Alves']);

        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $dono->id,
            'responsavel_id' => $dono->id,
            'status' => 'em_desenvolvimento',
        ]);

        return [$tarefa, $dono];
    }

    /**
     * @spec:AC-315 O painel do movimento oferece a escolha nas entradas dos
     * portões de exame — "Quem revisa?" / "Quem testa?" —, o menu anuncia
     * "apontar quem" nesses destinos, e o seletor envia o apontado.
     */
    public function test_o_quadro_oferece_o_seletor_nas_entradas_dos_portoes(): void
    {
        [, $dono] = $this->minhaTarefaEmAndamento();

        $resposta = $this->actingAs($dono)->get(route('tarefas.index'));

        $resposta->assertSee('Quem revisa?');
        $resposta->assertSee('Quem testa?');
        $resposta->assertSee('apontar quem');
        $resposta->assertSee('name="interlocutor_id"', false);
        $resposta->assertSee('— sem apontar —');

        // O ARRASTO também abre o painel (Q-038, revisada no primeiro dia de
        // uso): os dois portões de exame estão na lista que faz o solto abrir
        // painel em vez de mover direto. Sem isto, arrastar para a revisão
        // passava reto — e se lia como feature que não existe.
        $resposta->assertSee('"em_revisao","em_staging"', false);
    }

    /**
     * @spec:AC-316 Quem é apontado ao mover para um portão vira o outro lado da
     * tarefa e recebe o aviso no sino — a bola chega com o nome de quem a segura.
     */
    public function test_apontado_vira_interlocutor_e_recebe_aviso(): void
    {
        [$tarefa, $dono] = $this->minhaTarefaEmAndamento();
        $revisor = User::factory()->create(['name' => 'Felipe Torres']);

        $this->actingAs($dono)->post(route('tarefas.mover', $tarefa), [
            'status' => 'em_revisao',
            // A entrega (#210) que a ida para a revisão cobra.
            'o_que_foi_feito' => 'Ajustei a tela.',
            'como_testar' => 'Abrir a tela no staging.',
            'de_status' => 'em_desenvolvimento',
            'interlocutor_id' => $revisor->id,
        ]);

        $tarefa->refresh();

        $this->assertSame('em_revisao', $tarefa->status);
        $this->assertSame($revisor->id, $tarefa->interlocutor_id);

        $aviso = Notificacao::where('tipo', 'apontamento')->first();

        $this->assertNotNull($aviso, 'O apontado precisa saber que a bola chegou nele.');
        $this->assertSame($revisor->id, $aviso->destinatario_id);
        $this->assertSame($tarefa->id, $aviso->tarefa_id);

        // E o CARD mostra a bola: apontar sem rastro no quadro se lê como
        // apontamento que não gravou.
        $quadro = $this->actingAs($dono)->get(route('tarefas.index'));

        $quadro->assertSee('Revisão com');
        $quadro->assertSee('Felipe Torres');
    }

    /**
     * @spec:AC-317 A pergunta seguinte do responsável já aponta para quem foi
     * apontado — inclusive quando o apontado MUDA de um portão para o outro.
     */
    public function test_pergunta_do_responsavel_vai_para_o_apontado_da_passagem_atual(): void
    {
        [$tarefa, $dono] = $this->minhaTarefaEmAndamento();
        $revisor = User::factory()->create(['name' => 'Felipe Torres']);
        $testador = User::factory()->membro()->create(['name' => 'Alexandre Souza']);

        // Revisão com o Felipe; staging apontando o Alexandre.
        $this->actingAs($dono)->post(route('tarefas.mover', $tarefa), [
            'status' => 'em_revisao', 'interlocutor_id' => $revisor->id,
            'o_que_foi_feito' => 'Ajustei a tela.', 'como_testar' => 'Abrir a tela no staging.',
        ]);
        $this->actingAs($dono)->post(route('tarefas.mover', $tarefa->fresh()), [
            'status' => 'em_staging', 'interlocutor_id' => $testador->id,
        ]);

        $this->actingAs($dono);
        (new FluxoTarefaService)->perguntar($tarefa->fresh(), $dono, 'Staging no ar — pode validar?');

        // A bola foi para o testador desta passagem, não para o revisor de ontem.
        $this->assertSame($testador->id, $tarefa->fresh()->pergunta_para_id);
    }

    /**
     * @spec:AC-318 Entrar num portão sem apontar recomeça a conversa: o
     * interlocutor anterior é esquecido, as rodadas zeram, e a pergunta volta a
     * oferecer a escolha do destinatário.
     */
    public function test_entrar_no_portao_sem_apontar_recomeca_a_conversa(): void
    {
        [$tarefa, $dono] = $this->minhaTarefaEmAndamento();
        $revisor = User::factory()->create(['name' => 'Felipe Torres']);

        $this->actingAs($dono)->post(route('tarefas.mover', $tarefa), [
            'status' => 'em_revisao', 'interlocutor_id' => $revisor->id,
            'o_que_foi_feito' => 'Ajustei a tela.', 'como_testar' => 'Abrir a tela no staging.',
        ]);

        // Uma conversa que andou: rodadas acumuladas na revisão.
        $tarefa->fresh()->forceFill(['rodadas' => 2])->save();

        $this->actingAs($dono)->post(route('tarefas.mover', $tarefa->fresh()), [
            'status' => 'em_staging', 'de_status' => 'em_revisao',
        ]);

        $tarefa->refresh();

        $this->assertSame('em_staging', $tarefa->status);
        $this->assertNull($tarefa->interlocutor_id);
        $this->assertSame(0, $tarefa->rodadas);

        // Sem outro lado, a tela volta a perguntar a quem passar a vez.
        $this->assertNull($tarefa->outroLadoDe($dono));
    }

    /**
     * @spec:AC-320 A tarja do teste diz DE QUEM se espera o teste quando há um
     * testador apontado — e mantém o texto genérico quando não há.
     */
    public function test_a_tarja_do_teste_nomeia_o_testador_apontado(): void
    {
        [$tarefa, $dono] = $this->minhaTarefaEmAndamento();
        $testador = User::factory()->membro()->create(['name' => 'Alexandre Souza']);

        $this->actingAs($dono)->post(route('tarefas.mover', $tarefa), [
            'status' => 'em_revisao',
            // A entrega (#210) que a ida para a revisão cobra.
            'o_que_foi_feito' => 'Ajustei a tela.',
            'como_testar' => 'Abrir a tela no staging.',
        ]);
        $this->actingAs($dono)->post(route('tarefas.mover', $tarefa->fresh()), [
            'status' => 'em_staging', 'interlocutor_id' => $testador->id,
        ]);

        $this->actingAs($dono)->get(route('tarefas.modal', $tarefa))
            ->assertSee('aguardando o teste de Alexandre Souza');

        // Sem apontado, a espera não tem nome: a coluna é a fila.
        $semApontado = Tarefa::factory()->create([
            'criado_por_id' => $dono->id,
            'responsavel_id' => $dono->id,
            'status' => 'em_staging',
        ]);

        $this->actingAs($dono)->get(route('tarefas.modal', $semApontado))
            ->assertSee('Esperando alguém testar no staging');
    }

    /**
     * @spec:AC-319 Apontar o próprio responsável vale — é o "dev valida" de
     * sempre: quem move o card de outra pessoa devolve a bola para ela, o sino
     * avisa e a tarja nomeia a espera. (A primeira versão recusava; o uso real
     * a desmentiu no mesmo dia — Q-039.)
     */
    public function test_apontar_o_responsavel_vale_e_avisa(): void
    {
        $dev = User::factory()->membro()->create(['name' => 'Felipe Torres']);
        $admin = User::factory()->create(['name' => 'Rossini Alves']);

        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $admin->id,
            'responsavel_id' => $dev->id,
            'status' => 'em_revisao',
        ]);

        $this->actingAs($admin)->post(route('tarefas.mover', $tarefa), [
            'status' => 'em_staging',
            'interlocutor_id' => $dev->id,
        ]);

        $tarefa->refresh();

        $this->assertSame('em_staging', $tarefa->status);
        $this->assertSame($dev->id, $tarefa->interlocutor_id);

        // "Teu card chegou ao staging — o teste é teu": informação, não eco.
        $aviso = Notificacao::where('tipo', 'apontamento')
            ->where('destinatario_id', $dev->id)
            ->first();

        $this->assertNotNull($aviso);

        // E a tarja do teste nomeia a espera com o próprio responsável.
        $this->actingAs($admin)->get(route('tarefas.modal', $tarefa))
            ->assertSee('aguardando o teste de Felipe Torres');
    }
}
