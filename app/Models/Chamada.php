<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uma chamada do AlfaRoom (10/12/2026): voz, vídeo e tela com o cliente, por
 * um link que ele abre no navegador sem login. Sem gravação (decisão do dono):
 * guarda só quem entrou e quando.
 *
 * O link vale enquanto a chamada não termina. "Encerrar" fecha para todos;
 * esquecida aberta, `alfaroom:fechar-acessos-esquecidos` fecha depois de
 * {@see self::HORAS_ATE_FECHAR_SOZINHO} horas, para um link antigo no WhatsApp
 * não continuar abrindo a sala.
 */
class Chamada extends Model
{
    public const TIPOS = [
        'atendimento' => 'Atendimento',
        'treinamento' => 'Treinamento',
    ];

    public const HORAS_ATE_FECHAR_SOZINHO = 4;

    /** Sem 0/o, 1/l/i: o cliente pode ter de ditar o link pelo telefone. */
    private const LETRAS = 'abcdefghjkmnpqrstuvwxyz23456789';

    protected $fillable = [
        'codigo', 'cliente_id', 'tipo', 'criada_por_id', 'abrir_acesso',
        'iniciada_em', 'encerrada_em', 'fim_automatico',
    ];

    protected function casts(): array
    {
        return [
            'abrir_acesso' => 'boolean',
            'iniciada_em' => 'datetime',
            'encerrada_em' => 'datetime',
            'fim_automatico' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'codigo';
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function criadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'criada_por_id');
    }

    public function participantes(): HasMany
    {
        return $this->hasMany(ChamadaParticipante::class)->orderBy('entrou_em');
    }

    public function scopeEmAndamento(Builder $q): Builder
    {
        return $q->whereNull('encerrada_em');
    }

    public function estaAberta(): bool
    {
        return $this->encerrada_em === null;
    }

    /** O nome da sala no LiveKit. Prefixo para não cruzar com as salas do emissor, se o servidor for o mesmo. */
    public function sala(): string
    {
        return 'alfaroom-'.$this->codigo;
    }

    public function link(): string
    {
        return route('alfaroom.convidado', $this->codigo);
    }

    public function rotuloTipo(): string
    {
        return self::TIPOS[$this->tipo] ?? $this->tipo;
    }

    /** "xxxx-xxx-xxx": 10 letras de 31 (~10^15), aleatórias. */
    public static function novoCodigo(): string
    {
        do {
            $letras = '';
            for ($i = 0; $i < 10; $i++) {
                $letras .= self::LETRAS[random_int(0, strlen(self::LETRAS) - 1)];
            }
            $codigo = substr($letras, 0, 4).'-'.substr($letras, 4, 3).'-'.substr($letras, 7, 3);
        } while (self::where('codigo', $codigo)->exists());

        return $codigo;
    }

    /** @return int quantas fechou */
    public static function fecharEsquecidas(): int
    {
        return self::emAndamento()
            ->where('iniciada_em', '<=', now()->subHours(self::HORAS_ATE_FECHAR_SOZINHO))
            ->update(['encerrada_em' => now(), 'fim_automatico' => true, 'updated_at' => now()]);
    }
}
