<?php

namespace Tests\Feature\TarefasDesenvolvimento;

use App\Models\Revenda;
use App\Models\Tarefa;
use App\Models\TarefaComentario;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Comentários da tarefa: a conversa que o título e o resumo não cabem.
 *
 * O comentário não tem envio próprio — ele é mais um campo do formulário da
 * tarefa e é publicado pelo mesmo Salvar (T-085). Apagar continua sendo
 * caminho próprio: é destrutivo, e não pode ir de carona no salvar.
 */
class ComentariosTarefaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * O envio do modal de edição: o cadastro da tarefa mais, quando há, o
     * comentário novo.
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function envioDoModal(Tarefa $tarefa, array $extra = []): array
    {
        return array_merge([
            'titulo' => $tarefa->titulo,
            'prioridade' => $tarefa->prioridade,
        ], $extra);
    }

    /**
     * @spec:AC-134 O comentário é publicado junto com o Salvar da tarefa, com
     * autor e data, e passa a aparecer nela.
     */
    public function test_comentario_e_publicado_junto_com_o_salvar_da_tarefa(): void
    {
        $autor = User::factory()->create(['name' => 'Marina']);
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $autor->id,
            'status' => 'em_desenvolvimento',
            'prioridade' => 'media',
        ]);

        $resposta = $this->actingAs($autor)->put(route('tarefas.update', $tarefa), $this->envioDoModal($tarefa, [
            'titulo' => 'Corrigir boleto vencido',
            'prioridade' => 'alta',
            'comentario' => 'O cliente confirmou que o erro só acontece no boleto vencido.',
        ]));

        $resposta->assertRedirect(route('tarefas.index'));

        // Um envio, duas coisas: o cadastro mudou E o comentário entrou.
        $tarefa->refresh();
        $this->assertSame('Corrigir boleto vencido', $tarefa->titulo);
        $this->assertSame('alta', $tarefa->prioridade);
        $this->assertDatabaseHas('tarefa_comentarios', [
            'tarefa_id' => $tarefa->id,
            'autor_id' => $autor->id,
            'corpo' => 'O cliente confirmou que o erro só acontece no boleto vencido.',
        ]);

        // O selo do card é o único aviso de que existe conversa lá dentro, e é
        // no quadro que ele fica. A conversa em si vive no chat do canto (T-715),
        // que lê esta mesma tabela.
        $this->actingAs($autor)->get(route('tarefas.index'))
            ->assertOk()
            ->assertSee('1 comentário');

        $chat = $this->actingAs($autor)->getJson(route('chat.conversa', $tarefa))->assertOk();
        $this->assertSame(
            ['O cliente confirmou que o erro só acontece no boleto vencido.'],
            array_column($chat->json('mensagens'), 'corpo'),
        );
        $this->assertSame('Marina', $chat->json('mensagens.0.autor'));
    }

    /**
     * @spec:AC-134 Campo em branco não publica nada: quem abriu o modal só
     * para trocar o responsável não ganha um comentário vazio na tarefa.
     */
    /**
     * Comentar tem BOTÃO próprio, e ele publica só o comentário.
     *
     * O campo se chamava "Novo comentário" e o único botão ao lado dizia
     * "Perguntar" — para só comentar era preciso apertar "Salvar", no rodapé do
     * modal, que é o botão que grava título e prioridade. A ação mais comum da
     * conversa não tinha botão; a mais rara tinha.
     */
    public function test_comentar_tem_botao_proprio_e_publica_so_o_comentario(): void
    {
        $usuario = User::factory()->create();
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $usuario->id, 'titulo' => 'Título de antes']);

        $this->actingAs($usuario)->post(route('tarefas.comentarios.store', $tarefa), [
            'corpo' => 'O cliente ligou de novo.',
        ])->assertSessionMissing('erro');

        $this->assertSame('O cliente ligou de novo.', $tarefa->comentarios()->sole()->corpo);
        $this->assertSame($usuario->id, $tarefa->comentarios()->sole()->autor_id);

        // Publicar não é salvar: os campos da tarefa não vão junto.
        $this->assertSame('Título de antes', $tarefa->fresh()->titulo);

        // E a mesma trava de reenvio do Salvar (AC-137).
        $this->actingAs($usuario)->post(route('tarefas.comentarios.store', $tarefa), [
            'corpo' => 'O cliente ligou de novo.',
        ]);

        $this->assertSame(1, $tarefa->comentarios()->count(), 'Duplo clique não publica duas vezes.');
    }

    /** Em branco não publica, como o campo do Salvar. */
    public function test_comentar_em_branco_e_recusado(): void
    {
        $usuario = User::factory()->create();
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $usuario->id]);

        $this->actingAs($usuario)->post(route('tarefas.comentarios.store', $tarefa), ['corpo' => '  '])
            ->assertSessionHasErrors('corpo');

        $this->assertSame(0, $tarefa->comentarios()->count());
    }

    /**
     * O botão Comentar aparece SEMPRE; o Perguntar, só onde há vez a passar.
     *
     * Quem já deve a resposta responde pela tarja, e não abre rodada nova — mas
     * continua podendo comentar, que era o estado em que a tela antes só dizia
     * "entra na tarefa quando você salvar".
     */
    public function test_comentar_aparece_sempre_e_perguntar_so_quando_ha_vez_a_passar(): void
    {
        $dev = User::factory()->create();
        $revisor = User::factory()->create();

        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $revisor->id, 'responsavel_id' => $dev->id, 'status' => 'em_revisao',
        ]);

        // No chat, "perguntar" é a caixa "preciso de resposta de [pessoa]": ela
        // se oferece a quem pode (`pode_perguntar`) e a pessoa vem na lista.
        $chat = $this->actingAs($dev)->getJson(route('chat.conversa', $tarefa))->assertOk();
        $this->assertTrue($chat->json('pode_perguntar'));
        $this->assertFalse($chat->json('tarefa.espera_voce'));
        $this->assertContains($revisor->id, array_column($chat->json('pessoas'), 'id'));

        // Agora a bola está com o dev: ele responde (a tela vira "Responder"),
        // mas escrever continua liberado.
        $tarefa->forceFill([
            'pergunta_de_id' => $revisor->id,
            'pergunta_para_id' => $dev->id,
            'pergunta_em' => now(),
        ])->save();

        $chat = $this->actingAs($dev)->getJson(route('chat.conversa', $tarefa->fresh()))->assertOk();
        $this->assertTrue($chat->json('tarefa.espera_voce'));
        $this->assertFalse($chat->json('tarefa.somente_leitura'));
        $this->actingAs($dev)->postJson(route('chat.enviar', $tarefa), ['corpo' => 'Vou ver agora.'])->assertCreated();
    }

    public function test_salvar_sem_comentario_nao_publica_nada(): void
    {
        $usuario = User::factory()->create();
        $responsavel = User::factory()->create();
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $usuario->id]);

        $this->actingAs($usuario)
            ->put(route('tarefas.update', $tarefa), $this->envioDoModal($tarefa, [
                'responsavel_id' => $responsavel->id,
                'comentario' => '',
            ]))
            ->assertRedirect(route('tarefas.index'));

        // Espaço em branco também não é comentário.
        $this->actingAs($usuario)
            ->put(route('tarefas.update', $tarefa), $this->envioDoModal($tarefa, ['comentario' => "  \n "]))
            ->assertRedirect(route('tarefas.index'));

        $this->assertSame($responsavel->id, $tarefa->fresh()->responsavel_id);
        $this->assertSame(0, $tarefa->comentarios()->count());
    }

    /**
     * @spec:AC-134 Clique duplo no Salvar não publica o comentário duas vezes
     * — nem quando o botão que se tranca não chega a rodar.
     */
    public function test_clique_duplo_no_salvar_nao_duplica_o_comentario(): void
    {
        $autor = User::factory()->create();
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $autor->id,
            'status' => 'em_desenvolvimento',
        ]);

        $envio = $this->envioDoModal($tarefa, ['comentario' => 'O cliente ligou de novo hoje.']);

        $this->actingAs($autor)->put(route('tarefas.update', $tarefa), $envio);
        $this->actingAs($autor)->put(route('tarefas.update', $tarefa), $envio);

        $this->assertSame(1, $tarefa->comentarios()->count());

        // A trava é uma janela, não uma mordaça: passado o acidente, a mesma
        // frase volta a ser publicável.
        $this->travel(2)->minutes();
        $this->actingAs($autor)->put(route('tarefas.update', $tarefa), $envio);
        $this->assertSame(2, $tarefa->comentarios()->count());
        $this->travelBack();
    }

    /**
     * @spec:AC-134 A trava do reenvio é estreita: outro texto no mesmo minuto
     * é comentário de verdade e entra.
     */
    public function test_comentario_diferente_no_mesmo_minuto_continua_entrando(): void
    {
        $autor = User::factory()->create();
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $autor->id]);

        $this->actingAs($autor)->put(
            route('tarefas.update', $tarefa),
            $this->envioDoModal($tarefa, ['comentario' => 'Primeiro ponto.']),
        );
        $this->actingAs($autor)->put(
            route('tarefas.update', $tarefa),
            $this->envioDoModal($tarefa, ['comentario' => 'Segundo ponto, logo em seguida.']),
        );

        $this->assertSame(2, $tarefa->comentarios()->count());
    }

    /**
     * @spec:AC-135 O comentário é texto puro: o que se digita é o que fica
     * gravado, sem nenhuma marcação interpretada — o traço continua traço.
     */
    public function test_comentario_e_guardado_e_exibido_como_texto_puro(): void
    {
        $usuario = User::factory()->create();
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $usuario->id,
            'status' => 'em_desenvolvimento',
        ]);

        $corpo = "Falta fechar:\n- ajustar o filtro\n1. subir o banco";

        $this->actingAs($usuario)->put(
            route('tarefas.update', $tarefa),
            $this->envioDoModal($tarefa, ['comentario' => $corpo]),
        );

        $this->assertSame($corpo, TarefaComentario::first()->corpo);

        // O chat devolve o corpo exatamente como foi digitado.
        $chat = $this->actingAs($usuario)->getJson(route('chat.conversa', $tarefa))->assertOk();
        $this->assertSame($corpo, $chat->json('mensagens.0.corpo'));
    }

    /**
     * @spec:AC-135 HTML digitado no campo chega à tela como texto: o corpo sai
     * pelo escape normal do Blade, sem nenhuma conversão pelo caminho.
     */
    public function test_html_digitado_no_comentario_nao_vira_html(): void
    {
        $usuario = User::factory()->create();
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $usuario->id,
            'status' => 'em_desenvolvimento',
        ]);

        $this->actingAs($usuario)->put(
            route('tarefas.update', $tarefa),
            $this->envioDoModal($tarefa, ['comentario' => '<script>alert(1)</script> confere isto']),
        );

        // O JSON leva o texto cru; quem o escapa é a tela, que o pinta com
        // `x-text` e nunca com `x-html`. As duas pontas são conferidas.
        $chat = $this->actingAs($usuario)->getJson(route('chat.conversa', $tarefa))->assertOk();
        $this->assertSame('<script>alert(1)</script> confere isto', $chat->json('mensagens.0.corpo'));

        $tela = file_get_contents(resource_path('views/layouts/chat.blade.php'));
        $this->assertStringNotContainsString('x-html', $tela, 'O chat não pode pintar mensagem como HTML.');
        $this->assertStringContainsString('x-text', $tela);
    }

    /**
     * @spec:AC-136 Só o autor apaga o próprio comentário, e apagar é envio
     * próprio: o botão do lixo aponta para um formulário FORA do formulário da
     * tarefa, senão o clique publicaria o comentário que estivesse escrito.
     */
    public function test_apenas_o_autor_apaga_o_proprio_comentario(): void
    {
        $autor = User::factory()->create();
        $outro = User::factory()->create();
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $autor->id,
            'status' => 'em_desenvolvimento',
        ]);

        $comentario = $tarefa->comentarios()->create([
            'autor_id' => $autor->id,
            'corpo' => 'Anotação com erro de digitação.',
        ]);

        // A porta do chat (T-715) e a da tela antiga seguem a mesma regra.
        $this->actingAs($outro)
            ->delete(route('tarefas.comentarios.destroy', $comentario))
            ->assertForbidden();
        $this->actingAs($outro)
            ->deleteJson(route('chat.apagar', $comentario))
            ->assertForbidden();
        $this->assertDatabaseHas('tarefa_comentarios', ['id' => $comentario->id]);

        // No chat, apagar devolve JSON: o campo e a lista se atualizam sem recarregar.
        $this->actingAs($autor)->deleteJson(route('chat.apagar', $comentario))->assertOk();
        $this->assertDatabaseMissing('tarefa_comentarios', ['id' => $comentario->id]);

        // O caminho antigo continua valendo (a Central e o MCP não mudam).
        $segundo = $tarefa->comentarios()->create(['autor_id' => $autor->id, 'corpo' => 'Outra.']);
        $remocao = $this->actingAs($autor)->delete(route('tarefas.comentarios.destroy', $segundo));
        $remocao->assertRedirect();
        $remocao->assertSessionHas('tarefa-aberta', $tarefa->id);
        $this->assertDatabaseMissing('tarefa_comentarios', ['id' => $segundo->id]);
    }

    /** Tarefa encerrada é só leitura: o chat também recusa corrigir e apagar. */
    public function test_chat_nao_corrige_nem_apaga_em_tarefa_encerrada(): void
    {
        $autor = User::factory()->create();
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $autor->id, 'status' => 'concluida']);
        $comentario = $tarefa->comentarios()->create(['autor_id' => $autor->id, 'corpo' => 'Antiga.']);

        $this->actingAs($autor)->putJson(route('chat.corrigir', $comentario), ['corpo' => 'Nova.'])->assertStatus(422);
        $this->actingAs($autor)->deleteJson(route('chat.apagar', $comentario))->assertStatus(422);

        $this->assertSame('Antiga.', $comentario->fresh()->corpo);
    }

    /**
     * @spec:AC-138 O autor corrige o próprio comentário, e a correção fica
     * dita na tela — sem perder a data original nem o lugar na conversa.
     */
    public function test_autor_corrige_o_proprio_comentario_e_a_correcao_fica_dita(): void
    {
        $autor = User::factory()->create();
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $autor->id,
            'status' => 'em_desenvolvimento',
        ]);

        $comentario = $tarefa->comentarios()->create([
            'autor_id' => $autor->id,
            'corpo' => 'O erro acontece no boleto vencido.',
        ]);

        // Pelo chat (T-715): corrigir devolve JSON e a mensagem sai marcada.
        $this->actingAs($autor)->putJson(route('chat.corrigir', $comentario), [
            'corpo' => 'O erro acontece só no boleto vencido.',
        ])->assertOk();
        $this->assertNotNull($comentario->fresh()->editado_em);

        $chat = $this->actingAs($autor)->getJson(route('chat.conversa', $tarefa))->assertOk();
        $this->assertTrue($chat->json('mensagens.0.editada'));
        $this->assertSame($comentario->created_at->toIso8601String(), $chat->json('mensagens.0.quando'));

        $comentario->forceFill(['corpo' => 'O erro acontece no boleto vencido.', 'editado_em' => null])->saveQuietly();

        $resposta = $this->actingAs($autor)->put(route('tarefas.comentarios.update', $comentario), [
            'corpo' => 'O erro acontece no boleto vencido E no cancelado.',
        ]);

        $resposta->assertRedirect();
        // Corrigir é feito no meio da leitura: o modal volta aberto.
        $resposta->assertSessionHas('tarefa-aberta', $tarefa->id);

        $comentario->refresh();
        $this->assertSame('O erro acontece no boleto vencido E no cancelado.', $comentario->corpo);
        $this->assertNotNull($comentario->editado_em);

        $chat = $this->actingAs($autor)->getJson(route('chat.conversa', $tarefa))->assertOk();
        $this->assertSame('O erro acontece no boleto vencido E no cancelado.', $chat->json('mensagens.0.corpo'));
        $this->assertTrue($chat->json('mensagens.0.editada'));
        // A data original fica: corrigir não reposiciona a frase na conversa.
        $this->assertSame($comentario->created_at->toIso8601String(), $chat->json('mensagens.0.quando'));
    }

    /**
     * @spec:AC-138 Corrigir o comentário alheio é recusado, e corrigir para
     * texto vazio também — quem quis apagar tem o botão de apagar.
     */
    public function test_comentario_alheio_e_correcao_vazia_sao_recusados(): void
    {
        $autor = User::factory()->create();
        $outro = User::factory()->create();
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $autor->id]);

        $comentario = $tarefa->comentarios()->create([
            'autor_id' => $autor->id,
            'corpo' => 'Texto original.',
        ]);

        $this->actingAs($outro)
            ->put(route('tarefas.comentarios.update', $comentario), ['corpo' => 'Reescrita alheia'])
            ->assertForbidden();

        $this->actingAs($autor)
            ->put(route('tarefas.comentarios.update', $comentario), ['corpo' => '   '])
            ->assertSessionHasErrors('corpo');

        $comentario->refresh();
        $this->assertSame('Texto original.', $comentario->corpo);
        $this->assertNull($comentario->editado_em);
    }

    /**
     * @spec:AC-136 A conversa da tarefa encerrada continua legível no
     * histórico — e só legível: lá não há campo de comentário.
     */
    public function test_historico_mostra_a_conversa_sem_campo_de_escrever(): void
    {
        $usuario = User::factory()->create();
        $tarefa = Tarefa::factory()->create([
            'criado_por_id' => $usuario->id,
            'status' => 'cancelada',
        ]);

        $tarefa->comentarios()->create([
            'autor_id' => $usuario->id,
            'corpo' => 'Cancelada porque o cliente desistiu do módulo.',
        ]);

        $historico = $this->actingAs($usuario)->get(route('tarefas.historico'));

        $historico->assertOk();
        $historico->assertSee('Cancelada porque o cliente desistiu do módulo.');
        $historico->assertDontSee('name="comentario"', escape: false);
        // Nem campo de escrever, nem correção: auditoria é leitura.
        $historico->assertDontSee('editar-comentario-', escape: false);
    }

    /**
     * @spec:AC-095 O bloqueio por escopo de revenda vale também para a
     * conversa — a porta nova não pode ser a única sem tranca.
     */
    public function test_usuario_de_revenda_nao_comenta_nem_apaga(): void
    {
        $revenda = Revenda::create(['nome' => 'Alpha Rev', 'ativo' => true]);
        $daMatriz = User::factory()->create();
        $daRevenda = User::factory()->create(['revenda_id' => $revenda->id]);
        $tarefa = Tarefa::factory()->create(['criado_por_id' => $daMatriz->id]);

        $comentario = $tarefa->comentarios()->create([
            'autor_id' => $daMatriz->id,
            'corpo' => 'Conversa interna da matriz.',
        ]);

        $this->actingAs($daRevenda)
            ->put(route('tarefas.update', $tarefa), $this->envioDoModal($tarefa, [
                'comentario' => 'Tentativa de comentário',
            ]))
            ->assertForbidden();
        $this->assertDatabaseMissing('tarefa_comentarios', ['corpo' => 'Tentativa de comentário']);

        $this->actingAs($daRevenda)
            ->put(route('tarefas.comentarios.update', $comentario), ['corpo' => 'Reescrita por revenda'])
            ->assertForbidden();

        $this->actingAs($daRevenda)
            ->delete(route('tarefas.comentarios.destroy', $comentario))
            ->assertForbidden();

        $this->assertDatabaseHas('tarefa_comentarios', [
            'id' => $comentario->id,
            'corpo' => 'Conversa interna da matriz.',
        ]);
    }
}
