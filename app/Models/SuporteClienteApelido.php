<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** O apelido de um cliente do Gestor, com o complemento que o Pedro leva ao atendimento ("torre Ipês"). */
class SuporteClienteApelido extends Model
{
    protected $table = 'suporte_cliente_apelidos';

    protected $fillable = ['gestor_cliente_id', 'apelido', 'apelido_chave', 'complemento'];

    /** Sem acento, caixa nem espaço sobrando: "Solar dos  Ipês" e "solar dos ipes" são o mesmo apelido. */
    public static function chave(string $apelido): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($apelido))));
    }

    protected static function booted(): void
    {
        static::saving(fn (self $a) => $a->apelido_chave = self::chave((string) $a->apelido));
    }
}
