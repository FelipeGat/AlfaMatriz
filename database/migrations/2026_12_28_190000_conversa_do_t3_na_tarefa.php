<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O link da conversa do T3 em que a tarefa está sendo feita (T-942).
     *
     * O quadro é a visão das frentes por etapa e o chat continua no T3: aqui só
     * se guarda por onde voltar a ele. Se o T3 mudar o formato do endereço, os
     * links antigos param de abrir; a conversa continua existindo.
     */
    public function up(): void
    {
        Schema::table('tarefas', function (Blueprint $table) {
            $table->string('conversa_t3')->nullable()->after('combinado_para');
        });
    }

    public function down(): void
    {
        Schema::table('tarefas', function (Blueprint $table) {
            $table->dropColumn('conversa_t3');
        });
    }
};
