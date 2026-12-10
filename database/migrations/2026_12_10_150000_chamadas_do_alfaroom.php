<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * AlfaRoom, chamada (10/12/2026): voz, vídeo e tela por um link que o
     * cliente abre no navegador, sem login. Sem gravação, por decisão do dono:
     * aqui só fica QUEM falou com QUEM e QUANDO, nunca o conteúdo.
     */
    public function up(): void
    {
        Schema::create('chamadas', function (Blueprint $table) {
            $table->id();
            // O código é o link do convidado: quem o tem entra. Por isso é longo
            // e aleatório, e deixa de valer quando a chamada acaba.
            $table->string('codigo', 20)->unique();
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->nullOnDelete();
            $table->string('tipo', 20);
            $table->foreignId('criada_por_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('abrir_acesso')->default(false);
            $table->dateTime('iniciada_em')->index();
            $table->dateTime('encerrada_em')->nullable();
            $table->boolean('fim_automatico')->default(false);
            $table->timestamps();
        });

        Schema::create('chamada_participantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chamada_id')->constrained('chamadas')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nome', 60);
            $table->string('identidade', 40);
            $table->dateTime('entrou_em');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chamada_participantes');
        Schema::dropIfExists('chamadas');
    }
};
