<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Um computador do cliente com o RustDesk da Alfa (AlfaRoom, 10/12/2026).
 *
 * O número é guardado só com dígitos: o RustDesk mostra "418 220 913", o
 * cliente dita "418220913" pelo WhatsApp, e os dois precisam bater no `unique`
 * e na busca.
 */
class ClienteComputador extends Model
{
    protected $table = 'cliente_computadores';

    protected $fillable = ['cliente_id', 'apelido', 'rustdesk_id', 'criado_por_id'];

    protected function rustdeskId(): Attribute
    {
        return Attribute::set(fn (?string $valor) => $valor === null ? null : preg_replace('/\D/', '', $valor));
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function acessos(): HasMany
    {
        return $this->hasMany(AcessoRemoto::class);
    }

    public function ultimoAcesso(): HasOne
    {
        return $this->hasOne(AcessoRemoto::class)->latestOfMany('iniciado_em');
    }

    /** "418 220 913", como o RustDesk mostra na tela do cliente. */
    public function getNumeroLegivelAttribute(): string
    {
        return AcessoRemoto::legivel($this->rustdesk_id);
    }

    /** O endereço que abre o RustDesk de quem clica já conectando neste computador. */
    public function enderecoRustdesk(): string
    {
        return str_replace('{id}', $this->rustdesk_id, (string) config('alfaroom.rustdesk_url'));
    }
}
