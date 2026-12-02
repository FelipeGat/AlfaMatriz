<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat da tarefa (T-715): até onde cada pessoa recebeu e leu cada conversa, e
 * quando foi vista pela última vez.
 *
 * As mensagens NÃO ganham tabela: o chat lê `tarefa_comentarios`, a mesma de
 * hoje, e por isso nada se copia nem se perde. Aqui só entra o que o comentário
 * não sabe dizer — para quem já chegou e quem já leu.
 *
 * Um marcador por (pessoa, tarefa) em vez de uma linha por mensagem e
 * destinatário: o tique do WhatsApp só precisa saber "leu até qual", e a tabela
 * cresceria com cada mensagem para guardar a mesma informação.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_leituras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tarefa_id')->constrained()->cascadeOnDelete();
            // Maior id de comentário que o chat desta pessoa já recebeu (tique
            // duplo) e já mostrou com a conversa aberta (tique azul).
            $table->unsignedBigInteger('entregue_ate_id')->default(0);
            $table->unsignedBigInteger('lido_ate_id')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'tarefa_id']);
        });

        // Presença: a última vez que o chat desta pessoa falou com o servidor.
        // Coluna própria, e não `updated_at`, que mudaria a cada batida.
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('visto_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('visto_em');
        });

        Schema::dropIfExists('chat_leituras');
    }
};
