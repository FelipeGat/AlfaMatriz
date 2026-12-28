<?php

namespace Tests\Feature\TarefasDesenvolvimento;

use App\Mcp\Servers\AlfaMatrizServer;
use App\Mcp\Tools\EditarTarefa;
use App\Mcp\Tools\VerTarefa;
use App\Models\Auditoria;
use App\Models\Tarefa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O link da conversa do T3 na tarefa (T-942): uma pessoa só vê e grava. Os outros,
 * administradores inclusive, não veem nem que o campo existe.
 */
class ConversaDoT3NaTarefaTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://app.t3.codes/threads/0a1b-2c3d/e3ba0367-3ca2';

    private User $dono;

    private User $outroAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.t3.conta' => 'dono@teste.local']);
        $this->dono = User::factory()->create(['email' => 'Dono@teste.local']);
        $this->outroAdmin = User::factory()->create();
    }

    public function test_o_botao_aparece_no_cartao_e_na_pagina_so_para_o_dono(): void
    {
        $tarefa = Tarefa::factory()->create(['conversa_t3' => self::LINK]);
        $telas = [route('tarefas.index'), route('tarefas.modal', $tarefa)];

        foreach ($telas as $tela) {
            $this->actingAs($this->dono)->get($tela)->assertOk()->assertSee('Abrir conversa')->assertSee(self::LINK);
            $this->actingAs($this->outroAdmin)->get($tela)->assertOk()
                ->assertDontSee('Abrir conversa')->assertDontSee('app.t3.codes')->assertDontSee('conversa_t3');
        }
    }

    public function test_sem_link_nao_ha_botao(): void
    {
        $tarefa = Tarefa::factory()->create();

        $this->actingAs($this->dono)->get(route('tarefas.index'))->assertDontSee('data-conversa-t3', false);
        $this->get(route('tarefas.modal', $tarefa))->assertDontSee('data-conversa-t3', false)->assertSee('Colar o link');
    }

    public function test_so_o_dono_grava_pela_tela_e_so_link_do_t3(): void
    {
        $tarefa = Tarefa::factory()->create();
        $rota = route('tarefas.update', $tarefa);

        $this->actingAs($this->outroAdmin)->put($rota, ['no_lugar' => 1, 'conversa_t3' => self::LINK])->assertSessionHasNoErrors();
        $this->assertNull($tarefa->fresh()->conversa_t3);

        $this->actingAs($this->dono);
        foreach (['javascript:alert(1)', 'https://exemplo.com/threads/a/b', self::LINK."\n", self::LINK.'"x'] as $ruim) {
            // O corte de espaços do Laravel conserta a quebra de linha do fim; o resto é recusado.
            $resposta = $this->put($rota, ['no_lugar' => 1, 'conversa_t3' => $ruim]);
            trim($ruim) === self::LINK ? $resposta->assertSessionHasNoErrors() : $resposta->assertSessionHasErrors('conversa_t3');
        }
        $this->assertSame(self::LINK, $tarefa->fresh()->conversa_t3);

        $this->put($rota, ['no_lugar' => 1, 'prazo' => '2026-12-31']);
        $this->assertSame(self::LINK, $tarefa->fresh()->conversa_t3);

        $this->put($rota, ['no_lugar' => 1, 'conversa_t3' => '']);
        $this->assertNull($tarefa->fresh()->conversa_t3);
    }

    public function test_a_frente_grava_pela_ferramenta_do_quadro(): void
    {
        $tarefa = Tarefa::factory()->create();
        $codigo = '#'.$tarefa->id;

        AlfaMatrizServer::actingAs($this->dono)->tool(EditarTarefa::class, ['tarefa' => $codigo, 'conversa_t3' => self::LINK])->assertOk();
        $this->assertSame(self::LINK, $tarefa->fresh()->conversa_t3);
        AlfaMatrizServer::actingAs($this->dono)->tool(VerTarefa::class, ['tarefa' => $codigo])->assertSee(self::LINK);

        AlfaMatrizServer::actingAs($this->dono)->tool(EditarTarefa::class, ['tarefa' => $codigo, 'conversa_t3' => 'https://exemplo.com'])->assertHasErrors();
        AlfaMatrizServer::actingAs($this->dono)->tool(EditarTarefa::class, ['tarefa' => $codigo, 'conversa_t3' => 'nenhum'])->assertOk();
        $this->assertNull($tarefa->fresh()->conversa_t3);
    }

    public function test_ligar_a_conversa_nao_cobra_o_relato_nem_move_a_tarefa(): void
    {
        $bug = Tarefa::factory()->create(['status' => 'backlog', 'responsavel_id' => null, 'tipo' => 'bug', 'defeito_quem' => null, 'defeito_quando' => null]);

        AlfaMatrizServer::actingAs($this->dono)->tool(EditarTarefa::class, ['tarefa' => '#'.$bug->id, 'conversa_t3' => self::LINK])->assertOk();
        $this->assertSame(self::LINK, $bug->fresh()->conversa_t3);
        $this->assertSame('backlog', $bug->fresh()->status);
    }

    public function test_a_ferramenta_nao_mostra_nem_grava_para_os_outros(): void
    {
        $tarefa = Tarefa::factory()->create(['conversa_t3' => self::LINK]);
        $codigo = '#'.$tarefa->id;

        AlfaMatrizServer::actingAs($this->outroAdmin)->tool(VerTarefa::class, ['tarefa' => $codigo])->assertOk()->assertDontSee('app.t3.codes');
        AlfaMatrizServer::actingAs($this->outroAdmin)->tool(EditarTarefa::class, ['tarefa' => $codigo, 'titulo' => 'Outro', 'conversa_t3' => 'nenhum']);
        $this->assertSame(self::LINK, $tarefa->fresh()->conversa_t3);

        // Nem a recusa do formato conta que o campo existe.
        AlfaMatrizServer::actingAs($this->outroAdmin)->tool(EditarTarefa::class, ['tarefa' => $codigo, 'titulo' => 'Mais um', 'conversa_t3' => str_repeat('a', 300)])
            ->assertOk()->assertDontSee('conversa');

        $campos = fn (User $u) => (function () use ($u) {
            auth()->setUser($u);

            return json_encode(app(EditarTarefa::class)->toArray());
        })();
        $this->assertStringContainsString('conversa_t3', $campos($this->dono));
        $this->assertStringNotContainsString('conversa_t3', $campos($this->outroAdmin));
    }

    public function test_o_link_nao_vaza_pela_auditoria_nem_por_json(): void
    {
        $tarefa = Tarefa::factory()->create();
        $tarefa->update(['conversa_t3' => self::LINK]);
        $this->assertStringNotContainsString('app.t3.codes', $tarefa->fresh()->toJson());
        $tarefa->delete();

        $this->assertStringNotContainsString('conversa_t3', Auditoria::all()->toJson());
    }
}
