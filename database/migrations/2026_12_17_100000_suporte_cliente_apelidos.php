<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O nome que o cliente é chamado e o cadastro não tem (docs/specs/apelido-de-cliente).
     *
     * `apelido_chave` é única de propósito: o mesmo texto apontando para dois clientes deixaria a busca
     * ambígua, e o Pedro acabaria perguntando o CNPJ a quem já disse o nome certo.
     */
    public function up(): void
    {
        Schema::create('suporte_cliente_apelidos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('gestor_cliente_id')->index();
            $table->string('apelido', 120);
            $table->string('apelido_chave', 120)->unique();
            $table->string('complemento', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suporte_cliente_apelidos');
    }
};
