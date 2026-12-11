<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O Room (antes AlfaRoom: acesso remoto pelo RustDesk e salas de voz/vídeo) saiu
     * do sistema — decisão do dono em 11/12/2026: "não vai mais ter room".
     *
     * Ele só chegou ao staging (branch Rossini), nunca à produção. Os commits foram
     * revertidos, mas o banco do staging ficou com as tabelas, as permissões e as
     * linhas das migrações que já não existem. Esta limpa o que houver; na produção
     * não acha nada e não faz nada.
     */
    public function up(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['chamada_participantes', 'chamadas', 'acessos_remotos', 'cliente_computadores'] as $tabela) {
            Schema::dropIfExists($tabela);
        }
        Schema::enableForeignKeyConstraints();

        $ids = DB::table('permissoes')->whereIn('recurso', ['acesso_remoto', 'chamadas'])->pluck('id');
        DB::table('perfil_permissao')->whereIn('permissao_id', $ids)->delete();
        DB::table('permissoes')->whereIn('id', $ids)->delete();

        DB::table('notificacoes')->where('tipo', 'room')->delete();

        DB::table('migrations')->whereIn('migration', [
            '2026_12_10_120000_acesso_remoto_do_alfaroom',
            '2026_12_10_120100_permissao_do_acesso_remoto',
            '2026_12_10_150000_chamadas_do_alfaroom',
            '2026_12_10_150100_permissao_das_chamadas',
            '2026_12_11_090000_salas_do_room',
        ])->delete();
    }

    /** Sem volta: o recurso saiu inteiro, e voltar com ele é reverter esta limpeza e os commits. */
    public function down(): void
    {
        //
    }
};
