<?php

namespace App\Support;

/**
 * O erro de log que o vigia põe na tarefa, em texto que se lê.
 *
 * A mensagem do banco vem com a conexão inteira emendada ("Connection: mysql,
 * Host: …, SQL: …"), e nela o que interessa some. Aqui só muda como ela é
 * mostrada: o texto gravado continua inteiro, porque é o que se procura no log.
 */
class ErroLegivel
{
    /** O título sem o código do banco e sem os dados da conexão. */
    public static function titulo(string $titulo): string
    {
        if (! str_contains($titulo, 'SQLSTATE[')) {
            return $titulo;
        }

        $limpo = preg_replace(['/SQLSTATE\[\w+\](?: \[\d+\])?:? */', '/ *\(Connection:.*$/s'], '', $titulo);

        return filled(trim($limpo)) ? trim($limpo) : $titulo;
    }

    /**
     * Separa a descrição do trecho de erro que o vigia cita entre « ».
     *
     * @return array{antes: string, erro: ?string, comando: ?string, depois: string}
     */
    public static function partes(string $texto): array
    {
        // O resumo tem 500 caracteres: erro longo chega sem o » de fechar.
        if (! preg_match('/^(.*?)O que apareceu: «(.+?)(?:»\.?\s*(.*))?$/su', $texto, $m)) {
            return ['antes' => $texto, 'erro' => null, 'comando' => null, 'depois' => ''];
        }

        $comando = preg_match('/^(.*?) *\(Connection:.*?SQL: (.*?)\)?$/su', $m[2], $sql) ? $sql[2] : null;

        return [
            'antes' => trim($m[1]),
            'erro' => $comando !== null ? $sql[1] : $m[2],
            'comando' => $comando,
            'depois' => trim($m[3] ?? ''),
        ];
    }
}
