<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quem acessou qual computador de cliente, e quando (AlfaRoom, 10/12/2026).
 *
 * Nasce no clique em "Acessar": é o único momento que o Matriz vê, porque o
 * RustDesk gratuito não avisa quando a sessão termina. O fim vem do botão
 * "Encerrar"; esquecido aberto, `alfaroom:fechar-acessos-esquecidos` fecha e
 * marca `fim_automatico`, para a tela dizer "sem fim informado" em vez de
 * inventar uma duração.
 */
class AcessoRemoto extends Model
{
    protected $table = 'acessos_remotos';

    /** Depois disso aberto, ninguém está mais no computador: esqueceram de encerrar. */
    public const HORAS_ATE_FECHAR_SOZINHO = 4;

    protected $fillable = [
        'cliente_computador_id', 'cliente_id', 'user_id', 'apelido', 'rustdesk_id',
        'iniciado_em', 'encerrado_em', 'fim_automatico',
    ];

    protected function casts(): array
    {
        return [
            'iniciado_em' => 'datetime',
            'encerrado_em' => 'datetime',
            'fim_automatico' => 'boolean',
        ];
    }

    public function computador(): BelongsTo
    {
        return $this->belongsTo(ClienteComputador::class, 'cliente_computador_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function scopeEmAndamento(Builder $q): Builder
    {
        return $q->whereNull('encerrado_em');
    }

    public function estaAberto(): bool
    {
        return $this->encerrado_em === null;
    }

    public static function legivel(?string $numero): string
    {
        // Agrupa de trás para a frente, como o próprio RustDesk mostra: o ID de
        // 10 dígitos é "1 897 227 645", e não "189 722 764 5".
        return strrev(trim(chunk_split(strrev((string) $numero), 3, ' ')));
    }

    /**
     * Abre o registro e devolve o acesso. Copia número, apelido e cliente:
     * tirar o computador do cadastro depois não pode esvaziar o histórico.
     */
    public static function iniciar(ClienteComputador $computador, User $quem): self
    {
        return self::create([
            'cliente_computador_id' => $computador->id,
            'cliente_id' => $computador->cliente_id,
            'user_id' => $quem->id,
            'apelido' => $computador->apelido,
            'rustdesk_id' => $computador->rustdesk_id,
            'iniciado_em' => now(),
        ]);
    }

    /** @return int quantos fechou */
    public static function fecharEsquecidos(): int
    {
        return self::emAndamento()
            ->where('iniciado_em', '<=', now()->subHours(self::HORAS_ATE_FECHAR_SOZINHO))
            ->update(['encerrado_em' => now(), 'fim_automatico' => true, 'updated_at' => now()]);
    }
}
