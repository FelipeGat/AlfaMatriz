<?php

namespace App\Services\Suporte;

use App\Http\Controllers\SuporteConversasController;
use App\Models\SuporteConversa;
use App\Services\AvisoNoTelegram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * O que o dono quer saber no Telegram do suporte (Felipe, 30/11/2026, véspera de o WhatsApp do Matriz virar o
 * canal oficial): cliente mais de 1 hora sem resposta, fila com mais de 3 conversas e quem escreveu ontem e
 * ficou sem resposta. Vai ao grupo de alertas, "para todos verem"; fora do horário da equipe só o
 * resumo da abertura, porque o cliente já recebeu a resposta automática. O aviso de quem pede uma
 * pessoa sai na passagem (Transferencia::avisarPassagem), e o lembrete da fila segue com Transferencia::lembrarFila:
 * a conversa que ele já cobra não ganha um segundo aviso de 1 hora.
 */
class AlertasDoSuporte
{
    public const HORA_MINUTOS = 60;

    /** Fila acima disto avisa: a 4ª conversa é a que cruza. */
    public const FILA_LIMITE = 3;

    public function __construct(private AvisoNoTelegram $telegram) {}

    /** @return int quantos avisos saíram */
    public function rodar(): int
    {
        if (! Horario::aberto()) {
            return 0;
        }

        // O resumo primeiro: ele marca o que cobre, e o aviso de 1 hora não repete a mesma conversa na abertura.
        return $this->resumoDaAbertura() + $this->umaHora() + $this->fila();
    }

    /**
     * Conversas em que o cliente falou por último e ninguém respondeu, com a hora da última mensagem dele.
     * Mesma definição da tela (SuporteConversasController::atrasada), sem a conversa do Gestor nem a lista
     * da casa, que consulta o Pedro e não é atendimento. Os avisos do dia ficam no prazo do WhatsApp; o resumo da
     * abertura alcança a sexta à noite na segunda (Transferencia::ULTIMO_AVISO_HORAS).
     *
     * @return Collection<int, SuporteConversa>
     */
    private function semResposta(int $horas = SuporteConversa::JANELA_HORAS): Collection
    {
        $casa = app(AcessoInterno::class)->chaves();

        return SuporteConversa::where('situacao', '!=', 'gestor')->whereNotNull('ultima_entrada_em')
            ->where('ultima_entrada_em', '>', now()->subHours($horas))->get()
            ->filter(fn (SuporteConversa $c) => (! $c->ultima_mensagem_em || $c->ultima_entrada_em->gte($c->ultima_mensagem_em))
                && ! in_array(CanalWhatsApp::chave((string) $c->telefone), $casa, true))
            ->values();
    }

    /** Mais de 1 hora sem resposta, com o Pedro ou parada em quem não pegou. Um aviso por espera, numa mensagem só. */
    private function umaHora(): int
    {
        $limite = now()->subMinutes(self::HORA_MINUTOS);
        $velhas = $this->semResposta()
            // A fila das pessoas já é cobrada pelo lembrete, com o prazo do WhatsApp.
            ->filter(fn (SuporteConversa $c) => $c->ultima_entrada_em->lte($limite) && ! ($c->situacao === 'humano' && $c->fila_desde)
                && ! $c->alerta_hora_em?->eq($c->ultima_entrada_em));
        if ($velhas->isEmpty()) {
            return 0;
        }
        $linhas = $velhas->map(fn (SuporteConversa $c) => '• '.e($this->quem($c)).' — esperando há '.self::tempo($c->ultima_entrada_em)
            .' ('.($c->situacao === 'humano' ? 'com uma pessoa' : 'com o Pedro').")\n  ".e(route('suporte.conversas', $c->id)));
        $this->enviar('⏰ <b>Mais de 1 hora sem resposta no suporte</b>'."\n".$linhas->implode("\n"));
        $velhas->each(fn (SuporteConversa $c) => $c->update(['alerta_hora_em' => $c->ultima_entrada_em]));

        return $velhas->count();
    }

    /**
     * Fila acima de 3: quem pediu uma pessoa e quem espera o Pedro há mais de 15 min. Avisa ao cruzar e só
     * volta a avisar depois que a fila baixar até o limite, para não repetir a cada minuto.
     */
    private function fila(): int
    {
        $espera = now()->subMinutes(SuporteConversasController::ESPERA_MINUTOS);
        $fila = $this->semResposta()->filter(fn (SuporteConversa $c) => ($c->situacao === 'humano' && $c->fila_desde) || $c->ultima_entrada_em->lt($espera));
        if ($fila->count() <= self::FILA_LIMITE) {
            Cache::forget('suporte:alerta-fila');

            return 0;
        }
        if (Cache::has('suporte:alerta-fila')) {
            return 0;
        }
        Cache::put('suporte:alerta-fila', true, now()->addDay());
        $linhas = $fila->map(fn (SuporteConversa $c) => '• '.e($this->quem($c)).' — '.($c->situacao === 'humano' ? 'pediu uma pessoa' : 'com o Pedro').', desde '.self::hora($c->ultima_entrada_em));
        $this->enviar('📥 <b>'.$fila->count().' conversas esperando no suporte</b> (mais de '.self::FILA_LIMITE.")\n".$linhas->implode("\n")."\n".e(route('suporte.conversas')));

        return 1;
    }

    /**
     * Na primeira rodada de cada dia útil: quem escreveu antes da abertura e continua sem resposta (ontem à tarde,
     * a noite, o fim de semana). Sem ninguém, não manda nada. Marca o aviso de 1 hora, que ficaria repetido.
     */
    private function resumoDaAbertura(): int
    {
        $chave = 'suporte:resumo:'.now()->toDateString();
        if (! Cache::add($chave, true, now()->addDay())) {
            return 0;
        }
        $abertura = now()->copy()->setTimeFromTimeString((string) config('services.suporte_pedro.inicio', '08:00'));
        $antigas = $this->semResposta(Transferencia::ULTIMO_AVISO_HORAS)->filter(fn (SuporteConversa $c) => $c->ultima_entrada_em->lt($abertura))->sortBy('ultima_entrada_em');
        if ($antigas->isEmpty()) {
            return 0;
        }
        $linhas = $antigas->map(fn (SuporteConversa $c) => '• '.e($this->quem($c)).' — última mensagem '.self::hora($c->ultima_entrada_em)
            .' ('.($c->situacao === 'humano' ? 'com uma pessoa' : 'com o Pedro').")\n  ".e(route('suporte.conversas', $c->id)));
        $this->enviar('🌅 <b>Clientes que escreveram antes da abertura e seguem sem resposta</b>'."\n".$linhas->implode("\n"));
        $antigas->each(fn (SuporteConversa $c) => $c->update(['alerta_hora_em' => $c->ultima_entrada_em]));

        return 1;
    }

    private function enviar(string $html): void
    {
        $this->telegram->enviar($html);
    }

    private function quem(SuporteConversa $c): string
    {
        return $c->nome_perfil ?: $c->telefoneLegivel();
    }

    /** "14:51", ou "14:51 de 29/11" quando não é hoje. */
    private static function hora(Carbon $quando): string
    {
        $quando = $quando->copy()->setTimezone(config('app.timezone'));

        return $quando->format('H:i').($quando->isSameDay(now()->setTimezone(config('app.timezone'))) ? '' : ' de '.$quando->format('d/m'));
    }

    /** "15 min", "2 h 10 min": sem depender do idioma do servidor. */
    private static function tempo(Carbon $desde): string
    {
        $min = max(1, (int) floor($desde->diffInMinutes(now(), true)));

        return $min < 60 ? "{$min} min" : intdiv($min, 60).' h'.($min % 60 ? ' '.($min % 60).' min' : '');
    }
}
