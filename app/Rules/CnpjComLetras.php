<?php

namespace App\Rules;

use App\Support\Documento;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Documento com letra só passa se for um CNPJ de verdade: errar um caractere
 * dele faria a limpeza cair na regra dos dígitos e gravar um pedaço do número.
 *
 * O que só tem número não é conferido, como sempre foi: há cadastro antigo com
 * número incompleto, e travá-lo aqui impediria de editar o resto da ficha.
 */
class CnpjComLetras implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $doc = Documento::semMascara($value);

        if (! preg_match('/\p{L}/u', $doc)) {
            return;
        }

        if (! Documento::ehCnpjComLetras($doc) || ! Documento::digitosConferem($doc)) {
            $fail('CNPJ inválido. Confira as letras e os números.');
        }
    }
}
