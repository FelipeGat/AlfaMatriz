<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Qual espera já gerou o aviso de "mais de 1 hora sem resposta" (Felipe, 30/11/2026): guarda a hora da
     * mensagem do cliente avisada. Quando ele volta a escrever, a hora muda e o aviso pode sair de novo,
     * sem precisar zerar nada nem repetir a cada rodada.
     */
    public function up(): void
    {
        Schema::table('suporte_conversas', function (Blueprint $table) {
            $table->timestamp('alerta_hora_em')->nullable()->after('fila_lembrada_em');
        });
    }

    public function down(): void
    {
        Schema::table('suporte_conversas', function (Blueprint $table) {
            $table->dropColumn('alerta_hora_em');
        });
    }
};
