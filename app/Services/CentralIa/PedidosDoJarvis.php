<?php

namespace App\Services\CentralIa;

use App\Models\CentralIaExecucao;
use App\Models\CentralIaMensagem;
use App\Models\CentralIaTarefa;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * O que o JARVIS pode fazer na Central (docs/specs/central-ia-jarvis): entregar
 * um pedido a um assunto liberado e saber como ele está. Quem escolhe a IA, junta
 * os POPs e a memória e executa é o caminho de sempre (`AgentesService::pedir`).
 */
class PedidosDoJarvis
{
    /** A resposta de um agente pode ter centenas de linhas; o JARVIS lê em voz alta e na tela do celular. */
    private const MAX_RESPOSTA = 6000;

    private const EM_CURSO = [CentralIaExecucao::PENDENTE, CentralIaExecucao::EXECUTANDO];

    public function __construct(private AgentesService $agentes) {}

    public function assuntos(User $user): Collection
    {
        return CentralIaTarefa::de($user)->assuntos()->whereIn('id', $this->liberados())
            ->where('status', '!=', CentralIaTarefa::ARQUIVADA)->orderBy('id')->get(['id', 'titulo', 'projeto', 'status', 'dossie']);
    }

    public function maquinaOnline(User $user): bool
    {
        return $this->agentes->disponiveis($user)['online'];
    }

    /** @return array{0: CentralIaExecucao, 1: bool} a execução e se nasceu agora */
    public function pedir(User $user, int $assunto, string $texto, string $cliente, ?string $respostaDe = null): array
    {
        $texto = trim($texto);
        // Seis dígitos são o código que a máquina mandou à pessoa: programa nenhum confirma por ela.
        if (self::pareceCodigo($texto) || str_starts_with($texto, '/')) {
            throw ValidationException::withMessages(['texto' => 'Código de confirmação e comando não entram por aqui.']);
        }
        $chat = $this->assuntos($user)->firstWhere('id', $assunto);
        if (! $chat) {
            throw ValidationException::withMessages(['assunto_id' => 'Este assunto não está liberado para o JARVIS.']);
        }

        // A conta travada antes de olhar a dúvida, como no resto da Central: sem isto, duas
        // respostas ao mesmo tempo achariam a dúvida aberta e virariam dois pedidos.
        return DB::transaction(function () use ($user, $chat, $texto, $cliente, $respostaDe) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $instrucao = $texto;
            // Reenvio (a resposta se perdeu na rede): o pedido já está aqui, e a dúvida que ele respondia já fechou.
            $antes = CentralIaMensagem::de($user)->where('client_id', $cliente)->first();
            if ($antes) {
                abort_if($antes->origem !== CentralIaMensagem::ORIGEM_JARVIS || $antes->conteudo !== $texto || (int) $antes->tarefa_id !== $chat->id,
                    409, 'Este envio já foi usado por outra mensagem.');
            } elseif ($respostaDe !== null) {
                $duvida = $this->duvidaDe($user, $respostaDe, $chat->id);
                $instrucao = 'Resposta à sua pergunta ("'.Str::limit($duvida, 300, '').'"): '.$texto;
            }

            $execucao = $this->agentes->pedir($user, $texto, [
                'agente' => 'auto', 'projeto' => (string) $chat->projeto, 'modo' => 'auto', 'nivel' => 'auto',
                'instrucao' => $instrucao, 'tarefa_id' => $chat->id, 'anexos' => [],
            ], CentralIaMensagem::ORIGEM_JARVIS, $cliente);

            return [$execucao, $execucao->wasRecentlyCreated];
        });
    }

    /** @return array{situacao: string, texto: ?string, opcoes: list<string>} */
    public function situacao(User $user, string $cliente): array
    {
        // Sem máquina, ninguém mais passa por aqui para tirar da fila o que venceu.
        $this->agentes->expirarPresas($user);
        $corrente = $this->corrente($this->raiz($user, $cliente));
        $rodando = $corrente->first(fn (CentralIaExecucao $e) => $e->status === CentralIaExecucao::EXECUTANDO);

        if ($rodando || $corrente->contains(fn ($e) => $e->status === CentralIaExecucao::PENDENTE)) {
            return ['situacao' => match (true) {
                $corrente->contains(fn ($e) => $e->aguardandoConfirmacao()) => 'esperando_codigo',
                (bool) $rodando => 'executando',
                default => 'na_fila',
            }, 'texto' => null, 'opcoes' => []];
        }

        if ($d = $this->duvidaAberta($corrente)) {
            return ['situacao' => 'duvida', 'texto' => $this->cortar($d['duvida']), 'opcoes' => $d['opcoes_duvida'] ?? []];
        }

        // O levantamento é meia resposta: só fala por ele quando não sobrou outra.
        $ultima = $corrente->reject(fn ($e) => isset($e->roteamento['levantamento_de']))->last() ?? $corrente->last();
        $texto = CentralIaMensagem::de($user)->whereKey($ultima->resposta_id)->value('conteudo') ?? $ultima->erro;

        return ['situacao' => $ultima->status === CentralIaExecucao::CONCLUIDA ? 'concluida' : 'falhou',
            'texto' => $this->cortar((string) $texto), 'opcoes' => []];
    }

    private function raiz(User $user, string $cliente): CentralIaExecucao
    {
        $m = CentralIaMensagem::de($user)->where('origem', CentralIaMensagem::ORIGEM_JARVIS)->where('client_id', $cliente)->first();

        // Assunto que saiu da lista fecha também o que já foi pedido nele.
        abort_unless($m?->execucao && $this->assuntos($user)->contains('id', $m->execucao->tarefa_id), 404, 'Não há pedido com este número.');

        return $m->execucao;
    }

    /**
     * O pedido e tudo o que a Central criou para terminá-lo. Cada continuação diz
     * de qual execução nasceu, mas em chaves diferentes; um pedido que a pessoa fez
     * depois, na tela, não aponta para nenhuma e fica de fora.
     *
     * @return Collection<int, CentralIaExecucao>
     */
    private function corrente(CentralIaExecucao $raiz): Collection
    {
        $ids = [$raiz->id];

        return CentralIaExecucao::where('user_id', $raiz->user_id)->where('tarefa_id', $raiz->tarefa_id)
            ->where('id', '>', $raiz->id)->orderBy('id')->get()
            ->filter(function (CentralIaExecucao $e) use (&$ids) {
                $r = $e->roteamento ?? [];
                $de = [$r['fallback']['anterior'] ?? null, $r['escalada']['anterior'] ?? null, $r['delegacao']['de'] ?? null, $r['retomada_de'] ?? null, $r['levantamento_de'] ?? null];
                if (array_intersect(array_filter($de), $ids) === []) {
                    return false;
                }
                $ids[] = $e->id;

                return true;
            })->prepend($raiz)->values();
    }

    /** A dúvida mora no dossiê do assunto: só é deste pedido se ninguém trabalhou nele depois. */
    private function duvidaAberta(Collection $corrente): ?array
    {
        $chat = CentralIaTarefa::find($corrente->first()->tarefa_id);
        if ($chat?->status !== CentralIaTarefa::AGUARDANDO_VOCE || blank($chat->dossie['duvida'] ?? null)
            || $chat->execucoes()->whereIn('status', self::EM_CURSO)->exists()) {
            return null;
        }

        // Pela resposta mais nova, e não pela execução mais nova: quem passou na frente na fila tem número maior e terminou antes.
        return $corrente->contains('resposta_id', $chat->execucoes()->where('status', CentralIaExecucao::CONCLUIDA)->max('resposta_id')) ? $chat->dossie : null;
    }

    private function duvidaDe(User $user, string $cliente, int $assunto): string
    {
        $raiz = $this->raiz($user, $cliente);
        $d = (int) $raiz->tarefa_id === $assunto ? $this->duvidaAberta($this->corrente($raiz)) : null;

        return $d['duvida'] ?? throw new ConflictHttpException('Esta dúvida já não está aberta na Central.');
    }

    /** Na dúvida, é o código: a pessoa repete sem o número. */
    private static function pareceCodigo(string $texto): bool
    {
        return preg_match('/^\D{0,3}\d{3}[\s.-]?\d{3}\D{0,3}$|\b(?:c[oó]digo|telegram|token|pin)\b.{0,40}\b\d{3}[\s.-]?\d{3}\b/iu', $texto) === 1
            || preg_match('/(?<!\d)\d{6}(?!\d)/', $texto) === 1 && ! preg_match('/R\$|\b(?:valor|reais|nota|protocolo|contrato|cep)\b/iu', $texto);
    }

    /** @return list<int> */
    private function liberados(): array
    {
        return array_values(array_filter(array_map('intval', (array) config('central_ia.jarvis.assuntos'))));
    }

    private function cortar(string $t): string
    {
        return Str::limit(ProtecaoDeSegredos::texto(trim($t)), self::MAX_RESPOSTA);
    }
}
