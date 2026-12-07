<?php

namespace App\Http\Controllers;

use App\Models\Tarefa;
use App\Models\TarefaComentario;
use App\Models\User;
use App\Services\ChatDaTarefa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O chat do canto da tela (T-715): uma conversa por tarefa, em qualquer tela.
 *
 * Só entrega e recebe JSON; a regra de quem participa, de quem leu e de como se
 * escreve mora em `ChatDaTarefa`, que usa as mesmas regras da tarefa. Ler vale
 * para quem já vê a tarefa hoje; escrever pede o mesmo que a tela pede (comentar:
 * `tarefas` incluir; perguntar e responder: `tarefas` editar).
 */
class ChatController extends Controller
{
    /**
     * A batida do chat: presença, lista de conversas e total de novas.
     *
     * Uma ida só serve ao botão fechado (total) e à lista aberta, para o chat
     * não somar consultas em toda tela. Receber a lista conta como "entregue".
     */
    public function resumo(Request $request, ChatDaTarefa $chat): JsonResponse
    {
        $this->bloquearVisaoDaMatriz();

        $usuario = $request->user();
        $chat->baterPresenca($usuario);
        $chat->marcarEntregue($usuario);
        $conversas = $chat->lista($usuario);

        return response()->json([
            'total_novas' => array_sum(array_column($conversas, 'novas')),
            'conversas' => $conversas,
            'som' => (bool) ($usuario->aviso_sonoro ?? true),
        ]);
    }

    /** "Marcar todas como lidas", na lista de conversas. */
    public function lidas(Request $request, ChatDaTarefa $chat): JsonResponse
    {
        $this->bloquearVisaoDaMatriz();
        $chat->marcarTodasLidas($request->user());

        return response()->json(['ok' => true]);
    }

    /** A conversa de uma tarefa. Abrir conta como ler. */
    public function conversa(Request $request, Tarefa $tarefa, ChatDaTarefa $chat): JsonResponse
    {
        $this->bloquearVisaoDaMatriz();

        $usuario = $request->user();
        abort_unless($chat->podeVer($tarefa, $usuario), 403, 'Esta conversa não é sua.');

        $chat->baterPresenca($usuario);

        return response()->json([
            'tarefa' => [
                'id' => $tarefa->id,
                'titulo' => $tarefa->titulo,
                'etapa' => $tarefa->status,
                'etapa_rotulo' => Tarefa::rotuloDaEtapa($tarefa->status),
                'espera_voce' => $tarefa->esperaRespostaDe($usuario),
                'espera_de' => $tarefa->temPergunta() ? $tarefa->perguntaPara?->name : null,
                'rodadas' => (int) $tarefa->rodadas,
                'somente_leitura' => in_array($tarefa->status, Tarefa::STATUS_TERMINAIS, true) || ! $chat->podeEscrever($tarefa, $usuario),
            ],
            'mensagens' => $chat->mensagens($tarefa, $usuario),
            'presenca' => $chat->presenca($tarefa, $usuario),
            // Para quem se pode pedir resposta: como na tela antiga, qualquer conta
            // ATIVA (perguntar chama alguém para a conversa, não só quem já está
            // nela) e, mesmo desativado, o outro lado — para a sugestão não sumir.
            // O outro lado vai marcado e primeiro; pedir a ele continua sendo uma
            // escolha, porque o padrão do campo é "ninguém" (mensagem comum).
            'pessoas' => $this->pessoasParaPerguntar($tarefa, $usuario),
            'pode_perguntar' => $usuario->canPermissao('tarefas', 'editar'),
            'participantes' => User::query()
                ->whereIn('id', $chat->participantes($tarefa))
                ->orderBy('name')
                ->pluck('name')
                ->all(),
            // Quem ainda pode ser chamado: contas ativas fora da conversa.
            'adicionaveis' => User::query()
                ->where('ativo', true)
                ->whereNotIn('id', $chat->participantes($tarefa))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'nome' => $u->name])
                ->all(),
        ]);
    }

    /** Chama mais uma pessoa para a conversa. */
    public function adicionar(Request $request, Tarefa $tarefa, ChatDaTarefa $chat): JsonResponse
    {
        $this->bloquearVisaoDaMatriz();

        $usuario = $request->user();
        abort_unless($chat->podeEscrever($tarefa, $usuario), 403, 'Você saiu desta tarefa: só pode ler a conversa.');

        $data = $request->validate(['user_id' => 'required|integer|exists:users,id']);

        try {
            $chat->adicionar($tarefa, $usuario, (int) $data['user_id']);
        } catch (\RuntimeException $e) {
            return response()->json(['erro' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true], 201);
    }

    /** Escreve na conversa. */
    public function enviar(Request $request, Tarefa $tarefa, ChatDaTarefa $chat): JsonResponse
    {
        $this->bloquearVisaoDaMatriz();

        $usuario = $request->user();
        abort_unless($chat->podeEscrever($tarefa, $usuario), 403, 'Você saiu desta tarefa: só pode ler a conversa.');

        $data = $request->validate([
            'corpo' => 'required|string|max:4000',
            'pergunta_para_id' => 'nullable|exists:users,id',
        ]);

        $corpo = trim($data['corpo']);
        abort_if($corpo === '', 422, 'Escreva alguma coisa.');
        // Tarefa encerrada é só leitura: reabra a tarefa para voltar a escrever.
        if (in_array($tarefa->status, Tarefa::STATUS_TERMINAIS, true)) {
            return response()->json(['erro' => 'Esta tarefa está encerrada. Reabra a tarefa para escrever.'], 422);
        }

        // Perguntar e responder passam a vez: a tela os protege com `editar`,
        // e o chat não pode ser a porta dos fundos para quem só pode comentar.
        $passaAVez = $tarefa->esperaRespostaDe($usuario) || ! empty($data['pergunta_para_id']);
        abort_if($passaAVez && ! $usuario->canPermissao('tarefas', 'editar'), 403, 'Você não tem permissão para executar esta ação.');
        // Mensagem comum é o comentário de hoje: pede o mesmo que a tela pede.
        abort_if(! $passaAVez && ! $usuario->canPermissao('tarefas', 'incluir'), 403, 'Você não tem permissão para executar esta ação.');

        try {
            $chat->enviar($tarefa, $usuario, $corpo, isset($data['pergunta_para_id']) ? (int) $data['pergunta_para_id'] : null);
        } catch (\RuntimeException $e) {
            return response()->json(['erro' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true], 201);
    }

    /** @return array<int, array{id: int, nome: string, sugerida: bool}> */
    private function pessoasParaPerguntar(Tarefa $tarefa, User $usuario): array
    {
        $outroLado = $tarefa->outroLadoDe($usuario);

        return User::query()
            ->where('id', '!=', $usuario->id)
            ->where(fn ($q) => $q->where('ativo', true)->orWhere('id', $outroLado ?? 0))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => $u->id, 'nome' => $u->name, 'sugerida' => $u->id === $outroLado])
            ->sortByDesc('sugerida')
            ->values()
            ->all();
    }

    /**
     * Corrige a própria mensagem. Mesma regra da tela antiga: só o autor, e só
     * em conversa que ainda aceita escrita (tarefa em curso, pessoa no chat).
     */
    public function corrigir(Request $request, TarefaComentario $comentario, ChatDaTarefa $chat): JsonResponse
    {
        $this->bloquearVisaoDaMatriz();
        $this->exigirAutorEmConversaAberta($request, $comentario, $chat, 'corrige');

        $data = $request->validate(['corpo' => 'required|string|max:4000']);
        $corpo = trim($data['corpo']);
        abort_if($corpo === '', 422, 'Escreva alguma coisa.');

        $comentario->update(['corpo' => $corpo, 'editado_em' => now()]);

        return response()->json(['ok' => true]);
    }

    /** Apaga a própria mensagem — nunca a alheia, nem para quem administra. */
    public function apagar(Request $request, TarefaComentario $comentario, ChatDaTarefa $chat): JsonResponse
    {
        $this->bloquearVisaoDaMatriz();
        $this->exigirAutorEmConversaAberta($request, $comentario, $chat, 'apaga');

        $comentario->delete();

        return response()->json(['ok' => true]);
    }

    private function exigirAutorEmConversaAberta(Request $request, TarefaComentario $comentario, ChatDaTarefa $chat, string $verbo): void
    {
        $usuario = $request->user();
        abort_unless($comentario->autor_id === $usuario->id, 403, "Só o autor {$verbo} a própria mensagem.");

        $tarefa = $comentario->tarefa;
        abort_unless($tarefa && $chat->podeEscrever($tarefa, $usuario), 403, 'Você saiu desta tarefa: só pode ler a conversa.');
        abort_if(in_array($tarefa->status, Tarefa::STATUS_TERMINAIS, true), 422, 'Esta tarefa está encerrada. Reabra a tarefa para mexer na conversa.');
    }
}
