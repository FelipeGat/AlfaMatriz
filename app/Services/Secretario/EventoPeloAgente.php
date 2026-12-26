<?php

namespace App\Services\Secretario;

use App\Models\SecretarioGoogleAgenda;
use App\Models\SecretarioGoogleConta;
use App\Models\SecretarioProposta;
use App\Models\User;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * O evento pedido por um agente (MCP), com os dados já separados em vez da frase.
 *
 * Usa a mesma proposta e a mesma confirmação da tela e do Telegram: é nela que
 * mora a trava que impede criar duas vezes. A diferença: o código do evento é
 * nosso, então repetir é inofensivo, e o evento é relido no Google no fim.
 */
class EventoPeloAgente
{
    /** Marca a proposta: o "sim" solto do Telegram não confirma o que a pessoa não viu lá. */
    public const ORIGEM = 'agente';

    public function __construct(private EventoGoogle $eventos, private Propostas $propostas) {}

    /** @return array{proposta: int, vale_ate: string, resumo: string} */
    public function propor(User $user, array $d): array
    {
        $this->exigirEscrita($user);
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d H:i', $d['data'].' '.$d['hora'], config('app.timezone'));
        if ($inicio->isPast()) {
            throw new RuntimeException('Esse horário já passou.');
        }
        $agenda = $this->agenda($user, $d['agenda'] ?? null);
        $dados = [
            'tipo' => 'evento_google', 'titulo' => trim($d['titulo']), 'quando' => $inicio->format('Y-m-d H:i:s'),
            'fim' => $inicio->addMinutes((int) ($d['duracao_min'] ?? 60))->format('Y-m-d H:i:s'),
            'so_data' => false, 'recorrencia' => null, 'inequivoco' => false, 'avisos' => [],
            'agenda_id' => $agenda->id, 'agenda_nome' => $agenda->nome,
            // O código do evento no Google já nasce aqui: é o que torna a repetição inofensiva.
            'google_id' => bin2hex(random_bytes(16)),
        ];
        $p = SecretarioProposta::create([
            'user_id' => $user->id, 'origem' => self::ORIGEM, 'texto' => $dados['titulo'], 'dados' => $dados,
            'expira_em' => now()->addMinutes(SecretarioProposta::VALIDADE_MIN),
        ]);

        return ['proposta' => $p->id, 'vale_ate' => $p->expira_em->toIso8601String(), 'resumo' => $this->eventos->resumo($user, $dados)];
    }

    /** @return array{criado: bool, conferido: bool, mensagem: string, link: ?string} */
    public function confirmar(User $user, int $numero): array
    {
        // Só a proposta que este caminho criou: a da tela ou do Telegram é confirmada lá.
        $p = SecretarioProposta::de($user)->where('origem', self::ORIGEM)->find($numero)
            ?? throw new RuntimeException('Não há proposta '.$numero.' para confirmar.');

        if ($p->status === SecretarioProposta::PENDENTE) {
            $this->exigirEscrita($user);
        }
        $r = $this->propostas->confirmar($user, $p);
        if (! $r['item']) {
            throw new RuntimeException($r['mensagem']);
        }

        $conta = SecretarioGoogleConta::where('user_id', $user->id)->first();
        $agenda = SecretarioGoogleAgenda::where('user_id', $user->id)->find($p->dados['agenda_id']);
        $achado = $conta && $agenda ? $this->eventos->relido($conta, $agenda, $p->dados) : null;
        $link = $achado['htmlLink'] ?? null;

        return [
            'criado' => true, 'conferido' => $achado !== null,
            'mensagem' => $r['mensagem'].($achado ? ' Conferido: está no Google.' : ' Mas não consegui conferir no Google: olhe na agenda.'),
            'link' => is_string($link) && str_starts_with($link, 'https://') ? $link : null,
        ];
    }

    private function exigirEscrita(User $user): void
    {
        if (! $this->eventos->disponivel($user)) {
            throw new RuntimeException(SecretarioGoogleConta::where('user_id', $user->id)->first()?->pelaMaquina()
                ? 'O Matriz só lê a sua agenda do Google, pela máquina. Para criar eventos, conecte a conta em Secretário → Configurações.'
                : 'O Google Agenda não está conectado (Secretário → Configurações).');
        }
    }

    private function agenda(User $user, ?string $nome): SecretarioGoogleAgenda
    {
        $agendas = SecretarioGoogleAgenda::where('user_id', $user->id)->orderBy('id')->get();
        if (filled($nome)) {
            // Nome que não bate não vira a padrão em silêncio: o evento iria para a empresa errada.
            $iguais = $agendas->filter(fn ($a) => mb_strtolower($a->nome) === mb_strtolower(trim($nome)));
            if ($iguais->count() > 1) {
                throw new RuntimeException('Há mais de uma agenda chamada "'.$nome.'". Renomeie uma delas no Google para eu saber qual é.');
            }

            return $iguais->first()
                ?? throw new RuntimeException('Não há agenda "'.$nome.'". As suas são: '.$agendas->pluck('nome')->implode(', ').'.');
        }

        return $agendas->firstWhere('padrao', true) ?? $agendas->firstWhere('primaria', true) ?? $agendas->first()
            ?? throw new RuntimeException('Nenhuma agenda do Google foi lida ainda.');
    }
}
