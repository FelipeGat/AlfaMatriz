<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Adicionar pessoa" no chat da tarefa (T-715): quem foi chamado para opinar sem
 * ser o perguntado, nem o responsável, nem quem abriu.
 *
 * Tabela própria, e não campo na tarefa: a lista cresce por conversa e cada
 * linha guarda quem chamou, para saber de onde veio a pessoa. Nova migração de
 * propósito — a do chat já foi publicada e não se reescreve.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_participantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tarefa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('adicionado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tarefa_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_participantes');
    }
};
