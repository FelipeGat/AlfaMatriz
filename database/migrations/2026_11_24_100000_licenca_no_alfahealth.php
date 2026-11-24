<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O AlfaHealth passa a entrar no ciclo e ter a licença espelhada e gerenciada
 * pela Matriz (T-651), no molde do AlfaJornada (T-598).
 *
 * O slug continua `alfamed` mesmo depois de o nome virar AlfaHealth (migração
 * seguinte): é a âncora do contrato, então a migração procura por ele.
 *
 * Ao contrário do Jornada, que já media uso, aqui o sistema não tinha capacidade
 * nenhuma — então entra também o `sincroniza`, sem o qual o ciclo horário nem o
 * enxerga. Sem `sincroniza_licencas` o `licenca_id_externo` nunca chega, e sem
 * ele não há o que suspender (o que se viu na NONA LU, na T-598).
 *
 * Endereço e chave NÃO vão aqui: a chave se põe pela tela de Produtos, e um
 * endereço de produção gravado por migração iria também para o staging, que
 * tem o próprio AlfaHealth. Sem os dois, o ciclo pula o sistema em silêncio
 * (`ContratoMatriz::configurado`) — ligar antes da API do outro lado estar no
 * ar não gera erro, só deixa tudo pronto.
 *
 * Mesmo array_unique/array_diff das migrações de 31/08 e da T-598: rodar sobre
 * um banco em que alguém já ligou à mão não duplica, e o down() só tira o que
 * é dela.
 */
return new class extends Migration
{
    private const CAPACIDADES = ['sincroniza', 'sincroniza_licencas', 'gerencia_licenca'];

    public function up(): void
    {
        $this->ajustar('alfamed', fn (array $caps) => array_values(array_unique([...$caps, ...self::CAPACIDADES])));
    }

    public function down(): void
    {
        $this->ajustar('alfamed', fn (array $caps) => array_values(array_diff($caps, self::CAPACIDADES)));
    }

    private function ajustar(string $slug, callable $transformar): void
    {
        $linha = DB::table('sistemas')->where('slug', $slug)->first(['id', 'capacidades']);

        if ($linha === null) {
            return;
        }

        DB::table('sistemas')->where('id', $linha->id)->update([
            'capacidades' => json_encode($transformar(json_decode($linha->capacidades ?? '[]', true) ?: [])),
        ]);
    }
};
