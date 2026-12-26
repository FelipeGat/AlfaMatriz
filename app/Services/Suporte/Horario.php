<?php

namespace App\Services\Suporte;

use Illuminate\Support\Carbon;

/**
 * O horário de atendimento: das 08:00 às 18:00, de segunda a sexta (Felipe, 31/10/2026;
 * até então começava às 07:00). Feriado ainda conta como dia útil: o Matriz não tem
 * cadastro de feriados.
 *
 * Até 31/10/2026 era também o horário do Pedro. Desde então ele atende o cliente novo a
 * qualquer hora ("todas aqui pelo Pedro", spec.md, Clarificações), e isto vale para o lado
 * das pessoas (o retorno no próximo horário, os lembretes da fila, a cobrança dos técnicos)
 * e para o cliente do cadastro, que fora daqui recebe o aviso fixo com o plantão.
 */
class Horario
{
    public static function aberto(?Carbon $quando = null): bool
    {
        $q = ($quando ?? now())->copy()->setTimezone(config('app.timezone'));
        if ($q->isWeekend()) {
            return false;
        }
        $hora = $q->format('H:i');

        return $hora >= self::inicio() && $hora < self::fim();
    }

    /**
     * Quando o atendimento volta a abrir, dito como a pessoa fala (Felipe, 13/12/2026: "amanhã de manhã", e não "no
     * próximo horário"): "hoje a partir das 08:00" antes de abrir num dia útil, "amanhã" ou o dia da semana depois.
     */
    public static function proximaAbertura(?Carbon $quando = null): string
    {
        $q = ($quando ?? now())->copy()->setTimezone(config('app.timezone'));
        if (! $q->isWeekend() && $q->format('H:i') < self::inicio()) {
            return 'hoje a partir das '.self::inicio();
        }
        $dia = $q->copy()->addDay();
        while ($dia->isWeekend()) {
            $dia->addDay();
        }
        // Só o fim de semana é pulado: o dia que não é amanhã é sempre a segunda-feira.
        $rotulo = $dia->isSameDay($q->copy()->addDay()) ? 'amanhã' : 'na segunda-feira';

        return $rotulo.' a partir das '.self::inicio();
    }

    /** "das 08:00 às 18:00": o mesmo ajuste em todo texto que fala do horário, para nenhum ficar para trás. */
    public static function faixa(): string
    {
        return 'das '.self::inicio().' às '.self::fim();
    }

    private static function inicio(): string
    {
        return (string) config('services.suporte_pedro.inicio', '08:00');
    }

    private static function fim(): string
    {
        return (string) config('services.suporte_pedro.fim', '18:00');
    }
}
