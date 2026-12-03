<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Envio iniciado pela equipe (docs/specs/envio-iniciado-pela-equipe, 03/12/2026): a Meta só deixa abrir
     * conversa com modelo aprovado, e só com quem consentiu. O consentimento é da CONVERSA (um telefone) e
     * guarda quando e de onde veio, para a equipe poder provar; o nome do modelo fica na mensagem enviada, e
     * "quem iniciou" reaproveita `autor_id`. Só acrescenta: conversa antiga fica sem consentimento, e é isso
     * mesmo — sem registro, o envio iniciado por nós é recusado.
     */
    public function up(): void
    {
        Schema::table('suporte_conversas', function (Blueprint $table) {
            $table->timestamp('consentimento_em')->nullable()->after('alerta_hora_em');
            $table->string('consentimento_origem', 160)->nullable()->after('consentimento_em');
        });

        Schema::table('suporte_mensagens', function (Blueprint $table) {
            $table->string('modelo', 120)->nullable()->after('tipo');
        });
    }

    public function down(): void
    {
        Schema::table('suporte_mensagens', function (Blueprint $table) {
            $table->dropColumn('modelo');
        });

        Schema::table('suporte_conversas', function (Blueprint $table) {
            $table->dropColumn(['consentimento_em', 'consentimento_origem']);
        });
    }
};
