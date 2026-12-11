<?php

namespace App\Services\AlfaRoom;

use App\Models\Chamada;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A conversa do Matriz com o LiveKit, o servidor de chamada (o mesmo do
 * emissor). Duas coisas só: o passe de entrada na sala e o fim da sala.
 *
 * O passe é um JWT HS256 no formato do LiveKit (`iss` = chave da API), feito
 * à mão como no emissor: uma biblioteca para meia dúzia de linhas não paga a
 * dependência.
 */
class LiveKit
{
    /** O passe vale o mesmo que a chamada aberta: depois disso a chamada fecha sozinha. */
    private const VALIDADE = Chamada::HORAS_ATE_FECHAR_SOZINHO * 3600;

    public static function configurado(): bool
    {
        return filled(config('alfaroom.livekit.url'))
            && filled(config('alfaroom.livekit.key'))
            && filled(config('alfaroom.livekit.secret'));
    }

    public static function url(): string
    {
        return (string) config('alfaroom.livekit.url');
    }

    /** A origem do servidor para a CSP: o navegador fala com ele por wss e https. */
    public static function origens(): array
    {
        $partes = parse_url(self::url());

        if (empty($partes['host'])) {
            return [];
        }

        $hospedeiro = $partes['host'].(isset($partes['port']) ? ':'.$partes['port'] : '');

        return ["wss://{$hospedeiro}", "https://{$hospedeiro}"];
    }

    /**
     * Passe de entrada. Todos falam, aparecem e mostram a tela, cliente e
     * atendente: no treinamento quem mostra a tela é ora um, ora outro. Na
     * sala de áudio, só a voz — o servidor recusa câmera mesmo que alguém a
     * ligue por fora da tela.
     *
     * `canPublishData` é o chat: as mensagens passam pela sala, de navegador a
     * navegador, e não ficam guardadas em lugar nenhum (dono, 10/12/2026: "some
     * ao fim").
     */
    public static function passe(Chamada $chamada, string $identidade, string $nome, bool $convidado): string
    {
        return self::assinar([
            'sub' => $identidade,
            'name' => $nome,
            'metadata' => json_encode(['convidado' => $convidado]),
            'video' => [
                'room' => $chamada->sala(),
                'roomJoin' => true,
                'canPublish' => true,
                'canSubscribe' => true,
                'canPublishData' => true,
                'canPublishSources' => $chamada->temVideo()
                    ? ['camera', 'microphone', 'screen_share', 'screen_share_audio']
                    : ['microphone'],
            ],
        ]);
    }

    /**
     * Fecha a sala no servidor: quem ainda estava dentro cai na hora, em vez de
     * continuar falando numa chamada que o Matriz já deu por encerrada. Falhar
     * aqui não impede o encerramento — o link já não dá passe novo, e o LiveKit
     * apaga sozinho a sala que fica vazia.
     */
    public static function encerrarSala(Chamada $chamada): bool
    {
        if (! self::configurado()) {
            return false;
        }

        try {
            return Http::timeout(5)
                ->withToken(self::assinar(['video' => ['room' => $chamada->sala(), 'roomCreate' => true]], 60))
                ->post(self::api().'/twirp/livekit.RoomService/DeleteRoom', ['room' => $chamada->sala()])
                ->successful();
        } catch (Throwable $e) {
            Log::warning('AlfaRoom: não consegui fechar a sala no LiveKit', ['sala' => $chamada->sala(), 'erro' => $e->getMessage()]);

            return false;
        }
    }

    private static function api(): string
    {
        $api = (string) config('alfaroom.livekit.api');

        if ($api === '') {
            $api = preg_replace('#^ws(s?)://#', 'http$1://', self::url());
        }

        return rtrim($api, '/');
    }

    private static function assinar(array $dados, int $validade = self::VALIDADE): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $corpo = $dados + [
            'iss' => (string) config('alfaroom.livekit.key'),
            'nbf' => now()->timestamp - 10,
            'exp' => now()->timestamp + $validade,
        ];
        $inicio = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])).'.'.$b64(json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $inicio.'.'.$b64(hash_hmac('sha256', $inicio, (string) config('alfaroom.livekit.secret'), true));
    }
}
