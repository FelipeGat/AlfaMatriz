<?php

namespace App\Console\Commands;

use App\Models\SuporteConversa;
use App\Services\Suporte\Encerramento;
use Illuminate\Console\Command;

/**
 * Limpeza das conversas de novembro, decidida pelo Felipe em 01/12/2026. Simula por padrão e só grava com
 * APPLY=1 (mesmo contrato dos scripts de produção). Casa a conversa pelo `gestor_conversa_id`, o número
 * "C<n>" do resumo de 01/12; o que não casar é listado e ignorado, nunca adivinhado.
 */
class SuporteEncerrarLote extends Command
{
    protected $signature = 'suporte:encerrar-lote';

    protected $description = 'Encerra sem pesquisa as conversas decididas em 01/12/2026 (simula; grava só com APPLY=1)';

    /** Mensagem ao Thaynnan: sai uma vez, ao encerrar, e só dentro da janela de 24 h. */
    public const AVISO_THAYNNAN = 'Olá! Passando para avisar que o problema do portão já foi resolvido. Qualquer coisa, é só chamar por aqui.';

    /** Conversas com a decisão "encerrar" (C73 leva o aviso; as demais, nenhum texto). */
    private const LOTE = [73 => 'Thaynnan (portão)', 53 => 'Evaldo (AlfaSync orientado por ligação)', 46 => 'Colégio 03/11 (resolvida)',
        48 => 'Patricia', 75 => 'Weliton', 52 => 'Leidiane', 69 => 'Dyanna', 60 => 'Priscila'];

    /** Testes: só quando o perfil for do Felipe Gat ou do Wallas; Alexandre e Suporte Invest esperam decisão. */
    private const TESTES = [42, 43, 44, 45, 47, 51, 54, 57, 58, 59, 61, 62, 63, 64, 65, 66, 68, 71, 72, 74, 76];

    /** Nunca entram: Geise (67, 70), Rafael (56) e Kessya (55, sem decisão). */
    private const FORA = [67, 70, 56, 55];

    public function handle(Encerramento $encerramento): int
    {
        $aplicar = getenv('APPLY') === '1';
        $this->info($aplicar ? 'APLICANDO' : 'SIMULAÇÃO (nada é gravado; use APPLY=1)');
        $feitos = 0;
        foreach (array_merge(array_keys(self::LOTE), self::TESTES) as $id) {
            $c = SuporteConversa::where('gestor_conversa_id', $id)->first();
            $rotulo = self::LOTE[$id] ?? 'teste';
            if (! $c) {
                $this->warn("C{$id} ({$rotulo}): não encontrada, ignorada");

                continue;
            }
            if (in_array($id, self::FORA, true)) {
                continue;
            }
            if (! isset(self::LOTE[$id]) && ! preg_match('/felipe\s*gat|wallas/i', (string) $c->nome_perfil)) {
                $this->line("C{$id}: perfil não é do Felipe Gat nem do Wallas, deixada para decisão");

                continue;
            }
            $aviso = $id === 73 ? self::AVISO_THAYNNAN : null;
            $this->line("C{$id} ({$rotulo}) situação={$c->situacao} nao_lidas={$c->nao_lidas}".($aviso ? ' · enviaria: "'.$aviso.'"'.($c->janelaAberta() ? '' : ' (janela fechada: não sai)') : ''));
            if ($aplicar) {
                $enviado = $encerramento->encerrarSemPesquisa($c, $aviso);
                $this->info("  encerrada".($aviso ? ($enviado ? ', aviso enviado' : ', aviso NÃO enviado') : ''));
            }
            $feitos++;
        }
        $this->info("{$feitos} conversa(s) ".($aplicar ? 'encerrada(s)' : 'no lote'));

        return self::SUCCESS;
    }
}
