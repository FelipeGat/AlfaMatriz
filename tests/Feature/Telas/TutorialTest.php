<?php

namespace Tests\Feature\Telas;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** O tutorial das novidades (T-715): abre sozinho uma vez por pessoa, em qualquer tela. */
class TutorialTest extends TestCase
{
    use RefreshDatabase;

    public function test_abre_uma_vez_por_pessoa_e_depois_so_pelo_quadro(): void
    {
        $pessoa = User::factory()->create(['tutorial_visto' => null]);

        // Um aviso por vez: "O que espera você" fica para a próxima tela.
        $this->actingAs($pessoa)->get(route('agenda.index'))->assertSee('abrir: true', false)->assertDontSee('data-aviso-espera', false);

        $this->post(route('tutorial.visto'))->assertNoContent();

        $this->get(route('agenda.index'))->assertDontSee('data-tutorial', false)->assertSee('data-aviso-espera', false);
        // Em curso no quadro, o outro aviso não abre por baixo.
        $this->get(route('tarefas.index', ['tutorial' => 1]))->assertDontSee('data-aviso-espera', false);
        $this->get(route('tarefas.index'))->assertSee('abrir: false', false)->assertSee('Ver o tutorial das novidades');
    }

    public function test_quem_nao_trabalha_no_quadro_nao_ve(): void
    {
        $this->assertFalse(User::factory()->semPerfil()->create(['tutorial_visto' => null])->podeVerTutorial());
    }
}
