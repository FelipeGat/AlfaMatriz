<?php

namespace App\Support;

use App\Models\Tarefa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * O filtro por data das abas de Tarefas.
 *
 * Um campo só, em que cada opção já diz QUAL data e QUAL período ("Criadas nos
 * últimos 7 dias"). Dois selects, um para a data e outro para o período,
 * permitiriam combinação sem sentido ("atrasadas" pela data de criação) e
 * escolha pela metade, que não filtra nada e não explica por quê.
 */
class FiltroDeData
{
    private const CRIACAO = [
        'criada_hoje' => 'Criadas hoje',
        'criada_7d' => 'Criadas nos últimos 7 dias',
        'criada_30d' => 'Criadas nos últimos 30 dias',
        'criada_mes' => 'Criadas neste mês',
        'criada_datas' => 'Criadas entre…',
    ];

    // Prazo olha para a FRENTE: "7 dias" aqui é o que vence, não o que venceu.
    private const PRAZO = [
        'prazo_atrasadas' => 'Atrasadas',
        'prazo_hoje' => 'Vencem hoje',
        'prazo_7d' => 'Vencem nos próximos 7 dias',
        'prazo_30d' => 'Vencem nos próximos 30 dias',
        'prazo_mes' => 'Prazo neste mês',
        'prazo_datas' => 'Prazo entre…',
    ];

    private const ENCERRAMENTO = [
        'encerrada_hoje' => 'Encerradas hoje',
        'encerrada_7d' => 'Encerradas nos últimos 7 dias',
        'encerrada_30d' => 'Encerradas nos últimos 30 dias',
        'encerrada_mes' => 'Encerradas neste mês',
        'encerrada_datas' => 'Encerradas entre…',
    ];

    /**
     * As opções de cada aba, na ordem do select.
     *
     * No histórico, prazo não entra: a tarefa já foi entregue e nada mais
     * vence. No quadro, encerramento não entra: nada ali encerrou.
     *
     * @return array<string, string>
     */
    public static function opcoes(bool $noHistorico): array
    {
        return $noHistorico
            ? self::ENCERRAMENTO + self::CRIACAO
            : self::CRIACAO + self::PRAZO;
    }

    /**
     * O que veio na URL, já normalizado: valor inventado, data que não existe
     * ou intervalo sem nenhuma ponta viram "sem filtro".
     *
     * @return array{data: string, data_de: string, data_ate: string}
     */
    public static function ler(string $opcao, string $de, string $ate, bool $noHistorico): array
    {
        $vazio = ['data' => '', 'data_de' => '', 'data_ate' => ''];

        if (! array_key_exists($opcao, self::opcoes($noHistorico))) {
            return $vazio;
        }

        if (! str_ends_with($opcao, '_datas')) {
            return ['data' => $opcao] + $vazio;
        }

        $de = self::dataValida($de);
        $ate = self::dataValida($ate);

        if ($de === '' && $ate === '') {
            return $vazio;
        }

        // Datas trocadas viram o intervalo certo, como nos Leads e no Painel
        // Financeiro.
        if ($de !== '' && $ate !== '' && $ate < $de) {
            [$de, $ate] = [$ate, $de];
        }

        return ['data' => $opcao, 'data_de' => $de, 'data_ate' => $ate];
    }

    /**
     * @param  Builder<Tarefa>  $query
     * @param  array<string, mixed>  $filtros
     */
    public static function aplicar($query, array $filtros): void
    {
        if ($filtros['data'] === '') {
            return;
        }

        // A mesma regra do vermelho no card: em produção, o prazo foi cumprido.
        if ($filtros['data'] === 'prazo_atrasadas') {
            $query->where('status', '!=', 'em_producao')
                ->where(fn ($q) => $q
                    ->whereDate('prazo', '<', today())
                    ->orWhereDate('combinado_para', '<', today()));

            return;
        }

        [$campo] = explode('_', $filtros['data']);
        [$de, $ate] = self::intervalo($filtros);

        match ($campo) {
            'criada' => self::entre($query, 'tarefas.created_at', $de, $ate),
            // O prazo do time ou o combinado com o cliente: o card mostra os
            // dois, e quem pergunta "o que vence hoje" quer ambos.
            'prazo' => $query->where(fn ($q) => $q
                ->where(fn ($prazo) => self::entreDias($prazo, 'prazo', $de, $ate))
                ->orWhere(fn ($combinado) => self::entreDias($combinado, 'combinado_para', $de, $ate))),
            'encerrada' => self::encerradaEntre($query, $de, $ate),
        };
    }

    /** O filtro ligado, em palavras, para a pílula do quadro. */
    public static function rotulo(array $filtros): string
    {
        $opcao = $filtros['data'];
        $rotulo = (self::CRIACAO + self::PRAZO + self::ENCERRAMENTO)[$opcao] ?? $opcao;

        if (! str_ends_with($opcao, '_datas')) {
            return $rotulo;
        }

        $nome = str_replace(' entre…', '', $rotulo);
        $de = $filtros['data_de'] === '' ? null : Carbon::parse($filtros['data_de'])->format('d/m/Y');
        $ate = $filtros['data_ate'] === '' ? null : Carbon::parse($filtros['data_ate'])->format('d/m/Y');

        return match (true) {
            $ate === null => "{$nome} desde {$de}",
            $de === null => "{$nome} até {$ate}",
            default => "{$nome} de {$de} a {$ate}",
        };
    }

    /** @return array{0: ?Carbon, 1: ?Carbon} */
    private static function intervalo(array $filtros): array
    {
        [$campo, $periodo] = explode('_', $filtros['data']);
        $paraFrente = $campo === 'prazo';

        // "7 dias" conta o dia de hoje: hoje mais seis.
        $dias = fn (int $n) => $paraFrente
            ? [today(), today()->addDays($n - 1)->endOfDay()]
            : [today()->subDays($n - 1), today()->endOfDay()];

        return match ($periodo) {
            'hoje' => $dias(1),
            '7d' => $dias(7),
            '30d' => $dias(30),
            'mes' => [now()->startOfMonth(), now()->endOfMonth()],
            'datas' => [
                $filtros['data_de'] === '' ? null : Carbon::parse($filtros['data_de'])->startOfDay(),
                $filtros['data_ate'] === '' ? null : Carbon::parse($filtros['data_ate'])->endOfDay(),
            ],
        };
    }

    private static function entre($query, string $coluna, ?Carbon $de, ?Carbon $ate): void
    {
        $query->when($de, fn ($q) => $q->where($coluna, '>=', $de))
            ->when($ate, fn ($q) => $q->where($coluna, '<=', $ate));
    }

    // `whereDate` porque a coluna é DATE: o SQLite dos testes guarda a hora
    // junto e compararia texto com texto.
    private static function entreDias($query, string $coluna, ?Carbon $de, ?Carbon $ate): void
    {
        $query->when($de, fn ($q) => $q->whereDate($coluna, '>=', $de))
            ->when($ate, fn ($q) => $q->whereDate($coluna, '<=', $ate));
    }

    /**
     * Pelo ÚLTIMO encerramento, o mesmo de `Tarefa::encerradaEm()`: a tarefa
     * concluída, reaberta e concluída de novo é do mês em que acabou de vez.
     */
    private static function encerradaEntre($query, ?Carbon $de, ?Carbon $ate): void
    {
        $terminal = fn ($evento) => $evento->whereIn('para_status', Tarefa::STATUS_TERMINAIS);

        $query->where(fn ($q) => $q
            ->where(fn ($comEvento) => $comEvento
                ->whereHas('eventos', fn ($evento) => self::entre($terminal($evento), 'entrou_em', $de, $ate))
                ->when($ate, fn ($sub) => $sub
                    ->whereDoesntHave('eventos', fn ($evento) => $terminal($evento)->where('entrou_em', '>', $ate))))
            // Encerrada antes de existir linha do tempo: vale a última mexida.
            ->orWhere(fn ($semEvento) => self::entre(
                $semEvento->whereDoesntHave('eventos', $terminal), 'tarefas.updated_at', $de, $ate,
            )));
    }

    private static function dataValida(string $valor): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $p) && checkdate((int) $p[2], (int) $p[3], (int) $p[1])
            ? $valor
            : '';
    }
}
