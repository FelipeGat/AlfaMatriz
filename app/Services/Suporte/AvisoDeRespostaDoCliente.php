<?php

namespace App\Services\Suporte;

use App\Models\SuporteConversa;
use App\Services\AvisoNoTelegram;

/**
 * Avisa o grupo de alertas do Telegram quando o cliente responde (Felipe, 20/12/2026: ficar abrindo o Matriz
 * para ver se chegou mensagem era o problema). Só a PRIMEIRA mensagem depois de uma resposta do Pedro ou de
 * uma pessoa avisa: a rajada seguinte entra na mesma conversa sem novo aviso, que viraria spam no grupo.
 * Sai a qualquer hora, também fora do horário da equipe — é de propósito, o pedido é não precisar olhar —,
 * ao contrário dos outros alertas (AlertasDoSuporte), que seguem o horário. A conversa da casa (quem
 * consulta o Pedro) e a do Gestor não são atendimento e ficam de fora.
 */
class AvisoDeRespostaDoCliente
{
    /** Quanto do texto do cliente vai no aviso: o suficiente para decidir se abre o Matriz. */
    public const PREVIA = 140;

    public function __construct(private AvisoNoTelegram $telegram) {}

    /** Chamar ANTES de gravar a mensagem nova: depois, as duas datas empatam. */
    public static function ehPrimeiraDepoisDeResposta(SuporteConversa $c): bool
    {
        if (! $c->ultima_entrada_em) {
            return true; // conversa nova: a primeira fala do cliente
        }

        return (bool) $c->ultima_mensagem_em?->gt($c->ultima_entrada_em);
    }

    public function avisar(?SuporteConversa $c): bool
    {
        if (! $c || $c->situacao === 'gestor'
            || in_array(CanalWhatsApp::chave((string) $c->telefone), app(AcessoInterno::class)->chaves(), true)) {
            return false;
        }
        $texto = (string) $c->mensagens()->where('direcao', 'entrada')->reorder('id', 'desc')->value('texto');
        $previa = mb_strlen($texto) > self::PREVIA ? mb_substr($texto, 0, self::PREVIA).'…' : $texto;
        $quem = $c->nome_perfil ?: $c->telefoneLegivel();

        try {
            return $this->telegram->enviar('💬 <b>'.e($quem).'</b> respondeu ('.($c->situacao === 'humano' ? 'com uma pessoa' : 'com o Pedro').")\n"
                .($previa !== '' ? '<i>'.e($previa)."</i>\n" : '').e(route('suporte.conversas', $c->id)));
        } catch (\Throwable) {
            return false;
        }
    }
}
