<?php

namespace App\Services\Suporte;

use App\Services\AvisoNoTelegram;

/**
 * Os avisos do suporte (Pedro) vão para um bot e um grupo PRÓPRIOS
 * (`TELEGRAM_SUPORTE_BOT_TOKEN`, `TELEGRAM_SUPORTE_CHAT_ID`), e não para as
 * chaves do vigia de logs (T-822). O dono decidiu em 08/10/2026 que o vigia
 * não avisa no Telegram — a tarefa no quadro basta —, e as chaves eram as
 * mesmas: ligar o suporte ligaria o vigia junto. Sem cair nas do vigia quando
 * as daqui faltam, de propósito: suporte sem chave fica calado, como antes.
 */
class AvisoNoTelegramDoSuporte extends AvisoNoTelegram
{
    protected const CONFIG = 'services.telegram_suporte';
}
