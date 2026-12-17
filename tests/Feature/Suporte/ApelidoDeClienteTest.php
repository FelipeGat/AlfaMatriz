<?php

namespace Tests\Feature\Suporte;

use App\Models\SuporteClienteApelido;
use App\Models\SuporteConversa;
use App\Models\SuporteMensagem;
use App\Services\Suporte\Atendimento;
use App\Models\User;
use App\Services\Suporte\DiretorioGestor;
use Database\Seeders\PerfilPermissaoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Apelido de cliente (docs/specs/apelido-de-cliente): o porteiro diz "Solar dos Ipês" e o cadastro tem outro
 * nome. Dados fictícios.
 */
class ApelidoDeClienteTest extends TestCase
{
    use RefreshDatabase;

    private function diretorio(): DiretorioGestor
    {
        config(['services.suporte_pedro.empresas' => ['INVEST']]);
        $c = fn (int $id, string $nome, string $cidade) => ['id' => $id, 'nome' => $nome, 'fantasia' => $nome, 'razao' => '', 'cidade' => $cidade, 'empresa_id' => 3, 'empresa' => 'INVEST', 'telefones' => []];
        $d = new DiretorioGestor;
        $d->gravar('wsl', now()->toIso8601String(), [
            $c(701, 'CONDOMINIO RESIDENCIAL JARDIM DAS ACACIAS', 'VITORIA'),
            $c(702, 'CONDOMINIO VISTA DOS IPES', 'SERRA'),
            $c(703, 'EDIFICIO PALMEIRAL', 'VILA VELHA'),
            $c(704, 'CONDOMINIO PRAIA DO SOL', 'GUARAPARI'),
        ], []);

        return $d;
    }

    private function apelido(int $cliente, string $texto, ?string $complemento = null): void
    {
        SuporteClienteApelido::create(['gestor_cliente_id' => $cliente, 'apelido' => $texto, 'complemento' => $complemento]);
    }

    public function test_o_apelido_dito_por_inteiro_acha_o_cliente_e_traz_o_complemento(): void
    {
        $this->apelido(701, 'Solar dos Ipês', 'torre Ipês');
        $this->apelido(701, 'Palmeiras', 'torre Palmeiras');
        $d = $this->diretorio();

        $achados = $d->candidatosPorNome('Sérgio solar dos ipês, tem o problema do ruído');
        $this->assertSame(701, $achados[0]['cliente']['id']);
        $this->assertTrue($achados[0]['inteiro'], 'apelido dito por inteiro é nome inteiro, e não "nome parecido"');
        $this->assertSame('torre Ipês', $d->apelidoCitado(701, 'Sérgio solar dos ipês')['complemento']);

        $this->assertSame(701, $d->candidatosPorNome('aqui é da Palmeiras, o portão não abre')[0]['cliente']['id']);
        $this->assertSame('torre Palmeiras', $d->apelidoCitado(701, 'aqui é da Palmeiras')['complemento']);
    }

    public function test_apelido_de_uma_palavra_so_vale_igual_e_nao_traz_cadastro_parecido(): void
    {
        $this->apelido(701, 'Palmeiras', 'torre Palmeiras');
        $d = $this->diretorio();

        // "Palmeiral" é uma letra de "Palmeiras": o nome do cadastro tolera a grafia, o apelido não.
        $ids = fn (string $texto) => array_map(fn ($x) => $x['cliente']['id'], $d->candidatosPorNome($texto));
        $this->assertContains(701, $ids('Sou do Palmeiras'));
        $this->assertNotContains(701, $ids('Sou do edificio Palmeiral'));
        $this->assertNull($d->apelidoCitado(701, 'edificio palmeiral'));
    }

    public function test_sem_apelido_nada_muda(): void
    {
        $d = $this->diretorio();

        $this->assertSame([], $d->candidatosPorNome('Solar dos Ipês, ruído'));
        $this->assertNull($d->apelidoCitado(701, 'Solar dos Ipês'));
    }

    public function test_o_mesmo_apelido_nao_aponta_para_dois_clientes(): void
    {
        $this->apelido(701, 'Solar dos Ipês');
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->apelido(702, 'solar dos  IPES');
    }

    public function test_tela_so_muda_para_quem_administra_o_pedro(): void
    {
        $this->diretorio();
        (new PerfilPermissaoSeeder)->run();
        config(['services.suporte_pedro.conta' => 'felipe@teste.local', 'services.suporte_pedro.administradores' => []]);
        $felipe = User::factory()->create(['email' => 'felipe@teste.local']);
        $outro = User::factory()->create(['email' => 'outro@teste.local']);
        $dados = ['gestor_cliente_id' => 701, 'apelido' => 'Solar dos Ipês', 'complemento' => 'torre Ipês'];

        $this->actingAs($outro)->post(route('suporte.apelidos.criar'), $dados)->assertForbidden();
        $this->assertSame(0, SuporteClienteApelido::count());

        $this->actingAs($felipe)->post(route('suporte.apelidos.criar'), $dados)->assertRedirect();
        $a = SuporteClienteApelido::firstOrFail();
        $this->assertSame('solar dos ipes', $a->apelido_chave);
        $this->actingAs($felipe)->get(route('suporte.apelidos'))->assertOk()->assertSee('torre Ipês');

        // Outro cliente com o mesmo texto, e cliente que não existe no retrato: recusados.
        $this->actingAs($felipe)->post(route('suporte.apelidos.criar'), ['gestor_cliente_id' => 702, 'apelido' => 'SOLAR DOS IPES'])->assertSessionHasErrors('apelido');
        $this->actingAs($felipe)->post(route('suporte.apelidos.criar'), ['gestor_cliente_id' => 999, 'apelido' => 'Outro'])->assertStatus(422);
        $this->assertSame(1, SuporteClienteApelido::count());

        $this->actingAs($outro)->post(route('suporte.apelidos.apagar', $a))->assertForbidden();
        $this->actingAs($felipe)->post(route('suporte.apelidos.apagar', $a))->assertRedirect();
        $this->assertSame(0, SuporteClienteApelido::count());
    }

    public function test_comando_cadastra_sem_duplicar_e_recusa_cliente_ausente_ou_apelido_de_outro(): void
    {
        $this->diretorio();

        $this->artisan('suporte:apelido', ['cliente' => 701, 'apelido' => 'Ipês', '--complemento' => 'torre Ipês'])->assertSuccessful();
        $this->artisan('suporte:apelido', ['cliente' => 701, 'apelido' => 'Ipês', '--complemento' => 'torre dos Ipês'])->assertSuccessful();
        $this->assertSame(1, SuporteClienteApelido::count());
        $this->assertSame('torre dos Ipês', SuporteClienteApelido::first()->complemento);

        $this->artisan('suporte:apelido', ['cliente' => 702, 'apelido' => 'ipes'])->assertFailed();
        $this->artisan('suporte:apelido', ['cliente' => 999, 'apelido' => 'Qualquer'])->assertFailed();
        $this->assertSame(1, SuporteClienteApelido::count());
    }

    public function test_o_atendimento_aberto_leva_a_torre_do_apelido_dito(): void
    {
        $this->apelido(701, 'Solar dos Ipês', 'torre Ipês');
        $d = $this->diretorio();
        $d->gravar('wsl', now()->toIso8601String(), [['id' => 701, 'nome' => 'CONDOMINIO RESIDENCIAL JARDIM DAS ACACIAS', 'fantasia' => '', 'razao' => '', 'cidade' => 'VITORIA', 'empresa_id' => 3, 'empresa' => 'INVEST', 'telefones' => []]], [],
            [['id' => 3, 'nome' => 'Suporte técnico', 'tipo' => 'SERVICO', 'categoria' => 'x', 'empresa_id' => 3]]);
        $this->app->instance(DiretorioGestor::class, $d);
        $c = SuporteConversa::create(['telefone' => '5527999990001', 'gestor_cliente_id' => 701, 'solicitante_nome' => 'Fulano', 'solicitante_papel' => 'porteiro']);
        SuporteMensagem::create(['conversa_id' => $c->id, 'wamid' => 'wamid.A1', 'direcao' => 'entrada', 'tipo' => 'texto', 'texto' => 'Fulano solar dos ipês, tem o problema do ruído']);

        $a = app(Atendimento::class)->pedirNoGestor($c, 'Ruído no portão', 3);

        $this->assertStringContainsString('Local: torre Ipês', $a->descricao);
        $this->assertStringContainsString('Ruído no portão', $a->descricao);
    }
}
