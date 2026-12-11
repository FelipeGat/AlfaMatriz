<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Uma sala do Room (ex-AlfaRoom; 10/12/2026): voz, vídeo, tela e chat no
 * navegador. Sem gravação (decisão do dono): guarda só quem entrou, quando, e
 * quem está dentro agora. O chat não é guardado: passa pela própria sala.
 *
 * Dois jeitos de existir (dono, 10/12/2026: "as duas coisas"):
 * - com cliente: criada na hora, com link que o cliente abre sem login. O
 *   link vale enquanto a sala não termina. "Encerrar para todos" fecha;
 *   esquecida aberta, `alfaroom:fechar-acessos-esquecidos` fecha depois de
 *   {@see self::HORAS_ATE_FECHAR_SOZINHO} horas, para um link antigo no
 *   WhatsApp não continuar abrindo a sala.
 * - fixa da equipe ({@see self::FIXAS}): sempre aberta, sem link de fora,
 *   ninguém encerra. Entra-se com um clique.
 */
class Chamada extends Model
{
    /** O tipo decide o começo e o arranjo; a sala é a mesma. */
    public const TIPOS = [
        'suporte' => 'Suporte',
        'audio' => 'Áudio',
        'treinamento' => 'Treinamento',
        'reuniao' => 'Reunião',
    ];

    /** As salas da equipe. A chave é também o tipo. */
    public const FIXAS = [
        'reuniao' => 'Reunião',
        'audio' => 'Áudio',
    ];

    public const HORAS_ATE_FECHAR_SOZINHO = 4;

    /**
     * Quem não deu sinal neste tempo saiu. O navegador avisa a cada 20 s; a
     * folga cobre um aviso perdido e a aba de fundo, que o navegador atrasa.
     */
    public const SEGUNDOS_DE_PRESENCA = 50;

    /** O "já vou" vale enquanto a espera é a mesma, não para a próxima. */
    private const MINUTOS_DO_RECADO = 15;

    /** Sem 0/o, 1/l/i: o cliente pode ter de ditar o link pelo telefone. */
    private const LETRAS = 'abcdefghjkmnpqrstuvwxyz23456789';

    protected $fillable = [
        'codigo', 'cliente_id', 'tipo', 'criada_por_id', 'abrir_acesso',
        'iniciada_em', 'encerrada_em', 'fim_automatico', 'fixa', 'recado', 'recado_em',
    ];

    protected function casts(): array
    {
        return [
            'abrir_acesso' => 'boolean',
            'iniciada_em' => 'datetime',
            'encerrada_em' => 'datetime',
            'fim_automatico' => 'boolean',
            'recado_em' => 'datetime',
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

    /** Quem está dentro agora: entrou, não saiu e deu sinal há pouco. */
    public function presentes(): HasMany
    {
        return $this->hasMany(ChamadaParticipante::class)
            ->whereNull('saiu_em')
            ->where('visto_em', '>=', now()->subSeconds(self::SEGUNDOS_DE_PRESENCA))
            ->orderBy('entrou_em');
    }

    public function scopeEmAndamento(Builder $q): Builder
    {
        return $q->whereNull('encerrada_em');
    }

    public function scopeComClientes(Builder $q): Builder
    {
        return $q->whereNull('fixa');
    }

    /**
     * A sala fixa da equipe, criada no primeiro acesso. Dois abrindo a tela
     * juntos batem na unique de `fixa`; quem perde pega a que o outro criou.
     */
    public static function fixa(string $chave, User $quem): self
    {
        abort_unless(isset(self::FIXAS[$chave]), 404);

        try {
            return self::firstOrCreate(['fixa' => $chave], [
                'codigo' => self::novoCodigo(),
                'tipo' => $chave,
                'criada_por_id' => $quem->id,
                'iniciada_em' => now(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return self::where('fixa', $chave)->firstOr(fn () => throw $e);
        }
    }

    public function ehFixa(): bool
    {
        return $this->fixa !== null;
    }

    public function estaAberta(): bool
    {
        return $this->encerrada_em === null;
    }

    public function temVideo(): bool
    {
        return $this->tipo !== 'audio';
    }

    /** O título nas telas: o nome do cliente, ou o da sala da equipe. */
    public function titulo(): string
    {
        if ($this->ehFixa()) {
            return self::FIXAS[$this->fixa] ?? $this->fixa;
        }

        return $this->cliente?->nome_exibicao ?? 'Cliente removido';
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

    /** O "já vou" de quem atende, enquanto vale. */
    public function recadoAtual(): ?string
    {
        return $this->recado && $this->recado_em?->gt(now()->subMinutes(self::MINUTOS_DO_RECADO))
            ? $this->recado
            : null;
    }

    /**
     * O cliente está dentro e ninguém da Alfa: é o "esperando" da lista e do
     * aviso. Pede `presentes` carregado (ou carrega).
     */
    public function esperando(): bool
    {
        $presentes = $this->presentes;

        return $presentes->contains(fn ($p) => $p->convidado())
            && ! $presentes->contains(fn ($p) => ! $p->convidado());
    }

    /** Há quanto tempo o primeiro cliente que está dentro chegou. */
    public function esperandoDesde(): ?Carbon
    {
        return $this->presentes->first(fn ($p) => $p->convidado())?->entrou_em;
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

    /** @return int quantas fechou. As da equipe ficam: sempre abertas é o que elas são. */
    public static function fecharEsquecidas(): int
    {
        return self::emAndamento()->comClientes()
            ->where('iniciada_em', '<=', now()->subHours(self::HORAS_ATE_FECHAR_SOZINHO))
            ->update(['encerrada_em' => now(), 'fim_automatico' => true, 'updated_at' => now()]);
    }
}
