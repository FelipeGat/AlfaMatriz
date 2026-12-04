<?php

namespace Tests\Feature\TarefasDesenvolvimento;

use App\Mcp\Servers\AlfaMatrizServer;
use App\Mcp\Tools\CriarTarefa;
use App\Mcp\Tools\EditarTarefa;
use App\Mcp\Tools\VerTarefa;
use App\Models\Notificacao;
use App\Models\Sistema;
use App\Models\Tarefa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quem pediu e o prazo combinado com o cliente (T-715): a tarefa era aberta sem
 * dizer o que se combinou, e a cobrança vinha depois.
 */
class CombinadoComOClienteTest extends TestCase
{
    use RefreshDatabase;

    private function envio(array $mais = []): array
    {
        return $mais + [
            'titulo' => 'Relatório por turma',
            'resumo' => 'Ver quem está com mensalidade atrasada.',
            'tipo' => 'desenvolvimento',
            'sistema_id' => Sistema::factory()->create()->id,
            'pedido_por' => 'Colégio Exemplo',
            'combinado' => 'nao',
        ];
    }

    public function test_a_tarefa_nova_exige_resposta_e_nao_uma_data(): void
    {
        $membro = User::factory()->membro()->create();

        $this->actingAs($membro)->post(route('tarefas.store'), [
            'titulo' => 'Relatório por turma', 'tipo' => 'desenvolvimento', 'pedido_por' => '',
        ])->assertSessionHasErrors(['pedido_por', 'combinado', 'resumo', 'sistema_id']);

        $this->post(route('tarefas.store'), $this->envio(['combinado' => 'sim']))->assertSessionHasErrors('combinado_para');
        $this->assertSame(0, Tarefa::count());

        // Sem prazo combinado é resposta; a data que sobrou no campo não vale.
        $this->post(route('tarefas.store'), $this->envio(['combinado_para' => '2026-12-18']))->assertSessionHasNoErrors();
        $tarefa = Tarefa::sole();
        $this->assertSame('Colégio Exemplo', $tarefa->pedido_por);
        $this->assertNull($tarefa->combinado_para);
    }

    public function test_a_data_combinada_nao_vira_prazo_do_time_e_o_clique_duplo_nao_duplica(): void
    {
        $envio = $this->envio(['combinado' => 'sim', 'combinado_para' => '2026-12-18']);
        $this->actingAs(User::factory()->membro()->create());

        $this->post(route('tarefas.store'), $envio)->assertSessionHasNoErrors();
        $this->post(route('tarefas.store'), $envio)->assertSessionHasNoErrors();

        $tarefa = Tarefa::sole();
        $this->assertSame('2026-12-18', $tarefa->combinado_para->toDateString());
        $this->assertNull($tarefa->prazo);
    }

    public function test_no_bug_quem_foi_afetado_responde_quem_pediu(): void
    {
        $this->actingAs(User::factory()->membro()->create())->post(route('tarefas.store'), $this->envio([
            'tipo' => 'bug', 'pedido_por' => '', 'defeito_quem' => 'Academia Centro', 'defeito_quando' => '2026-12-01T10:00',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('Academia Centro', Tarefa::sole()->pedido_por);
    }

    public function test_o_cartao_e_o_historico_mostram_o_combinado(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        $ana = User::factory()->create(['name' => 'Ana Lima']);
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $ana->id, 'status' => 'backlog', 'pedido_por' => 'Colégio', 'prazo' => '2026-12-20',
        ]);

        $this->actingAs($ana)->get(route('tarefas.index'))->assertSee('>Sem prazo combinado</span>', false)->assertSee('Prazo 20/12');

        $this->put(route('tarefas.update', $tarefa), ['no_lugar' => 1, 'combinado_para' => '2026-12-18'])->assertSessionHasNoErrors();

        $this->get(route('tarefas.index'))->assertSee('Cliente 18/12')->assertDontSee('>Sem prazo combinado</span>', false);
        $this->get(route('tarefas.modal', $tarefa))->assertSee('informou o prazo combinado com o cliente:')->assertSee('18/12/2026');
        // Mudar o que se combinou não mexe no prazo do time.
        $this->assertSame('2026-12-20', $tarefa->fresh()->prazo->toDateString());
    }

    public function test_quem_abriu_e_avisado_quando_o_time_da_data_depois_da_combinada(): void
    {
        $abriu = User::factory()->membro()->create();
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $abriu->id, 'status' => 'backlog', 'combinado_para' => '2026-12-18']);
        $avisos = fn () => Notificacao::where('destinatario_id', $abriu->id)->where('meta', 'like', 'Com o cliente foi combinado 18/12%')->count();

        $this->actingAs(User::factory()->create());
        $this->put(route('tarefas.update', $tarefa), ['no_lugar' => 1, 'prazo' => '2026-12-17']);
        $this->assertSame(0, $avisos());

        $this->put(route('tarefas.update', $tarefa), ['no_lugar' => 1, 'prazo' => '2026-12-22']);
        $this->assertSame(1, $avisos());

        // Remarcar pela Agenda é a mesma notícia.
        $this->post(route('agenda.reagendar', $tarefa), ['prazo' => '2026-12-23', 'de_prazo' => '2026-12-22']);
        $this->assertSame(2, $avisos());

        // E a data do cliente que passa a ser antes da do time, também.
        $this->put(route('tarefas.update', $tarefa), ['no_lugar' => 1, 'combinado_para' => '2026-12-10']);
        $this->assertTrue(Notificacao::where('destinatario_id', $abriu->id)->where('meta', 'like', 'Com o cliente foi combinado 10/12%')->exists());
    }

    public function test_o_agente_registra_le_e_tira_o_combinado(): void
    {
        $agente = AlfaMatrizServer::actingAs(User::factory()->create());

        $agente->tool(CriarTarefa::class, [
            'titulo' => 'Relatório por turma', 'tipo' => 'operacional', 'pedido_por' => 'Colégio Exemplo', 'combinado_para' => '2026-12-18',
        ])->assertOk();
        $tarefa = Tarefa::sole();

        $agente->tool(VerTarefa::class, ['tarefa' => '#'.$tarefa->id])
            ->assertSee('Pedido por: Colégio Exemplo. Prazo combinado com o cliente: 18/12/2026.');

        $agente->tool(EditarTarefa::class, ['tarefa' => '#'.$tarefa->id, 'combinado_para' => 'nenhum'])->assertOk();
        $this->assertNull($tarefa->fresh()->combinado_para);
        $this->assertSame('Colégio Exemplo', $tarefa->fresh()->pedido_por);
    }
}
