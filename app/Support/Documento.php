<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * CPF e CNPJ, inclusive o CNPJ com letras (T-999).
 *
 * As doze primeiras posições do CNPJ novo aceitam letra; os dois dígitos
 * verificadores continuam números. Quem tirava "tudo o que não é número"
 * transformava 12ABC34501DE35 em 123450135, sem erro nenhum. A limpeza mora
 * num lugar só para nenhum ponto voltar a fazer isso por conta própria.
 *
 * Letra só conta como parte do documento quando o CNPJ inteiro confere, com os
 * dígitos verificadores. É o que separa 12ABC34501DE35 de "CPF 123.456.789-09",
 * que também soma catorze posições.
 */
class Documento
{
    /**
     * Sem máscara, letras em maiúsculas; null quando não sobra documento e
     * também quando ele está malformado: cortar as letras gravaria um número
     * que não é de ninguém. Quem precisa distinguir os dois usa `malformado`.
     */
    public static function limpar(?string $valor): ?string
    {
        if (self::malformado($valor)) {
            return null;
        }

        $doc = self::comLetras($valor) ?? preg_replace('/\D/', '', (string) $valor);

        return $doc === '' ? null : $doc;
    }

    /**
     * Mistura letras e números sem ser CNPJ com letras nem um CPF ou CNPJ
     * inteiro com texto em volta ("CPF 123.456.789-09", "12345678000190 matriz").
     */
    public static function malformado(?string $valor): bool
    {
        $semRotulo = self::semRotulo($valor);

        if (self::comLetras($valor) !== null || ! preg_match('/\p{L}/u', $semRotulo) || ! preg_match('/\d/', $semRotulo)) {
            return false;
        }

        return ! preg_match('/^\D*(\d{14}|\d{11})\D*$/', $semRotulo, $m)
            || (strlen($m[1]) === 11 && ! self::digitosConferem($m[1]));
    }

    /**
     * O CNPJ com letras vai limpo; qualquer outro valor volta como foi
     * digitado. É para os cadastros que sempre guardaram o texto da tela.
     */
    public static function limparSeTiverLetras(?string $valor): ?string
    {
        return self::comLetras($valor) ?? $valor;
    }

    /** Campo que não veio continua sem vir: criá-lo aqui apagaria o documento gravado. */
    public static function limparNoPedido(Request $request, string $campo): void
    {
        if (is_string($request->input($campo))) {
            $request->merge([$campo => self::limparSeTiverLetras($request->input($campo))]);
        }
    }

    /** "12.ABC.345/01DE-35"; o que não tem tamanho de CPF nem de CNPJ volta como veio. */
    public static function formatar(?string $valor): ?string
    {
        $doc = (string) self::limpar($valor);

        return match (strlen($doc)) {
            11 => preg_replace('/(.{3})(.{3})(.{3})(.{2})/', '$1.$2.$3-$4', $doc),
            14 => preg_replace('/(.{2})(.{3})(.{3})(.{4})(.{2})/', '$1.$2.$3/$4-$5', $doc),
            default => $valor,
        };
    }

    /**
     * O pedaço de CNPJ com letras que alguém digitou numa busca ("12.abc.345"),
     * ou null quando a busca não mistura letra e número: aí a busca por dígitos
     * ou por nome já resolve.
     */
    public static function trechoComLetras(string $busca): ?string
    {
        $junto = self::semMascara($busca);

        return preg_match('/^(?=.*[A-Z])(?=.*\d)[A-Z\d]{3,14}$/', $junto) ? $junto : null;
    }

    /**
     * Os dígitos verificadores do CPF ou do CNPJ, já sem máscara. No CNPJ com
     * letras a conta é a mesma, e a letra vale o código ASCII menos 48 — que,
     * para os números, dá o próprio número.
     */
    public static function digitosConferem(string $doc): bool
    {
        if (! preg_match('/^(\d{11}|[A-Z\d]{12}\d{2})$/', $doc) || preg_match('/^(.)\1+$/', $doc)) {
            return false;
        }

        $pesos = strlen($doc) === 14
            ? [[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]]
            : [range(10, 2), range(11, 2)];

        foreach ($pesos as $p) {
            $soma = 0;
            foreach ($p as $i => $peso) {
                $soma += (ord($doc[$i]) - 48) * $peso;
            }
            $resto = $soma % 11;
            if ((int) $doc[count($p)] !== ($resto < 2 ? 0 : 11 - $resto)) {
                return false;
            }
        }

        return true;
    }

    public static function ehCnpjComLetras(string $doc): bool
    {
        return preg_match('/^(?=.*[A-Z])[A-Z\d]{12}\d{2}$/', $doc) && self::digitosConferem($doc);
    }

    public static function semMascara(?string $valor): string
    {
        // \p{Pd} e \p{Z}: o traço comprido e o espaço que vêm de texto copiado de documento.
        return strtoupper((string) preg_replace('/[.\/\s\p{Pd}\p{Z}]/u', '', (string) $valor));
    }

    /** O CNPJ com letras que há no valor, limpo, ou null se ele não for um. */
    private static function comLetras(?string $valor): ?string
    {
        // "CPF 310.200.192-04": com espaço depois, CPF é rótulo. Alguns CPFs, somados
        // às três letras, também passam na conta do CNPJ. Colado, "CPF31020019204" é CNPJ.
        $candidatos = preg_match('/^\s*CPF[\s\p{Z}]/ui', (string) $valor)
            ? [self::semRotulo($valor)]
            : [self::semMascara($valor), self::semRotulo($valor)];

        foreach ($candidatos as $doc) {
            if (self::ehCnpjComLetras($doc)) {
                return $doc;
            }
        }

        return null;
    }

    /** Sem o "CNPJ:" ou "CPF" que alguém escreveu na frente do número. */
    private static function semRotulo(?string $valor): string
    {
        return (string) preg_replace('/^(CNPJ|CPF)[^A-Z\d]*/', '', self::semMascara($valor));
    }
}
