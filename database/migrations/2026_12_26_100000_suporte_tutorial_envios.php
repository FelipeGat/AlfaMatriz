<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cada vídeo tutorial que o Pedro decidiu mandar numa conversa (docs/specs/pedro-tutoriais-em-video, FR-011).
     *
     * O vídeo não fica aqui: ele é lido na hora da pasta do OneDrive pela máquina do Pedro e passa pelo
     * Matriz e pelo Gestor sem ser gravado (FR-017, FR-022, decisão do Felipe em 26/12/2026). O que fica é
     * o registro: o tutorial na hora da escolha, o resultado do envio e o desfecho. O "sem retorno" não é
     * coluna: sai da avaliação do atendimento depois do envio (data-model.md).
     */
    public function up(): void
    {
        Schema::create('suporte_tutorial_envios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversa_id')->constrained('suporte_conversas', 'id', 'sup_tut_conversa_fk')->cascadeOnDelete();
            $table->foreignId('pedido_id')->nullable()->constrained('suporte_pedidos', 'id', 'sup_tut_pedido_fk')->nullOnDelete();
            $table->foreignId('abertura_id')->nullable()->constrained('suporte_gestor_aberturas', 'id', 'sup_tut_abertura_fk')->nullOnDelete();
            $table->string('sistema', 40);
            $table->string('codigo', 20);
            $table->string('titulo', 160);
            $table->string('status_no_catalogo', 30);
            $table->boolean('a_pedido')->default(false);
            $table->string('situacao', 20)->default('pendente');
            $table->string('motivo', 255)->nullable();
            $table->string('maquina', 64)->nullable();
            $table->timestamp('reservado_em')->nullable();
            $table->timestamp('enviado_em')->nullable();
            $table->foreignId('mensagem_id')->nullable()->constrained('suporte_mensagens', 'id', 'sup_tut_mensagem_fk')->nullOnDelete();
            $table->string('desfecho', 20)->nullable();
            $table->timestamp('desfecho_em')->nullable();
            $table->timestamps();
            // A fila da máquina, o "já enviado neste atendimento" (FR-009) e o relatório por tutorial (SC-006).
            $table->index(['situacao', 'id'], 'sup_tut_fila_idx');
            $table->index(['conversa_id', 'codigo'], 'sup_tut_conversa_codigo_idx');
            $table->index(['codigo', 'situacao'], 'sup_tut_codigo_situacao_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suporte_tutorial_envios');
    }
};
