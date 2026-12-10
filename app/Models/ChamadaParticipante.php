<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cada entrada numa chamada do AlfaRoom: quem (o nome que a pessoa deu, ou o
 * usuário do Matriz) e quando. É o registro da chamada — sem gravação, é tudo
 * o que fica dela.
 */
class ChamadaParticipante extends Model
{
    protected $fillable = ['chamada_id', 'user_id', 'nome', 'identidade', 'entrou_em'];

    protected function casts(): array
    {
        return ['entrou_em' => 'datetime'];
    }

    public function chamada(): BelongsTo
    {
        return $this->belongsTo(Chamada::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function convidado(): bool
    {
        return $this->user_id === null;
    }
}
