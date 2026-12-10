<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A porta das chamadas do AlfaRoom (10/12/2026).
     *
     * Recurso próprio, separado do `acesso_remoto`: chamar o cliente para
     * conversar não é entrar no computador dele, e a grade precisa poder dar uma
     * sem a outra. Nasce para quem já recebeu o acesso remoto — o Administrador
     * e quem EDITA o Suporte WhatsApp —, pelo mesmo motivo: quem atende é quem
     * chama. O resto se libera na grade.
     *
     * Precisa EXISTIR em produção: o deploy roda só `migrate --force`.
     */
    public function up(): void
    {
        $id = DB::table('permissoes')->where('recurso', 'chamadas')->value('id')
            ?? DB::table('permissoes')->insertGetId([
                // Mesma descrição do `PerfilPermissaoSeeder`: é o rótulo da grade.
                'recurso' => 'chamadas',
                'descricao' => 'AlfaRoom — chamadas de voz, vídeo e tela com clientes',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $perfis = DB::table('perfil_permissao')
            ->join('permissoes', 'permissoes.id', '=', 'perfil_permissao.permissao_id')
            ->where('permissoes.recurso', 'suporte')
            ->where('perfil_permissao.editar', true)
            ->pluck('perfil_permissao.perfil_id');

        if ($admin = DB::table('perfis')->where('slug', 'admin')->value('id')) {
            $perfis->push($admin);
        }

        foreach ($perfis->unique() as $perfil) {
            // Linha que já existe foi ajustada na grade e fica como está.
            if (DB::table('perfil_permissao')->where('perfil_id', $perfil)->where('permissao_id', $id)->exists()) {
                continue;
            }

            DB::table('perfil_permissao')->insert([
                'perfil_id' => $perfil,
                'permissao_id' => $id,
                'ler' => true,
                'incluir' => true,
                'editar' => true,
                'imprimir' => false,
                'excluir' => false,
            ]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissoes')->where('recurso', 'chamadas')->value('id');

        if ($id) {
            DB::table('perfil_permissao')->where('permissao_id', $id)->delete();
            DB::table('permissoes')->where('id', $id)->delete();
        }
    }
};
