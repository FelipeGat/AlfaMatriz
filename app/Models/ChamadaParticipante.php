<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Cada entrada numa chamada do AlfaRoom: quem (o nome que a pessoa deu, ou o
 * usuário do Matriz) e quando. É o registro da chamada — sem gravação, é tudo
 * o que fica dela.
 */
class ChamadaParticipante extends Model
{
    protected $fillable = ['chamada_id', 'user_id', 'nome', 'identidade', 'entrou_em', 'chave', 'visto_em', 'saiu_em'];

    protected $hidden = ['chave'];

    protected function casts(): array
    {
        return ['entrou_em' => 'datetime', 'visto_em' => 'datetime', 'saiu_em' => 'datetime'];
    }

    /**
     * Abre a entrada e devolve a chave da presença, que só o navegador de quem
     * entrou conhece (aqui fica o hash). É com ela que ele diz "continuo aqui"
     * e "saí" — o cliente não tem login para isso.
     *
     * @return array{0: self, 1: string}
     */
    public static function abrir(Chamada $chamada, ?User $usuario, string $nome, string $identidade): array
    {
        $chave = Str::random(40);

        $p = self::create([
            'chamada_id' => $chamada->id,
            'user_id' => $usuario?->id,
            'nome' => mb_substr($nome, 0, 60),
            'identidade' => $identidade,
            'entrou_em' => now(),
            'visto_em' => now(),
            'chave' => hash('sha256', $chave),
        ]);

        return [$p, $chave];
    }

    public static function daChave(Chamada $chamada, ?string $chave): ?self
    {
        if (! is_string($chave) || strlen($chave) !== 40) {
            return null;
        }

        return self::where('chamada_id', $chamada->id)->where('chave', hash('sha256', $chave))->first();
    }

    /** "Continuo aqui", ou "saí". Depois de sair, o sinal atrasado não reabre. */
    public function sinal(bool $saindo): void
    {
        if ($this->saiu_em) {
            return;
        }

        $this->update($saindo ? ['saiu_em' => now()] : ['visto_em' => now()]);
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
