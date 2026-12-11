<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Qual tutorial a pessoa já viu (T-715).
     *
     * Na conta, e não no navegador: "uma vez por pessoa" precisa valer também no
     * celular dela, e o Safari apaga o que o site guarda depois de 7 dias.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tutorial_visto', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('tutorial_visto');
        });
    }
};
