<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AlfaRoom, parte 1: o acesso remoto pelo RustDesk (decisão do dono em
 * 10/12/2026, no cofre: "Plataforma interna de suporte e treinamento").
 *
 * `cliente_computadores` e não um campo na ficha: o cliente com recepção e
 * caixa tem dois números, e o dono escolheu "vários por cliente", cada um com
 * um apelido.
 *
 * `acessos_remotos` é o registro de quem acessou, qual cliente e quando. Guarda
 * cópia do número e do cliente: tirar o computador do cadastro não pode apagar
 * nem esvaziar o histórico de quem entrou nele. O fim é informado por quem
 * acessou (o RustDesk gratuito não avisa o Matriz quando a sessão termina);
 * esquecido aberto, um comando fecha e marca `fim_automatico`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cliente_computadores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained()->cascadeOnDelete();
            $table->string('apelido', 60);
            $table->string('rustdesk_id', 20)->unique();
            $table->foreignId('criado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('acessos_remotos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_computador_id')->nullable()->constrained('cliente_computadores')->nullOnDelete();
            $table->foreignId('cliente_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('apelido', 60);
            $table->string('rustdesk_id', 20);
            $table->dateTime('iniciado_em')->index();
            $table->dateTime('encerrado_em')->nullable();
            $table->boolean('fim_automatico')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acessos_remotos');
        Schema::dropIfExists('cliente_computadores');
    }
};
