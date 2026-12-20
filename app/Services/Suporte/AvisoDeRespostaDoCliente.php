<?php

namespace App\Services\Suporte;

use App\Models\SuporteConversa;
use App\Services\AvisoNoTelegram;
use Illuminate\Support\Facades\Log;

/**
 * Acompanhamento das conversas pelo grupo de alertas do Telegram (Felipe, 20/12/2026: ficar abrindo o Matriz
 * para ver se chegou mensagem era o problema). Com o Pedro, cada mensagem do cliente e cada resposta dele
 * avisam. Com uma pessoa, só a PRIMEIRA mensagem depois de uma resposta: quem atende já está na conversa.
 * Sai a qualquer hora, também fora do horário da equipe — é de propósito, o pedido é não precisar olhar —,
 * ao contrário dos outros alertas (AlertasDoSuporte), que seguem o horário. Número da lista de acesso
 * interno também avisa (Felipe, 20/12/2026: o teste dele com o 8445 não avisava, e ele quer testar
 * com o próprio número). Só a conversa do Gestor fica de fora.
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
        if (! $c || $c->situacao === 'gestor') {
            return false;
        }
        $texto = (string) $c->mensagens()->where('direcao', 'entrada')->reorder('id', 'desc')->value('texto');

        return $this->postar($c, '💬 Nova mensagem do cliente <b>%s</b> ('.($c->situacao === 'humano' ? 'com uma pessoa' : 'com o Pedro').')', $texto);
    }

    public function avisarRespostaDoPedro(SuporteConversa $c, string $texto): bool
    {
        return $this->postar($c, '🤖 Nova resposta do Pedro para <b>%s</b>', $texto);
    }

    private function postar(SuporteConversa $c, string $titulo, string $texto): bool
    {
        $previa = mb_strlen($texto) > self::PREVIA ? mb_substr($texto, 0, self::PREVIA).'…' : $texto;

        try {
            return $this->telegram->enviar(sprintf($titulo, e($c->nome_perfil ?: $c->telefoneLegivel()))."\n"
                .($previa !== '' ? '<i>'.e($previa)."</i>\n" : '').e(route('suporte.conversas', $c->id)));
        } catch (\Throwable $e) {
            // Só o tipo, como em AvisoNoTelegram: a mensagem do erro pode carregar o texto do cliente.
            Log::warning('Aviso de conversa no Telegram falhou.', ['conversa' => $c->id, 'tipo' => $e::class]);

            return false;
        }
    }
}
