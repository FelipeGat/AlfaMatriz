<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quem pediu a tarefa e o prazo combinado com o cliente (T-715).
     *
     * A tarefa era aberta sem dizer o que se combinou com o cliente, e a cobrança
     * vinha depois. `combinado_para` é o que foi dito a ele; `prazo` continua
     * sendo o compromisso do time, dado pela triagem. São datas diferentes de
     * propósito: uma não muda a outra.
     *
     * `pedido_por` preenchido com `combinado_para` nulo quer dizer "sem prazo
     * combinado". Os dois nulos, "ninguém perguntou": as tarefas de antes, as do
     * vigia de logs e as subtarefas. Por isso não há backfill.
     */
    public function up(): void
    {
        Schema::table('tarefas', function (Blueprint $table) {
            $table->string('pedido_por')->nullable()->after('prazo');
            $table->date('combinado_para')->nullable()->after('pedido_por');
        });
    }

    public function down(): void
    {
        Schema::table('tarefas', function (Blueprint $table) {
            $table->dropColumn(['pedido_por', 'combinado_para']);
        });
    }
};
