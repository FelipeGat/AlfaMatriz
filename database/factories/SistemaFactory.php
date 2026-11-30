<?php

namespace Database\Factories;

use App\Models\Sistema;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Sistema>
 */
class SistemaFactory extends Factory
{
    protected $model = Sistema::class;

    /** `sistemas.slug` é único: sem sequência, o segundo sistema de um teste estoura. */
    private static int $sequencia = 0;

    public function definition(): array
    {
        $nome = fake()->unique()->company();

        return [
            'nome' => $nome,
            'slug' => Str::slug($nome).'-'.(++self::$sequencia),
            'natureza' => 'produto',
            'categoria' => 'saas',
            'unidade_cobranca' => 'unidade ativa',
            'base_url' => null,
            'token' => null,
            'ativo' => true,
            // Sem poder nenhum por padrão: quem precisa de uma capacidade a
            // declara. O contrário faria um teste passar por engano, dando ao
            // sistema um poder que a produção não lhe deu.
            'capacidades' => [],
        ];
    }

    /** O AlfaGym como está em produção: leitura, provisionamento e licença. */
    public function alfagym(): static
    {
        return $this->state([
            'nome' => 'AlfaGym',
            'slug' => 'alfagym',
            'unidade_cobranca' => 'academia ativa',
            'base_url' => 'https://gym.alfasolucoes.cloud',
            'capacidades' => [
                'sincroniza',
                'sincroniza_licencas',
                'provisiona_revenda',
                'provisiona_cliente',
                'exige_admin_no_cliente',
                'gerencia_licenca',
            ],
        ]);
    }

    /**
     * O AlfaControl como está em produção desde 31/08/2026: espelho de licença
     * ligado (a renovação que encadeava ativas foi corrigida na origem) e
     * gerenciamento pela Matriz. Teste que precisa de um sistema SEM essas
     * capacidades deve dizê-lo explicitamente, não contar com este estado.
     */
    public function alfacontrol(): static
    {
        return $this->state([
            'nome' => 'AlfaControl',
            'slug' => 'alfacontrol',
            'unidade_cobranca' => 'condomínio ativo',
            'base_url' => 'https://control.alfasolucoes.cloud',
            'capacidades' => [
                'sincroniza', 'sincroniza_modulos', 'sincroniza_uso',
                'sincroniza_licencas', 'gerencia_licenca',
            ],
        ]);
    }

    /**
     * O AlfaJornada: metrado por funcionário ativo, que só a origem sabe
     * contar — o uso real é a razão de ele entrar no ciclo. Desde a T-598 a
     * licença também é espelhada e gerenciada pela Matriz (o contrato de
     * licença dele entrou na T-583).
     */
    public function alfajornada(): static
    {
        return $this->state([
            'nome' => 'AlfaJornada',
            'slug' => 'alfajornada',
            'unidade_cobranca' => 'funcionário ativo',
            'base_url' => 'https://jornada.alfasolucoes.cloud',
            'capacidades' => [
                'sincroniza', 'sincroniza_uso',
                'sincroniza_licencas', 'gerencia_licenca',
            ],
        ]);
    }

    /**
     * O AlfaHealth, ex-AlfaMed: o slug ficou `alfamed` (âncora do contrato) e
     * por isso o estado leva o nome dele. Entrou no ciclo com licença espelhada
     * e gerenciada na T-651; não mede uso nem provisiona cliente.
     */
    public function alfamed(): static
    {
        return $this->state([
            'nome' => 'AlfaHealth',
            'slug' => 'alfamed',
            'unidade_cobranca' => 'vidas agregadas',
            'base_url' => 'https://health.alfasolucoes.cloud',
            'capacidades' => ['sincroniza', 'sincroniza_licencas', 'gerencia_licenca'],
        ]);
    }

    /**
     * Um sistema de dentro de casa: existe para a tarefa apontar, e não se
     * vende. Sem categoria e sem unidade de cobrança porque não tem nem uma
     * nem outra — um interno com esses campos preenchidos passaria despercebido
     * num teste que deveria provar que ele fica fora do comercial.
     */
    public function interno(): static
    {
        return $this->state([
            'natureza' => 'interno',
            'categoria' => null,
            'unidade_cobranca' => null,
        ]);
    }

    /** Endereço e chave preenchidos — o sistema passa a ser `integravel()`. */
    public function configurado(string $token = 'chave-de-teste'): static
    {
        return $this->state(fn (array $atributos) => [
            'base_url' => $atributos['base_url'] ?? 'https://sistema.alfasolucoes.cloud',
            'token' => $token,
        ]);
    }
}
