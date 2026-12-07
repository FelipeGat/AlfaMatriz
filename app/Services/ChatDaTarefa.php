<?php

namespace App\Services;

use App\Models\ChatLeitura;
use App\Models\ChatParticipante;
use App\Models\Notificacao;
use App\Models\Tarefa;
use App\Models\TarefaComentario;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * O chat da tarefa (T-715): as mesmas mensagens de `tarefa_comentarios`, vistas
 * como conversa — quem participa, o que é novo, quem já leu e quem está online.
 *
 * As regras de escrever (comentar, perguntar, responder) NÃO moram aqui: o chat
 * chama o mesmo `TarefaService` e o mesmo `FluxoTarefaService` da tela e do MCP,
 * para a rodada só andar quando a bola estava com quem pergunta e para o sino
 * continuar avisando como sempre.
 */
class ChatDaTarefa
{
    /**
     * Mensagem de antes disto conta como lida para quem nunca abriu o chat.
     * Sem o corte, o primeiro acesso mostraria como "novas" todas as conversas
     * que a pessoa já acompanhou pela tarefa.
     */
    public const CORTE_DE_LEITURA = '2026-12-02 00:00:00';

    /** Passou disto sem bater no servidor, a pessoa não está mais com o chat aberto. */
    public const SEGUNDOS_ONLINE = 75;

    public function __construct(
        private readonly TarefaService $tarefas,
        private readonly FluxoTarefaService $fluxo,
    ) {}

    /**
     * Quem é do chat: quem abriu, o responsável, o validador da etapa e quem
     * foi perguntado. Nunca o autor da mensagem (quem escreve já leu).
     *
     * @return Collection<int, int>
     */
    public function participantes(Tarefa $tarefa): Collection
    {
        return collect([
            $tarefa->criado_por_id,
            $tarefa->responsavel_id,
            $tarefa->apontadoDestaPassagem()?->id,
            $tarefa->pergunta_para_id,
            $tarefa->interlocutor_id,
        ])->merge($this->adicionados($tarefa))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values();
    }

    /**
     * Quem foi chamado para a conversa (além de quem já é dela pela tarefa).
     *
     * @return Collection<int, int>
     */
    public function adicionados(Tarefa $tarefa): Collection
    {
        return ChatParticipante::where('tarefa_id', $tarefa->id)->pluck('user_id');
    }

    /**
     * Chama alguém para opinar. Qualquer participante pode chamar; a pessoa nova
     * vê o histórico inteiro (é a mesma conversa) e a pergunta continua sendo de
     * uma pessoa só — a opinião de quem entra é mensagem comum.
     *
     * @throws \RuntimeException quando a regra recusa (a rota devolve 422)
     */
    public function adicionar(Tarefa $tarefa, User $quem, int $userId): void
    {
        if (in_array($tarefa->status, Tarefa::STATUS_TERMINAIS, true)) {
            throw new \RuntimeException('Esta tarefa está encerrada. Reabra a tarefa para chamar alguém.');
        }

        $nova = User::query()->where('ativo', true)->find($userId);
        if (! $nova) {
            throw new \RuntimeException('Essa conta não está ativa.');
        }

        if ($this->participantes($tarefa)->contains($nova->id)) {
            throw new \RuntimeException($nova->name.' já está nesta conversa.');
        }

        ChatParticipante::create([
            'tarefa_id' => $tarefa->id,
            'user_id' => $nova->id,
            'adicionado_por_id' => $quem->id,
        ]);

        Notificacao::avisar($nova->id, $quem->id, [
            'tipo' => 'comentario',
            'nivel' => 'marca',
            'icone' => 'chat',
            'titulo' => $quem->name.' chamou você para a conversa de «'.$tarefa->titulo.'»',
            'meta' => 'Dá para ler tudo o que já foi dito.',
            'rota' => route('tarefas.index'),
            'tarefa_id' => $tarefa->id,
        ]);
    }

    /** As tarefas com conversa em que esta pessoa participa, fora do arquivo. */
    public function conversasDe(User $usuario): Builder
    {
        return $this->tarefasDe($usuario)->whereHas('comentarios');
    }

    /** As tarefas em que a pessoa é do chat, com ou sem mensagem ainda. */
    private function tarefasDe(User $usuario): Builder
    {
        return Tarefa::query()
            ->foraDoArquivo()
            ->where(function (Builder $q) use ($usuario) {
                $q->where('criado_por_id', $usuario->id)
                    ->orWhere('responsavel_id', $usuario->id)
                    ->orWhere('pergunta_para_id', $usuario->id)
                    ->orWhere('interlocutor_id', $usuario->id)
                    ->orWhereIn('tarefas.id', ChatParticipante::query()->where('user_id', $usuario->id)->select('tarefa_id'))
                    ->orWhere(fn (Builder $a) => $a->apontadaPara($usuario->id));
            });
    }

    /** Abrir a conversa não pede mensagem: é assim que a primeira nasce. */
    public function participa(Tarefa $tarefa, User $usuario): bool
    {
        return $this->tarefasDe($usuario)->whereKey($tarefa->id)->exists();
    }

    /**
     * Ler: quem é do chat, e também quem já escreveu nele e saiu da tarefa (troca
     * de responsável: fica com leitura, decisão do Rossini em 02/12). Lista,
     * avisos e contagem de novas continuam só de quem participa hoje.
     */
    public function podeVer(Tarefa $tarefa, User $usuario): bool
    {
        return $this->podeEscrever($tarefa, $usuario)
            || $tarefa->comentarios()->where('autor_id', $usuario->id)->exists();
    }

    /**
     * Escrever: quem é do chat e quem faz triagem, em qualquer tarefa (decisão do
     * Rossini em 03/12): quem prioriza precisa ler o que foi dito e perguntar, sem
     * depender de alguém o chamar. Ler não o põe na lista nem nos avisos.
     */
    public function podeEscrever(Tarefa $tarefa, User $usuario): bool
    {
        return $usuario->podeTriarTarefas() || $this->participa($tarefa, $usuario);
    }

    /** Quantas mensagens de outras pessoas esta pessoa ainda não leu na tarefa. */
    public function novas(Tarefa $tarefa, User $usuario): int
    {
        return $this->mensagensNaoLidas($tarefa->id, $usuario)->count();
    }

    private function mensagensNaoLidas(int $tarefaId, User $usuario)
    {
        $lidoAte = (int) ChatLeitura::where('user_id', $usuario->id)->where('tarefa_id', $tarefaId)->value('lido_ate_id');

        return TarefaComentario::query()
            ->where('tarefa_id', $tarefaId)
            ->where('autor_id', '!=', $usuario->id)
            ->where('id', '>', $lidoAte)
            ->where('created_at', '>=', self::CORTE_DE_LEITURA);
    }

    /**
     * A lista de conversas: a mais recente primeiro, com a prévia, as novas e
     * se a bola está com esta pessoa. O limite só corta o que já foi lido: a não
     * lida mais velha precisa aparecer em "Não lidas".
     *
     * @return array<int, array<string, mixed>>
     */
    public function lista(User $usuario, int $limite = 30): array
    {
        $tarefas = $this->conversasDe($usuario)
            ->with(['comentarios' => fn ($q) => $q->with('autor:id,name')->reorder('id', 'desc')->limit(1)])
            ->get()
            ->sortByDesc(fn (Tarefa $t) => $t->comentarios->first()?->id);

        return $tarefas->map(function (Tarefa $t) use ($usuario) {
            $ultima = $t->comentarios->first();

            return [
                'tarefa_id' => $t->id,
                'titulo' => $t->titulo,
                'etapa' => $t->status,
                // Encerrada há mais de 7 dias sai da lista principal para "Encerradas".
                'encerrada' => in_array($t->status, Tarefa::STATUS_TERMINAIS, true)
                    && $t->updated_at?->lt(now()->subDays(7)),
                'novas' => $this->novas($t, $usuario),
                'pergunta_para_voce' => $t->esperaRespostaDe($usuario),
                'previa' => $ultima ? $this->previa($ultima, $usuario) : '',
                'quando' => $ultima?->created_at?->toIso8601String(),
            ];
        })->values()->filter(fn (array $c, int $i) => $i < $limite || $c['novas'] > 0)->values()->all();
    }

    private function previa(TarefaComentario $c, User $usuario): string
    {
        $quem = $c->autor_id === $usuario->id ? 'Você' : Str::before((string) $c->autor?->name, ' ');

        return $quem.': '.Str::limit(preg_replace('/\s+/', ' ', (string) $c->corpo), 80);
    }

    /**
     * As mensagens da conversa, em ordem, com o tique de quem as escreveu.
     * Abrir a conversa conta como receber e ler.
     *
     * @return array<int, array<string, mixed>>
     */
    public function mensagens(Tarefa $tarefa, User $usuario): array
    {
        $mensagens = $tarefa->comentarios()->with('autor:id,name')->get();
        $lidoAntes = (int) ChatLeitura::where('user_id', $usuario->id)->where('tarefa_id', $tarefa->id)->value('lido_ate_id');
        $outros = $this->participantes($tarefa)->reject(fn (int $id) => $id === $usuario->id);
        $leituras = ChatLeitura::where('tarefa_id', $tarefa->id)->whereIn('user_id', $outros)->get()->keyBy('user_id');

        $lista = $mensagens->map(function (TarefaComentario $c) use ($usuario, $lidoAntes, $outros, $leituras) {
            $minha = $c->autor_id === $usuario->id;

            return [
                'id' => $c->id,
                'autor' => $c->autor?->name,
                'minha' => $minha,
                'corpo' => $c->corpo,
                'pergunta' => (bool) $c->pergunta,
                'editada' => $c->editado_em !== null,
                'quando' => $c->created_at?->toIso8601String(),
                'nova' => ! $minha && $c->id > $lidoAntes && $c->created_at >= self::CORTE_DE_LEITURA,
                'tique' => $minha ? $this->tique($c, $outros, $leituras) : null,
            ];
        })->all();

        $this->marcarLido($tarefa, $usuario, (int) $mensagens->max('id'));

        return $lista;
    }

    /**
     * Enviada (um tique), entregue (dois) ou lida (dois azuis).
     *
     * Lida só quando TODOS os outros do chat leram; entregue quando todos já
     * receberam. Sem mais ninguém no chat, fica "enviada": não há quem leia.
     */
    private function tique(TarefaComentario $c, Collection $outros, Collection $leituras): string
    {
        if ($outros->isEmpty()) {
            return 'enviada';
        }

        $lida = $outros->every(fn (int $id) => ($leituras->get($id)?->lido_ate_id ?? 0) >= $c->id);
        $entregue = $outros->every(fn (int $id) => ($leituras->get($id)?->entregue_ate_id ?? 0) >= $c->id);

        return $lida ? 'lida' : ($entregue ? 'entregue' : 'enviada');
    }

    /** O chat da pessoa mostrou as mensagens até aqui. */
    public function marcarLido(Tarefa $tarefa, User $usuario, int $ateId): void
    {
        $l = ChatLeitura::firstOrNew(['user_id' => $usuario->id, 'tarefa_id' => $tarefa->id]);
        $l->lido_ate_id = max((int) $l->lido_ate_id, $ateId);
        $l->entregue_ate_id = max((int) $l->entregue_ate_id, $ateId);
        $l->save();
    }

    /**
     * "Marcar todas como lidas". Só até onde a lista já chegou à pessoa: a mensagem
     * que entrar no instante do clique continua nova.
     */
    public function marcarTodasLidas(User $usuario): void
    {
        ChatLeitura::where('user_id', $usuario->id)
            ->whereColumn('lido_ate_id', '<', 'entregue_ate_id')
            ->update(['lido_ate_id' => DB::raw('entregue_ate_id')]);
    }

    /**
     * O chat da pessoa recebeu a lista (aberto ou só fechado no canto): vale
     * "entregue" para tudo o que chegou até agora, sem valer "lido".
     */
    public function marcarEntregue(User $usuario): void
    {
        $this->conversasDe($usuario)->pluck('tarefas.id')->each(function (int $tarefaId) use ($usuario) {
            $ultimo = (int) TarefaComentario::where('tarefa_id', $tarefaId)->max('id');
            $l = ChatLeitura::firstOrNew(['user_id' => $usuario->id, 'tarefa_id' => $tarefaId]);
            if ($ultimo > (int) $l->entregue_ate_id) {
                $l->entregue_ate_id = $ultimo;
                $l->save();
            }
        });
    }

    /**
     * Escreve na conversa. Bola com quem fala é resposta; "preciso de resposta"
     * é pergunta; o resto é mensagem comum. A escolha é do servidor, como na
     * tela: um caminho só, sem como responder o que ninguém perguntou.
     */
    public function enviar(Tarefa $tarefa, User $usuario, string $corpo, ?int $perguntarA = null): void
    {
        if ($tarefa->esperaRespostaDe($usuario)) {
            $this->fluxo->responder($tarefa, $usuario, $corpo);
        } elseif ($perguntarA !== null) {
            $this->fluxo->perguntar($tarefa, $usuario, $corpo, $perguntarA);
        } else {
            $this->tarefas->comentar($tarefa, $corpo, $usuario);
        }

        // Quem fala de fora (a triagem) entra na conversa: sem isto, a resposta ao
        // que escreveu chegaria sem aviso nenhum.
        if (! $this->participa($tarefa, $usuario)) {
            ChatParticipante::firstOrCreate(
                ['tarefa_id' => $tarefa->id, 'user_id' => $usuario->id],
                ['adicionado_por_id' => $usuario->id],
            );
        }
    }

    /** O chat da pessoa bateu no servidor agora. */
    public function baterPresenca(User $usuario): void
    {
        // Não grava a cada batida: a cada 30 s basta para o "online" de 75 s.
        if ($usuario->visto_em === null || $usuario->visto_em->lt(now()->subSeconds(30))) {
            $usuario->forceFill(['visto_em' => now()])->saveQuietly();
        }
    }

    /**
     * Presença de quem está na conversa (menos você).
     *
     * @return array<int, array{nome: string, online: bool, visto_em: ?string}>
     */
    public function presenca(Tarefa $tarefa, User $usuario): array
    {
        return User::query()
            ->whereIn('id', $this->participantes($tarefa)->reject(fn (int $id) => $id === $usuario->id))
            ->get(['id', 'name', 'visto_em'])
            ->map(fn (User $u) => [
                'nome' => $u->name,
                'online' => $u->visto_em !== null && $u->visto_em->gt(now()->subSeconds(self::SEGUNDOS_ONLINE)),
                'visto_em' => $u->visto_em?->toIso8601String(),
            ])->values()->all();
    }
}
