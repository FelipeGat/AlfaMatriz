<?php

namespace Tests\Feature\CnpjComLetras;

use App\Models\Cliente;
use App\Models\Cobranca;
use App\Models\ContaFinanceira;
use App\Models\ContaPagar;
use App\Models\Fornecedor;
use App\Models\Revenda;
use App\Models\Sistema;
use App\Models\User;
use App\Services\ProvisionadorClienteService;
use App\Services\ProvisionadorRevendaService;
use App\Services\SincronizadorSistemaService;
use App\Services\Suporte\Contexto;
use App\Support\Documento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * O CNPJ novo, com letras (T-999). O exemplo é o público da Receita Federal.
 */
class CnpjComLetrasTest extends TestCase
{
    use RefreshDatabase;

    private const LIMPO = '12ABC34501DE35';

    private const MASCARA = '12.ABC.345/01DE-35';

    private User $admin;

    private Revenda $revenda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->revenda = Revenda::create(['nome' => 'Invest', 'ativo' => true]);
    }

    private function dadosDoCliente(?string $documento): array
    {
        return ['revenda_id' => $this->revenda->id, 'tipo_pessoa' => 'PJ', 'razao_social' => 'Academia Nova LTDA',
            'nome_fantasia' => 'Academia Nova', 'cpf_cnpj' => $documento, 'tipo_cliente' => 'AVULSO'];
    }

    public function test_limpeza_e_formato(): void
    {
        $this->assertSame(self::LIMPO, Documento::limpar('12.abc.345/01de-35'));
        $this->assertSame(self::MASCARA, Documento::formatar(self::LIMPO));

        // O que só tem número, CPF e vazio: como sempre.
        $this->assertSame('11222333000144', Documento::limpar('11.222.333/0001-44'));
        $this->assertSame('11.222.333/0001-44', Documento::formatar('11222333000144'));
        $this->assertSame('123.456.789-09', Documento::formatar('12345678909'));
        $this->assertNull(Documento::limpar(''));
        $this->assertNull(Documento::limpar(null));
        $this->assertNull(Documento::limpar('sem CNPJ'));

        // Texto em volta de documento só com números: os números, como sempre.
        $this->assertSame('12345678909', Documento::limpar('CPF 123.456.789-09'));
        // Este CPF, somado às letras do rótulo, passa na conta do CNPJ.
        $this->assertSame('31020019204', Documento::limpar('CPF 31020019204'));
        $this->assertSame('31020019204', Documento::limpar('cpf 310.200.192-04'));
        $this->assertSame('CPF31020019204', Documento::limpar('CPF31020019204'));
        $this->assertSame('12345678000190', Documento::limpar('CNPJ: 12.345.678/0001-90'));
        $this->assertSame('12345678000190', Documento::limpar('12.345.678/0001-90 matriz'));
        // O traço comprido, o espaço de documento copiado e o rótulo não estragam o CNPJ com letras.
        foreach (['12.ABC.345/01DE–35', "12.ABC.345/01DE-35\u{00A0}", 'CNPJ 12.ABC.345/01DE-35'] as $texto) {
            $this->assertSame(self::LIMPO, Documento::limpar($texto), $texto);
        }
        // Malformado não vira outro número.
        foreach (['12ABC34501DE3', '12ABC34501DE36', '12ABC345010135'] as $texto) {
            $this->assertTrue(Documento::malformado($texto), $texto);
            $this->assertNull(Documento::limpar($texto), $texto);
        }
        foreach (['12345678', '11.222.333/0001-44', 'isento', '', null] as $texto) {
            $this->assertFalse(Documento::malformado($texto));
        }

        $this->assertTrue(Documento::digitosConferem(self::LIMPO));
        $this->assertFalse(Documento::digitosConferem('12ABC34501DE36'));
        $this->assertTrue(Documento::digitosConferem('12312312000110'));
    }

    public function test_cadastro_de_cliente_grava_as_letras_e_recusa_repetido_e_invalido(): void
    {
        $this->actingAs($this->admin)->post(route('clientes.store'), $this->dadosDoCliente('12.abc.345/01de-35'))
            ->assertSessionHasNoErrors();
        $cliente = Cliente::sole();
        $this->assertSame(self::LIMPO, $cliente->cpf_cnpj);
        $this->assertSame(self::MASCARA, $cliente->cpf_cnpj_formatado);

        // O mesmo CNPJ com máscara é o mesmo cliente.
        $this->post(route('clientes.store'), $this->dadosDoCliente(self::MASCARA))->assertSessionHasErrors('cpf_cnpj');
        // Dígito verificador errado, e uma letra a menos.
        $this->post(route('clientes.store'), $this->dadosDoCliente('12ABC34501DE36'))->assertSessionHasErrors('cpf_cnpj');
        $this->post(route('clientes.store'), $this->dadosDoCliente('12AB34501DE35'))->assertSessionHasErrors('cpf_cnpj');
        $this->assertSame(1, Cliente::count());

        $this->put(route('clientes.update', $cliente), $this->dadosDoCliente(self::MASCARA))->assertSessionHasNoErrors();
        $this->assertSame(self::LIMPO, $cliente->fresh()->cpf_cnpj);
    }

    public function test_cliente_com_numero_ou_sem_documento_continua_como_antes(): void
    {
        // Dígito verificador errado de propósito: número nunca foi conferido aqui.
        $this->actingAs($this->admin)->post(route('clientes.store'), $this->dadosDoCliente('11.222.333/0001-44'))
            ->assertSessionHasNoErrors();
        $this->post(route('clientes.store'), $this->dadosDoCliente(null))->assertSessionHasNoErrors();

        $this->assertSame(['11222333000144', null], Cliente::orderBy('id')->pluck('cpf_cnpj')->all());
    }

    public function test_cadastro_antigo_com_texto_no_campo_continua_editavel(): void
    {
        $this->actingAs($this->admin);
        foreach (['isento', 'CNPJ 12.345.678/0', '12ABC34501DE36'] as $i => $antigo) {
            $r = Revenda::create(['nome' => "Antiga $i", 'cnpj' => $antigo, 'ativo' => true]);
            $this->put(route('revendas.update', $r), ['nome' => "Nova $i", 'cnpj' => $antigo, 'ativo' => 1])->assertSessionHasNoErrors();
            $this->assertSame(["Nova $i", $antigo], [$r->fresh()->nome, $r->fresh()->cnpj]);
        }
        $c = Cliente::create(['nome' => 'Antigo', 'cpf_cnpj' => '12ABC34501DE36', 'revenda_id' => $this->revenda->id, 'ativo' => true]);
        $this->put(route('clientes.update', $c), $this->dadosDoCliente('12ABC34501DE36'))->assertSessionHasNoErrors();
        $this->assertSame(['Academia Nova', '12ABC34501DE36'], [$c->fresh()->nome, $c->fresh()->cpf_cnpj]);
        // Trocar por outro malformado, não.
        $this->put(route('clientes.update', $c), $this->dadosDoCliente('12ABC34501DE37'))->assertSessionHasErrors('cpf_cnpj');
    }

    public function test_sincronizacao_nao_troca_o_documento_por_um_malformado(): void
    {
        $control = Sistema::factory()->alfacontrol()->create(['token' => 'chave']);
        $this->revenda->update(['cnpj' => self::LIMPO]);
        $this->revenda->ancorarEm($control, '3');
        $cliente = Cliente::create(['nome' => 'Academia', 'cpf_cnpj' => 'ABCDEFGH000195', 'revenda_id' => $this->revenda->id, 'ativo' => true]);
        $cliente->ancorarEm($control, '7');
        $resposta = fn (array $dados) => Http::response(['contrato' => '1.0', 'sistema' => 'alfacontrol', 'dados' => $dados]);
        Http::preventStrayRequests();
        Http::fake([
            '*/api/matriz/v1/revendas*' => $resposta([['id_externo' => '3', 'nome' => 'Invest 2', 'cnpj' => '12ABC34501DE3', 'ativo' => true]]),
            '*/api/matriz/v1/clientes*' => $resposta([['id_externo' => '7', 'nome' => 'Academia 2', 'cpf_cnpj' => 'ABCDEFGH000196', 'revenda_id_externo' => '3', 'ativo' => true]]),
            '*/api/matriz/v1/*' => $resposta([]),
        ]);

        $this->assertTrue((new SincronizadorSistemaService($control))->sincronizar()['ok']);

        $this->assertSame(['Invest 2', self::LIMPO], [$this->revenda->fresh()->nome, $this->revenda->fresh()->cnpj]);
        $this->assertSame(['Academia 2', 'ABCDEFGH000195'], [$cliente->fresh()->nome, $cliente->fresh()->cpf_cnpj]);
    }

    public function test_envio_da_revenda_leva_as_letras(): void
    {
        $gym = Sistema::factory()->alfagym()->create(['token' => 'chave']);
        $this->revenda->update(['cnpj' => self::LIMPO, 'contato_email' => 'r@teste.local']);
        Http::fake(['*/api/matriz/v1/revendas' => Http::response(['contrato' => '1.0', 'sistema' => 'alfagym', 'dados' => ['id_externo' => '42', 'nome' => 'Invest']], 201)]);

        (new ProvisionadorRevendaService($gym))->provisionar($this->revenda->fresh(), ['nome' => 'Ana', 'email' => 'ana@teste.local', 'senha' => 'senha-forte-456']);

        Http::assertSent(fn (Request $r) => $r['cnpj'] === self::LIMPO);
    }

    public function test_revenda_grava_sem_mascara_e_nao_apaga_o_que_nao_veio(): void
    {
        $this->actingAs($this->admin)->post(route('revendas.store'), ['nome' => 'Revenda Nova', 'cnpj' => '12.abc.345/01de-35', 'ativo' => 1])
            ->assertSessionHasNoErrors();
        $nova = Revenda::where('nome', 'Revenda Nova')->sole();
        $this->assertSame(self::LIMPO, $nova->cnpj);

        $this->post(route('revendas.store'), ['nome' => 'Repetida', 'cnpj' => self::MASCARA])->assertSessionHasErrors('cnpj');
        $this->post(route('revendas.store'), ['nome' => 'Errada', 'cnpj' => '12ABC34501DE36'])->assertSessionHasErrors('cnpj');
        $this->post(route('revendas.store'), ['nome' => 'Lista', 'cnpj' => ['x']])->assertSessionHasErrors('cnpj');

        $this->put(route('revendas.update', $nova), ['nome' => 'Revenda Nova 2', 'ativo' => 1])->assertSessionHasNoErrors();
        $this->assertSame(self::LIMPO, $nova->fresh()->cnpj);

        // Só número: guardado como foi digitado, como sempre.
        $this->post(route('revendas.store'), ['nome' => 'Antiga', 'cnpj' => '12.345.678/0001-90'])->assertSessionHasNoErrors();
        $this->assertSame('12.345.678/0001-90', Revenda::where('nome', 'Antiga')->value('cnpj'));
    }

    public function test_sincronizacao_guarda_as_letras_corrige_o_cortado_e_nao_duplica(): void
    {
        $control = Sistema::factory()->alfacontrol()->create(['token' => 'chave']);
        // Cadastrados na Matriz, sem vínculo com o sistema: têm de ser achados pelo documento.
        $this->revenda->update(['cnpj' => self::LIMPO]);
        $solto = Cliente::create(['nome' => 'Academia', 'cpf_cnpj' => self::LIMPO, 'revenda_id' => $this->revenda->id, 'ativo' => true]);
        // Já vinculado, com o documento que a versão antiga cortou.
        $cortado = Cliente::create(['nome' => 'Cortado', 'cpf_cnpj' => '123450135', 'revenda_id' => $this->revenda->id, 'ativo' => true]);
        $cortado->ancorarEm($control, '8');

        $vazio = Http::response(['contrato' => '1.0', 'sistema' => 'alfacontrol', 'dados' => []]);
        Http::preventStrayRequests();
        Http::fake([
            '*/api/matriz/v1/revendas*' => Http::response(['contrato' => '1.0', 'sistema' => 'alfacontrol', 'dados' => [
                ['id_externo' => '3', 'nome' => 'Invest', 'cnpj' => self::LIMPO, 'ativo' => true],
            ]]),
            '*/api/matriz/v1/clientes*' => Http::response(['contrato' => '1.0', 'sistema' => 'alfacontrol', 'dados' => [
                ['id_externo' => '7', 'nome' => 'Academia', 'cpf_cnpj' => self::MASCARA, 'revenda_id_externo' => '3', 'ativo' => true],
                ['id_externo' => '8', 'nome' => 'Cortado', 'cpf_cnpj' => 'ABCDEFGH000195', 'revenda_id_externo' => '3', 'ativo' => true],
            ]]),
            '*/api/matriz/v1/*' => $vazio,
        ]);

        $this->assertTrue((new SincronizadorSistemaService($control))->sincronizar()['ok']);

        $this->assertSame(1, Revenda::count());
        $this->assertSame(self::LIMPO, $this->revenda->fresh()->cnpj);
        $this->assertSame(2, Cliente::count());
        $this->assertSame(self::LIMPO, $solto->fresh()->cpf_cnpj);
        $this->assertSame('7', $solto->fresh()->idExternoNoSistema($control));
        $this->assertSame('ABCDEFGH000195', $cortado->fresh()->cpf_cnpj);
    }

    public function test_envio_ao_sistema_leva_as_letras(): void
    {
        $gym = Sistema::factory()->alfagym()->create(['token' => 'chave']);
        $this->revenda->ancorarEm($gym, '42');
        $cliente = Cliente::create(['nome' => 'Academia', 'cpf_cnpj' => self::LIMPO, 'revenda_id' => $this->revenda->id, 'ativo' => true]);
        Http::fake(['*/api/matriz/v1/clientes' => Http::response(['contrato' => '1.0', 'sistema' => 'alfagym',
            'dados' => ['id_externo' => '501', 'nome' => 'Academia', 'status' => 'pendente']], 201)]);

        (new ProvisionadorClienteService($gym))->provisionar($cliente, ['nome_admin' => 'Ana', 'email_admin' => 'ana@teste.local', 'senha_admin' => 'senha-forte-456']);

        Http::assertSent(fn (Request $r) => $r['cnpj'] === self::LIMPO);
    }

    public function test_buscas_acham_com_e_sem_mascara(): void
    {
        $this->revenda->update(['cnpj' => self::LIMPO]);
        Revenda::create(['nome' => 'Outra', 'cnpj' => '99888777000166', 'ativo' => true]);
        $cliente = Cliente::create(['nome' => 'Academia', 'cpf_cnpj' => self::LIMPO, 'revenda_id' => $this->revenda->id, 'ativo' => true]);
        Cliente::create(['nome' => 'Outro', 'cpf_cnpj' => '99888777000166', 'revenda_id' => $this->revenda->id, 'ativo' => true]);
        $cobranca = Cobranca::create(['revenda_id' => $this->revenda->id, 'cliente_id' => $cliente->id, 'descricao' => 'Mensalidade', 'valor' => 50,
            'data_vencimento' => now()->toDateString(), 'status' => 'pendente', 'origem' => 'manual']);

        foreach ([self::LIMPO, self::MASCARA, '12.abc.345'] as $busca) {
            $this->actingAs($this->admin);
            $this->assertSame(['Academia'], $this->get(route('clientes.index', ['busca' => $busca]))->assertOk()->viewData('clientes')->pluck('nome')->all(), $busca);
            $this->get(route('revendas.index', ['q' => $busca]))->assertOk()->assertSee(self::LIMPO)->assertDontSee('99888777000166');
            $this->assertSame([$cobranca->id], $this->get(route('cobrancas.index', ['busca' => $busca]))->assertOk()->viewData('cobrancas')->pluck('id')->all(), $busca);
        }
    }

    public function test_fornecedor_com_letras_e_achado_nas_contas_a_pagar(): void
    {
        $this->actingAs($this->admin)->post(route('fornecedores.store'), ['razao_social' => 'Fornecedor Novo', 'cpf_cnpj' => '12.abc.345/01de-35'])
            ->assertSessionHasNoErrors();
        $fornecedor = Fornecedor::sole();
        $this->assertSame(self::LIMPO, $fornecedor->cpf_cnpj);
        $base = ['valor' => 50, 'data_vencimento' => now()->toDateString(), 'status' => 'em_aberto', 'tipo' => 'avulsa'];
        $conta = ContaPagar::create($base + ['descricao' => 'Hospedagem', 'fornecedor_id' => $fornecedor->id]);
        ContaPagar::create($base + ['descricao' => 'Outra']);

        foreach ([self::LIMPO, self::MASCARA] as $busca) {
            $this->assertSame([$conta->id], $this->get(route('contas-pagar.index', ['busca' => $busca]))->assertOk()->viewData('contasPagar')->pluck('id')->all(), $busca);
        }
    }

    public function test_boleto_nao_acusa_falta_do_cnpj_com_letras(): void
    {
        $conta = ContaFinanceira::create(['nome' => 'Conta', 'tipo' => 'corrente']);
        $this->revenda->update(['cnpj' => self::LIMPO, 'email_financeiro' => 'f@teste.local', 'cep' => '29100-000', 'logradouro' => 'Rua A',
            'cidade' => 'Vitória', 'uf' => 'ES', 'conta_financeira_id' => $conta->id]);

        $this->assertSame([], $this->revenda->fresh()->faltaParaBoleto());
    }

    public function test_pedro_reconhece_o_cnpj_escrito_na_conversa(): void
    {
        $this->assertSame([self::LIMPO], Contexto::documentos('o cnpj é 12.abc.345/01de-35, pode ver?'));
        $this->assertSame([self::LIMPO], Contexto::documentos('CNPJ: '.self::LIMPO));
        $this->assertSame([], Contexto::documentos('12ABC34501DE36 e o atendimento02 do condominio12'));
        $this->assertSame(['12312312000110'], Contexto::documentos('12.312.312/0001-10'));
    }
}
