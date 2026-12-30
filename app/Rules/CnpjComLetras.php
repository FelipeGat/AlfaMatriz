<?php

namespace App\Rules;

use App\Support\Documento;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Mistura de letra e número só passa se for um CNPJ de verdade: errar um
 * caractere dele gravaria um documento que não é de ninguém.
 *
 * O que só tem número não é conferido, como sempre foi, e o que já estava
 * gravado também não: há cadastro antigo com texto no campo, e travá-lo aqui
 * impediria de trocar até o telefone.
 */
class CnpjComLetras implements ValidationRule
{
    public function __construct(private readonly ?string $gravado = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && $value !== $this->gravado && Documento::malformado($value)) {
            $fail('CNPJ inválido. Confira as letras e os números.');
        }
    }
}
