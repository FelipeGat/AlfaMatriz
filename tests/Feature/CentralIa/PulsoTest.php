<?php

namespace Tests\Feature\CentralIa;

use App\Models\CentralIaConversa;
use App\Models\CentralIaMensagem;
use App\Models\Perfil;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PulsoTest extends TestCase
{
    use RefreshDatabase;

    private function pessoa(): User
    {
        $u = User::factory()->create();
        $u->perfis()->attach(Perfil::where('slug', 'central_ia')->value('id'));
        return $u;
    }

    private function mensagem(User $u): void
    {
        CentralIaMensagem::create(['conversa_id' => CentralIaConversa::firstOrCreate(['user_id' => $u->id])->id, 'user_id' => $u->id, 'projeto' => '',
            'autor_tipo' => CentralIaMensagem::AUTOR_USUARIO, 'origem' => CentralIaMensagem::ORIGEM_WEB, 'conteudo' => 'oi']);
    }

    public function test_sem_marca_devolve_a_marca_atual_na_hora(): void
    {
        $r = $this->actingAs($this->pessoa())->getJson(route('central-ia.pulso'))->assertOk();
        $this->assertTrue($r->json('mudou'));
        $this->assertNotEmpty($r->json('marca'));
    }

    public function test_marca_igual_espera_e_diz_que_nao_mudou(): void
    {
        $u = $this->pessoa();
        $marca = $this->actingAs($u)->getJson(route('central-ia.pulso'))->json('marca');
        $this->getJson(route('central-ia.pulso', ['marca' => $marca]))->assertOk()->assertJson(['mudou' => false, 'marca' => $marca]);
    }

    public function test_mensagem_nova_muda_a_marca(): void
    {
        $u = $this->pessoa();
        $marca = $this->actingAs($u)->getJson(route('central-ia.pulso'))->json('marca');
        $this->mensagem($u);
        $this->getJson(route('central-ia.pulso', ['marca' => $marca]))->assertOk()->assertJson(['mudou' => true]);
    }

    public function test_marca_de_outra_pessoa_nao_vaza(): void
    {
        $a = $this->pessoa(); $b = $this->pessoa();
        $marca = $this->actingAs($a)->getJson(route('central-ia.pulso'))->json('marca');
        $this->mensagem($b);
        $this->getJson(route('central-ia.pulso', ['marca' => $marca]))->assertJson(['mudou' => false]);
    }

    public function test_exige_permissao(): void
    {
        $this->actingAs(User::factory()->create())->getJson(route('central-ia.pulso'))->assertForbidden();
    }
}
