<?php

namespace App\Console\Commands;

use App\Services\Suporte\CanalWhatsApp;
use App\Services\Suporte\Cobranca;
use App\Services\Suporte\Pedro;
use App\Services\Suporte\TutoriaisDoPedro;
use Illuminate\Console\Command;

/** O Pedro a cada minuto (docs/specs/suporte-pedro-whatsapp): a fila da abertura e a resposta de reserva. */
class SuportePedro extends Command
{
    protected $signature = 'suporte:pedro';

    protected $description = 'Põe na fila quem escreveu fora do horário, responde sem IA o pedido que venceu e cobra os atendimentos críticos';

    public function handle(Pedro $pedro, Cobranca $cobranca, TutoriaisDoPedro $tutoriais, CanalWhatsApp $canal): int
    {
        $vencidos = $pedro->vencidos();
        // Os vídeos de tutorial que nenhuma máquina mandou no prazo (pedro-tutoriais-em-video, Decision 5).
        $vencidos += $tutoriais->vencidos($canal);
        $enfileirados = $pedro->aguardando() + $pedro->retomar();
        $cobrados = $cobranca->rodar();
        // A fila de atendentes parada é lembrada (Felipe, 21/10/2026).
        $cobrados += app(\App\Services\Suporte\Transferencia::class)->lembrarFila();
        // Os avisos ao grupo do Telegram: 1 hora sem resposta, fila acima de 3 e o resumo da abertura (Felipe, 30/11/2026).
        $cobrados += app(\App\Services\Suporte\AlertasDoSuporte::class)->rodar();
        if ($vencidos || $enfileirados || $cobrados) {
            $this->info("Pedro: {$enfileirados} na fila, {$vencidos} respondido(s) sem IA, {$cobrados} atendimento(s) cobrado(s).");
        }

        return self::SUCCESS;
    }
}
