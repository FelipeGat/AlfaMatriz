<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Room, segunda rodada (dono, 10/12/2026): "quando a pessoa aceita o
     * convite não dá para saber se já entrou ou não", mais salas de áudio,
     * treinamento e reunião, e o nome Room no lugar de AlfaRoom.
     *
     * - `fixa`: as salas da equipe, sempre abertas (Reunião e Áudio). Nascem
     *   sob demanda no primeiro acesso (`Chamada::fixa`), e não aqui: precisam
     *   de quem as criou, e uma linha semeada em produção sem dono seria a
     *   única exceção da tabela.
     * - `recado`: o "já vou" de quem atende para o cliente que está esperando.
     * - `visto_em`/`saiu_em`/`chave`: a presença. O navegador de cada um avisa
     *   a cada 20 s que continua na sala; quem para de avisar saiu. A `chave`
     *   (só o hash) é o que deixa o cliente, sem login, falar da própria entrada.
     * - `atendimento` vira `suporte`, o nome novo do tipo.
     */
    public function up(): void
    {
        Schema::table('chamadas', function (Blueprint $table) {
            $table->string('fixa', 20)->nullable()->unique();
            $table->string('recado', 160)->nullable();
            $table->dateTime('recado_em')->nullable();
        });

        Schema::table('chamada_participantes', function (Blueprint $table) {
            $table->string('chave', 64)->nullable();
            $table->dateTime('visto_em')->nullable()->index();
            $table->dateTime('saiu_em')->nullable();
        });

        DB::table('chamadas')->where('tipo', 'atendimento')->update(['tipo' => 'suporte']);

        // Os rótulos da grade de perfis acompanham o nome novo (os mesmos do seeder).
        DB::table('permissoes')->where('recurso', 'chamadas')
            ->update(['descricao' => 'Room — salas de voz, vídeo e tela, com clientes e da equipe']);
        DB::table('permissoes')->where('recurso', 'acesso_remoto')
            ->update(['descricao' => 'Room — acesso remoto aos computadores dos clientes (RustDesk)']);
    }

    public function down(): void
    {
        DB::table('permissoes')->where('recurso', 'chamadas')
            ->update(['descricao' => 'AlfaRoom — chamadas de voz, vídeo e tela com clientes']);
        DB::table('permissoes')->where('recurso', 'acesso_remoto')
            ->update(['descricao' => 'AlfaRoom — acesso remoto aos computadores dos clientes (RustDesk)']);
        DB::table('chamadas')->where('tipo', 'suporte')->update(['tipo' => 'atendimento']);
        DB::table('chamadas')->whereNotNull('fixa')->delete();

        Schema::table('chamada_participantes', function (Blueprint $table) {
            $table->dropIndex(['visto_em']);
            $table->dropColumn(['chave', 'visto_em', 'saiu_em']);
        });

        Schema::table('chamadas', function (Blueprint $table) {
            $table->dropUnique(['fixa']);
            $table->dropColumn(['fixa', 'recado', 'recado_em']);
        });
    }
};
