<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A porta do acesso remoto do AlfaRoom (10/12/2026).
     *
     * Recurso próprio, por escolha do dono, e não o `suporte`: entrar no
     * computador do cliente é mais do que ler conversa de WhatsApp, e a grade
     * precisa poder separar as duas coisas.
     *
     * Nasce para o Administrador e para quem já EDITA o Suporte WhatsApp (quem
     * atende é quem acessa). Só ler, nesses perfis, não leva: quem só olha as
     * conversas não ganha a porta do computador do cliente. O resto se libera
     * na grade, de propósito.
     *
     * A permissão precisa EXISTIR em produção: o deploy roda só
     * `migrate --force`, e sem esta migração o item do menu nem apareceria.
     */
    public function up(): void
    {
        $id = DB::table('permissoes')->where('recurso', 'acesso_remoto')->value('id')
            ?? DB::table('permissoes')->insertGetId([
                // Mesma descrição do `PerfilPermissaoSeeder`: é o rótulo da grade.
                'recurso' => 'acesso_remoto',
                'descricao' => 'AlfaRoom — acesso remoto aos computadores dos clientes (RustDesk)',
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
                'excluir' => true,
            ]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissoes')->where('recurso', 'acesso_remoto')->value('id');

        if ($id) {
            DB::table('perfil_permissao')->where('permissao_id', $id)->delete();
            DB::table('permissoes')->where('id', $id)->delete();
        }
    }
};
