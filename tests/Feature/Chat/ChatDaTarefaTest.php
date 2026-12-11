<?php

namespace Tests\Feature\Chat;

use App\Models\ChatLeitura;
use App\Models\Tarefa;
use App\Models\TarefaComentario;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * O chat do canto (T-715): uma conversa por tarefa, sobre a mesma tabela de
 * comentários, com quem participa, quem leu e a regra de pergunta e resposta.
 */
class ChatDaTarefaTest extends TestCase
{
    use RefreshDatabase;

    private function tarefa(User $abriu, ?User $responsavel = null): Tarefa
    {
        return Tarefa::factory()->create([
            'criado_por_id' => $abriu->id,
            'responsavel_id' => $responsavel?->id,
            'status' => 'em_desenvolvimento',
        ]);
    }

    private function escrever(Tarefa $t, User $autor, string $corpo, ?Carbon $quando = null): TarefaComentario
    {
        $c = TarefaComentario::create([
            'tarefa_id' => $t->id,
            'autor_id' => $autor->id,
            'corpo' => $corpo,
        ]);

        // A data não é preenchível em massa: o histórico antigo se simula depois.
        if ($quando) {
            $c->forceFill(['created_at' => $quando])->saveQuietly();
        }

        return $c;
    }

    public function test_mensagens_vem_em_ordem_e_so_para_quem_participa(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $de_fora = User::factory()->membro()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'primeira');
        $this->escrever($t, $bia, 'segunda');

        $resposta = $this->actingAs($bia)->getJson(route('chat.conversa', $t))->assertOk();
        $this->assertSame(['primeira', 'segunda'], array_column($resposta->json('mensagens'), 'corpo'));

        $this->actingAs($de_fora)->getJson(route('chat.conversa', $t))->assertForbidden();
    }

    public function test_lista_mostra_a_previa_da_mensagem_mais_nova(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'primeira');
        $this->escrever($t, $bia, 'ultima');

        $item = app(\App\Services\ChatDaTarefa::class)->lista($ana)[0];

        $this->assertStringContainsString('ultima', $item['previa']);
    }

    public function test_novas_contam_so_as_dos_outros_e_abrir_zera(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $bia, 'minha');
        $this->escrever($t, $ana, 'oi');
        $this->escrever($t, $ana, 'e aí?');

        $resumo = $this->actingAs($bia)->getJson(route('chat.resumo'))->assertOk();
        $this->assertSame(2, $resumo->json('total_novas'));

        $this->actingAs($bia)->getJson(route('chat.conversa', $t))->assertOk();
        $this->assertSame(0, $this->actingAs($bia)->getJson(route('chat.resumo'))->json('total_novas'));
        // As da Ana nunca contam para ela, e a da Bia veio antes do que ela escreveu.
        $this->assertSame(0, $this->actingAs($ana)->getJson(route('chat.resumo'))->json('total_novas'));
    }

    public function test_responder_por_fora_do_chat_conta_como_ler_o_que_veio_antes(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'pergunta da Ana');
        $this->actingAs($bia)->getJson(route('chat.resumo'))->assertJsonPath('total_novas', 1);

        // A Bia responde pela tela ou pelo MCP, sem abrir o chat (o caso da T-556).
        app(\App\Services\TarefaService::class)->comentar($t, 'resposta da Bia', $bia);
        $this->getJson(route('chat.resumo'))->assertJsonPath('total_novas', 0);

        // O que chega depois da resposta volta a contar.
        $this->escrever($t, $ana, 'mais uma');
        $this->getJson(route('chat.resumo'))->assertJsonPath('total_novas', 1);
    }

    public function test_marcar_todas_como_lidas_so_ate_o_que_a_lista_mostrou(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $outra = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'oi');
        $this->escrever($outra, $ana, 'olá');
        $this->actingAs($bia)->getJson(route('chat.resumo'))->assertJsonPath('total_novas', 2);

        // Chegou depois da lista: a Bia ainda não viu.
        $this->escrever($t, $ana, 'mais uma');
        $this->postJson(route('chat.lidas'))->assertOk();
        $this->getJson(route('chat.resumo'))->assertJsonPath('total_novas', 1);

        // Só as dela: a leitura dos outros não muda.
        $this->escrever($outra, $bia, 'resposta');
        $this->actingAs($ana)->getJson(route('chat.resumo'))->assertJsonPath('total_novas', 1);
        $this->actingAs($bia)->postJson(route('chat.lidas'));
        $this->actingAs($ana)->getJson(route('chat.resumo'))->assertJsonPath('total_novas', 1);
    }

    public function test_nao_lida_antiga_aparece_mesmo_alem_do_limite(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $antiga = $this->tarefa($ana, $bia);
        $this->escrever($antiga, $ana, 'ninguém leu');
        $this->escrever($this->tarefa($ana, $bia), $bia, 'minha');
        $this->escrever($this->tarefa($ana, $bia), $bia, 'minha');

        $lista = app(\App\Services\ChatDaTarefa::class)->lista($bia, 1);

        $this->assertCount(2, $lista);
        $this->assertSame($antiga->id, $lista[1]['tarefa_id']);
    }

    public function test_historico_antigo_nao_vira_novo(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'de antes do chat', Carbon::parse('2026-11-01 10:00'));

        $this->assertSame(0, $this->actingAs($bia)->getJson(route('chat.resumo'))->json('total_novas'));
    }

    public function test_tique_enviada_entregue_lida(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $m = $this->escrever($t, $ana, 'oi');

        $tique = fn () => $this->actingAs($ana)->getJson(route('chat.conversa', $t))->json('mensagens.0.tique');
        $this->assertSame('enviada', $tique());

        $this->actingAs($bia)->getJson(route('chat.resumo'))->assertOk(); // recebeu a lista
        $this->assertSame('entregue', $tique());

        $this->actingAs($bia)->getJson(route('chat.conversa', $t))->assertOk(); // abriu
        $this->assertSame('lida', $tique());
        $this->assertSame($m->id, ChatLeitura::where('user_id', $bia->id)->value('lido_ate_id'));
    }

    public function test_mensagem_comum_nao_passa_a_vez(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);

        $this->actingAs($bia)->postJson(route('chat.enviar', $t), ['corpo' => 'ok, vou olhar'])->assertCreated();

        $this->assertSame('ok, vou olhar', $t->comentarios()->first()->corpo);
        $this->assertFalse($t->fresh()->temPergunta());
    }

    public function test_perguntar_e_responder_andam_a_rodada_so_quando_a_bola_estava_com_quem_pergunta(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);

        $this->actingAs($bia)->postJson(route('chat.enviar', $t), [
            'corpo' => 'Qual o formato do boleto?',
            'pergunta_para_id' => $ana->id,
        ])->assertCreated();

        $t->refresh();
        $this->assertTrue($t->temPergunta());
        $this->assertSame($ana->id, $t->pergunta_para_id);
        $rodadas = (int) $t->rodadas;

        // A resposta da Ana (bola com ela) fecha a pergunta pelo mesmo envio.
        $this->actingAs($ana)->postJson(route('chat.enviar', $t), ['corpo' => 'PDF com código de barras'])->assertCreated();

        $t->refresh();
        $this->assertFalse($t->temPergunta());
        $this->assertSame($rodadas, (int) $t->rodadas);
        $this->assertSame(2, $t->comentarios()->count());
    }

    public function test_quem_so_comenta_nao_pergunta(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);

        // Conta sem perfil nenhum: participa do chat (é a responsável), mas o
        // chat não pode ser a porta dos fundos para escrever nem perguntar.
        $semPerfil = User::factory()->semPerfil()->create();
        $t->update(['responsavel_id' => $semPerfil->id]);

        $this->actingAs($semPerfil)->postJson(route('chat.enviar', $t), ['corpo' => 'oi'])->assertForbidden();
        $this->actingAs($semPerfil)->postJson(route('chat.enviar', $t), [
            'corpo' => 'preciso saber',
            'pergunta_para_id' => $ana->id,
        ])->assertForbidden();

        $this->assertFalse($t->fresh()->temPergunta());
        $this->assertSame(0, $t->comentarios()->count());
    }

    public function test_presenca_online_e_visto_por_ultimo(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'oi');

        // A Bia bateu agora: online para a Ana.
        $this->actingAs($bia)->getJson(route('chat.resumo'))->assertOk();
        $p = $this->actingAs($ana)->getJson(route('chat.conversa', $t))->json('presenca.0');
        $this->assertTrue($p['online']);

        // Há 10 minutos: não está mais online, e a hora fica.
        $bia->forceFill(['visto_em' => now()->subMinutes(10)])->saveQuietly();
        $p = $this->actingAs($ana)->getJson(route('chat.conversa', $t))->json('presenca.0');
        $this->assertFalse($p['online']);
        $this->assertNotNull($p['visto_em']);
    }

    public function test_quem_saiu_da_tarefa_le_mas_nao_escreve_nem_ve_na_lista(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->membro()->create();
        $caio = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $bia, 'comecei');
        $t->update(['responsavel_id' => $caio->id]);

        $conversa = $this->actingAs($bia)->getJson(route('chat.conversa', $t))->assertOk();
        $this->assertTrue($conversa->json('tarefa.somente_leitura'));
        $this->actingAs($bia)->postJson(route('chat.enviar', $t), ['corpo' => 'ainda aqui'])->assertForbidden();
        $this->assertSame([], $this->actingAs($bia)->getJson(route('chat.resumo'))->json('conversas'));
    }

    public function test_encerrada_ha_mais_de_7_dias_vai_para_a_secao_encerradas(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $recente = $this->tarefa($ana, $bia);
        $velha = $this->tarefa($ana, $bia);
        $this->escrever($recente, $ana, 'a');
        $this->escrever($velha, $ana, 'b');
        $recente->forceFill(['status' => 'concluida'])->save();
        $velha->forceFill(['status' => 'concluida', 'updated_at' => now()->subDays(8)])->saveQuietly();

        $lista = collect($this->actingAs($bia)->getJson(route('chat.resumo'))->json('conversas'))->keyBy('tarefa_id');
        $this->assertFalse($lista[$recente->id]['encerrada']);
        $this->assertTrue($lista[$velha->id]['encerrada']);
    }

    public function test_tarefa_encerrada_le_mas_nao_recebe_mensagem(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'antiga');
        $t->forceFill(['status' => 'concluida'])->save();

        $conversa = $this->actingAs($bia)->getJson(route('chat.conversa', $t))->assertOk();
        $this->assertTrue($conversa->json('tarefa.somente_leitura'));
        $this->assertSame(['antiga'], array_column($conversa->json('mensagens'), 'corpo'));

        $this->actingAs($bia)->postJson(route('chat.enviar', $t), ['corpo' => 'tarde demais'])->assertStatus(422);
        $this->assertSame(1, $t->comentarios()->count());
    }

    public function test_pessoa_adicionada_ve_o_historico_escreve_e_recebe_aviso(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $caio = User::factory()->membro()->create();
        $t = $this->tarefa($ana, $bia);
        $this->escrever($t, $ana, 'antes de o Caio entrar');

        $this->actingAs($caio)->getJson(route('chat.conversa', $t))->assertForbidden();

        $this->actingAs($bia)->postJson(route('chat.participantes', $t), ['user_id' => $caio->id])->assertCreated();

        $conversa = $this->actingAs($caio)->getJson(route('chat.conversa', $t))->assertOk();
        $this->assertSame(['antes de o Caio entrar'], array_column($conversa->json('mensagens'), 'corpo'));
        $this->assertFalse($conversa->json('tarefa.somente_leitura'));
        $this->assertContains($t->id, array_column($this->actingAs($caio)->getJson(route('chat.resumo'))->json('conversas'), 'tarefa_id'));

        $this->actingAs($caio)->postJson(route('chat.enviar', $t), ['corpo' => 'minha opinião'])->assertCreated();
        $this->assertSame(1, \App\Models\Notificacao::where('destinatario_id', $ana->id)->where('titulo', 'like', $caio->name.' escreveu%')->count());

        // A partir daqui o Caio também recebe o que os outros escrevem.
        $this->escreverPelaRota($t, $ana);
        $this->assertSame(1, \App\Models\Notificacao::where('destinatario_id', $caio->id)->where('titulo', 'like', $ana->name.' escreveu%')->count());
    }

    public function test_quem_e_perguntado_de_fora_continua_na_conversa_depois_de_responder(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $caio = User::factory()->create();
        $t = $this->tarefa($ana, $bia);

        $this->actingAs($ana)->postJson(route('chat.enviar', $t), ['corpo' => '@Caio, pode ver?', 'pergunta_para_id' => $caio->id])->assertCreated();
        $this->actingAs($caio)->postJson(route('chat.enviar', $t), ['corpo' => 'vi, está certo'])->assertCreated();

        $this->assertNull($t->fresh()->pergunta_para_id);
        $this->assertFalse($this->actingAs($caio)->getJson(route('chat.conversa', $t))->assertOk()->json('tarefa.somente_leitura'));
        $this->assertContains($t->id, array_column($this->getJson(route('chat.resumo'))->json('conversas'), 'tarefa_id'));
    }

    public function test_perguntar_a_outra_pessoa_nao_tira_da_conversa_quem_ja_estava(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $caio = User::factory()->create();
        $davi = User::factory()->create();
        $t = $this->tarefa($ana, $bia);
        // Como ficou quem entrou antes deste registro existir: só o ponteiro na tarefa.
        $t->forceFill(['interlocutor_id' => $caio->id])->save();

        $this->actingAs($ana)->postJson(route('chat.enviar', $t), ['corpo' => '@Davi, e você?', 'pergunta_para_id' => $davi->id])->assertCreated();

        $nomes = $this->getJson(route('chat.conversa', $t))->json('participantes');
        $this->assertEqualsCanonicalizing([$ana->name, $bia->name, $caio->name, $davi->name], $nomes);
    }

    /** Decisão do Rossini em 03/12: quem faz triagem lê e escreve em qualquer tarefa. */
    public function test_triagem_le_e_escreve_em_tarefa_alheia_e_so_entra_na_conversa_ao_escrever(): void
    {
        $ana = User::factory()->membro()->create();
        $triagem = User::factory()->create();
        $t = $this->tarefa($ana);
        $this->escrever($t, $ana, 'prometi para sexta');

        $conversa = $this->actingAs($triagem)->getJson(route('chat.conversa', $t))->assertOk();
        $this->assertSame(['prometi para sexta'], array_column($conversa->json('mensagens'), 'corpo'));
        $this->assertFalse($conversa->json('tarefa.somente_leitura'));

        // Ler não traz a conversa para a lista nem os avisos.
        $this->assertSame([], $this->getJson(route('chat.resumo'))->json('conversas'));
        $this->escreverPelaRota($t, $ana);
        $this->assertSame(0, \App\Models\Notificacao::where('destinatario_id', $triagem->id)->where('titulo', 'like', $ana->name.' escreveu%')->count());

        // Escrever traz: senão a resposta chegaria sem aviso nenhum.
        $this->actingAs($triagem)->postJson(route('chat.enviar', $t), ['corpo' => 'prometeu a quem?'])->assertCreated();
        $this->assertContains($t->id, array_column($this->getJson(route('chat.resumo'))->json('conversas'), 'tarefa_id'));
        $this->escreverPelaRota($t, $ana);
        $this->assertSame(1, \App\Models\Notificacao::where('destinatario_id', $triagem->id)->where('titulo', 'like', $ana->name.' escreveu%')->count());
    }

    private function escreverPelaRota(Tarefa $t, User $autor): void
    {
        $this->actingAs($autor)->postJson(route('chat.enviar', $t), ['corpo' => 'e aí, Caio?'])->assertCreated();
    }

    public function test_adicionar_recusa_quem_nao_participa_conta_inativa_duplicada_e_tarefa_encerrada(): void
    {
        $ana = User::factory()->create();
        $bia = User::factory()->create();
        $de_fora = User::factory()->membro()->create();
        $inativo = User::factory()->create(['ativo' => false]);
        $t = $this->tarefa($ana, $bia);

        $this->actingAs($de_fora)->postJson(route('chat.participantes', $t), ['user_id' => $de_fora->id])->assertForbidden();
        $this->actingAs($bia)->postJson(route('chat.participantes', $t), ['user_id' => $inativo->id])->assertStatus(422);
        $this->actingAs($bia)->postJson(route('chat.participantes', $t), ['user_id' => $ana->id])->assertStatus(422);

        $t->forceFill(['status' => 'concluida'])->save();
        $this->actingAs($bia)->postJson(route('chat.participantes', $t), ['user_id' => $de_fora->id])->assertStatus(422);
        $this->assertSame(0, \App\Models\ChatParticipante::count());
    }
}
