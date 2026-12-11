<?php

namespace Tests\Feature\Permissoes;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * O Room saiu (11/12/2026). O staging ficou com as sobras no banco; a produção
 * nunca as teve. A limpeza tem de dar certo nos dois.
 */
class RemocaoDoRoomTest extends TestCase
{
    use RefreshDatabase;

    private function migracao(): object
    {
        return require database_path('migrations/2026_12_11_120000_remover_o_room.php');
    }

    public function test_limpa_as_sobras_do_staging(): void
    {
        foreach (['cliente_computadores', 'acessos_remotos', 'chamadas', 'chamada_participantes'] as $tabela) {
            Schema::create($tabela, fn (Blueprint $t) => $t->id());
        }
        $perfil = DB::table('perfis')->insertGetId(['slug' => 'atende', 'nome' => 'Atende', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['acesso_remoto', 'chamadas'] as $recurso) {
            $id = DB::table('permissoes')->insertGetId(['recurso' => $recurso, 'descricao' => $recurso, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('perfil_permissao')->insert(['perfil_id' => $perfil, 'permissao_id' => $id, 'ler' => true]);
        }
        DB::table('migrations')->insert(['migration' => '2026_12_11_090000_salas_do_room', 'batch' => 99]);
        $outras = DB::table('permissoes')->whereNotIn('recurso', ['acesso_remoto', 'chamadas'])->count();

        $this->migracao()->up();

        foreach (['cliente_computadores', 'acessos_remotos', 'chamadas', 'chamada_participantes'] as $tabela) {
            $this->assertFalse(Schema::hasTable($tabela), $tabela);
        }
        $this->assertSame(0, DB::table('permissoes')->whereIn('recurso', ['acesso_remoto', 'chamadas'])->count());
        $this->assertSame(0, DB::table('perfil_permissao')->where('perfil_id', $perfil)->count());
        $this->assertSame($outras, DB::table('permissoes')->count());
        $this->assertFalse(DB::table('migrations')->where('migration', '2026_12_11_090000_salas_do_room')->exists());
    }

    public function test_sem_sobras_como_na_producao_nao_faz_nada(): void
    {
        $antes = DB::table('permissoes')->count();

        $this->migracao()->up();

        $this->assertSame($antes, DB::table('permissoes')->count());
    }
}
