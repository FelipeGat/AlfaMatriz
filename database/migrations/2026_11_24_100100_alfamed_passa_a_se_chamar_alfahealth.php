<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * O AlfaMed passa a se chamar AlfaHealth no cadastro (decisão do dono em
 * 24/11/2026, na T-651).
 *
 * O motivo imediato é o changelog: `RegistroDeAtualizacoes::sistema()` acha o
 * sistema pelo nome do cabeçalho ou pelo slug desse nome, e "AlfaHealth" não
 * casa com nenhum dos dois — o registro da T-641 na aba Atualizações voltou 422.
 * O changelog do AlfaHealth só sai depois desta tarefa em produção, então a
 * troca vem no mesmo deploy, por migração, e vale igual no staging.
 *
 * O slug continua `alfamed`: é a âncora das origens externas, das capacidades
 * e do envelope do contrato (`"sistema":"alfamed"`), e trocá-lo quebraria a
 * sincronização. Só se troca o nome se ele ainda for o antigo — um nome posto
 * à mão pela tela não é sobrescrito, e o down() só desfaz o que é dele.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sistemas')->where('slug', 'alfamed')->where('nome', 'AlfaMed')->update(['nome' => 'AlfaHealth']);
    }

    public function down(): void
    {
        DB::table('sistemas')->where('slug', 'alfamed')->where('nome', 'AlfaHealth')->update(['nome' => 'AlfaMed']);
    }
};
