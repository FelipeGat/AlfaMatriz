<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O vídeo pedido por alguém da equipe (docs/specs/pedro-tutoriais-em-video, FR-023, Felipe em 26/12/2026).
     *
     * A marca fica no envio, e não sai da conversa na hora de ler: quem é da casa é decidido pela lista de
     * acesso interno, que muda, e o envio de ontem continua sendo da equipe. Ela separa o que resolve para
     * o cliente (SC-006) do que a equipe pediu para conferir, e diz à máquina que o tutorial "aguardando
     * versão do app" também pode sair.
     */
    public function up(): void
    {
        Schema::table('suporte_tutorial_envios', function (Blueprint $table) {
            $table->boolean('da_casa')->default(false)->after('a_pedido');
        });
    }

    public function down(): void
    {
        Schema::table('suporte_tutorial_envios', function (Blueprint $table) {
            $table->dropColumn('da_casa');
        });
    }
};
