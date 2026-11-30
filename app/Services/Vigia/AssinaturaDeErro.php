<?php

namespace App\Services\Vigia;

/**
 * O que faz duas linhas de log serem o MESMO erro (#219).
 *
 * "Pedido 4812 não encontrado" e "Pedido 977 não encontrado" são um erro só
 * acontecendo com dados diferentes. Sem normalizar, cada número viraria uma
 * assinatura — e uma tarefa —, e o vigia afogaria o quadro no primeiro dia.
 * Normalizar demais tem o defeito oposto: "Coluna 'email' não existe" e
 * "Coluna 'cpf' não existe" são dois defeitos, e juntá-los esconderia um.
 *
 * Por isso só sai o que MUDA entre ocorrências do mesmo erro: números, UUIDs,
 * e-mails, hashes, datas e o que vem entre aspas QUANDO tem dígito (o id de
 * alguém, não o nome de uma coluna). A assinatura soma a classe da exceção e
 * o primeiro quadro do stack que é código DA APLICAÇÃO — a mesma frase vinda
 * de dois lugares do código são dois consertos.
 *
 * O número da linha sai do quadro de propósito: senão qualquer publicação que
 * empurrasse o arquivo uma linha para baixo faria o erro velho parecer novo.
 */
class AssinaturaDeErro
{
    /**
     * Prefixos de pacote que NÃO são código da aplicação, no stack Java (o
     * Spring Boot do AlfaGym). O primeiro quadro fora deles é o nosso.
     */
    private const PACOTES_DE_FORA = [
        'java.', 'javax.', 'jakarta.', 'jdk.', 'sun.', 'com.sun.',
        'org.springframework.', 'org.hibernate.', 'org.apache.', 'org.postgresql.',
        'com.fasterxml.', 'com.zaxxer.', 'io.netty.', 'reactor.', 'kotlin.',
        'org.jboss.', 'io.micrometer.', 'ch.qos.', 'org.slf4j.', 'com.mysql.',
        'org.eclipse.', 'feign.', 'okhttp3.', 'io.github.resilience4j.',
    ];

    public readonly string $padrao;

    public readonly ?string $excecao;

    public readonly ?string $quadro;

    public readonly string $hash;

    public function __construct(string $mensagem, ?string $excecao = null, ?string $trecho = null)
    {
        $this->padrao = mb_substr(self::normalizar($mensagem), 0, 500);
        $this->excecao = filled($excecao) ? ltrim(trim($excecao), '\\') : null;
        $this->quadro = self::primeiroQuadroDaAplicacao($trecho);

        $this->hash = hash('sha256', implode("\n", [$this->excecao ?? '', $this->padrao, $this->quadro ?? '']));
    }

    /** A mensagem com o que varia entre ocorrências trocado por marcadores. */
    public static function normalizar(string $texto): string
    {
        // O "SQL Error: 1062, SQLState: 23000" do Hibernate é o único lugar em
        // que o número é o PRÓPRIO erro, e não um dado: a frase não diz mais
        // nada, e com os códigos virando {n} todo erro de banco virava um só —
        // o Duplicate entry do AlfaJornada reabriu como reincidência do 1452
        // (T-698). O trecho fica literal; o resto da linha segue a regra. No
        // Laravel ("SQLSTATE[23000]: ... 1062 Duplicate entry") a frase do
        // MySQL já separa os erros, e mexer ali refaria as assinaturas gravadas.
        if (preg_match('/SQL Error: -?\d+, SQLState: (?:[0-9A-Z]{5}|null)\b/i', $texto, $m, PREG_OFFSET_CAPTURE)) {
            [$codigos, $inicio] = $m[0];
            $antes = substr($texto, 0, $inicio);
            $depois = substr($texto, $inicio + strlen($codigos));

            return trim(self::normalizar($antes).' '.$codigos.' '.self::normalizar($depois));
        }

        $trocas = [
            // A ordem importa: o UUID e a data têm dígitos, e o marcador de
            // número os picotaria em pedaços antes de serem reconhecidos.
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i' => '{uuid}',
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => '{email}',
            '/\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+\-]\d{2}:?\d{2})?)?/' => '{data}',
            '/\b\d{2}\/\d{2}\/\d{4}\b/' => '{data}',
            '/\b\d{2}:\d{2}:\d{2}(\.\d+)?\b/' => '{hora}',
            // Hash: hexadecimal longo COM pelo menos um dígito — "deadbeefcafe"
            // sem dígito é palavra, e palavra fica.
            '/\b(0x)?(?=[0-9a-f]*\d)[0-9a-f]{16,}\b/i' => '{hash}',
            // Id curto em hexadecimal, com letra E dígito: o "Erro interno
            // [4cfbd08e]" do AlfaControl, um código por ocorrência. Sem isto o
            // `{n}` o picotava em "{n}cfbd{n}e", e cada vez virou uma tarefa
            // (31 numa noite, 06/10/2026). Vira `{n}` e não `{hash}` porque é
            // um número em base 16: o mesmo id às vezes sai só com dígitos.
            '/\b(?=[0-9a-f]*\d)(?=[0-9a-f]*[a-f])[0-9a-f]{8,15}\b/i' => '{n}',
            // Entre aspas, só o que tem dígito: o id de alguém, não o nome de
            // uma coluna ou de uma rota.
            '/\'[^\'\s]*\d[^\'\s]*\'/' => "'{valor}'",
            '/"[^"\s]*\d[^"\s]*"/' => '"{valor}"',
            '/\d+/' => '{n}',
            '/\s+/' => ' ',
        ];

        return trim(preg_replace(array_keys($trocas), array_values($trocas), $texto) ?? $texto);
    }

    /**
     * O primeiro quadro do stack que pertence à aplicação, já sem número.
     *
     * PHP: o caminho que passa por `/app/` e não por `/vendor/`. Java: a linha
     * `at pacote.Classe.metodo(...)` fora dos pacotes de bibliotecas. Sem
     * nenhum dos dois, nulo — e a assinatura fica só com classe e mensagem.
     */
    public static function primeiroQuadroDaAplicacao(?string $trecho): ?string
    {
        foreach (preg_split('/\R/', (string) $trecho) ?: [] as $linha) {
            $linha = trim($linha);

            if (preg_match('#(/app/[^\s:()]+\.php)#', $linha, $m) && ! str_contains($linha, '/vendor/')) {
                return preg_replace('#^.*?/app/#', 'app/', $m[1]);
            }

            if (preg_match('/^at\s+([\w$.]+)/', $linha, $m) && ! self::pacoteDeFora($m[1])) {
                return self::normalizar($m[1]);
            }
        }

        return null;
    }

    /**
     * De onde o erro saiu, como `caminho:linha`: o primeiro lugar do rastro
     * PHP fora do `/vendor/` — o "at caminho:linha" do cabeçalho da exceção ou
     * um quadro "#N caminho(linha)", o que vier primeiro.
     *
     * Existe para a lista do que ignorar (#391): numa QueryException o "at"
     * aponta o `Connection.php` do framework, e o script rodado à mão
     * (`/var/www/_run.php` no Gestor, 15/10/2026) só aparece no rastro — o
     * ignorado de caminho não o segurava e cada consulta virou uma tarefa.
     *
     * SÓ o primeiro, e não qualquer quadro: todo pedido web passa pelo
     * `public/index.php` e todo comando pelo `artisan`. Casar com qualquer
     * quadro faria um ignorado de caminho calar também o erro de verdade que
     * apenas PASSOU por aquele arquivo. O primeiro de fora do framework é o
     * código que chamou o que quebrou — o dono do erro.
     */
    public static function origem(?string $trecho): ?string
    {
        foreach (preg_split('/\R/', (string) $trecho) ?: [] as $linha) {
            $linha = trim($linha);
            $lugares = [];

            if (preg_match('/^#\d+\s+(\/[^\s(]+)\((\d+)\)/', $linha, $m)) {
                $lugares[] = $m[1].':'.$m[2];
            } elseif (preg_match_all('/\bat\s+(\/[^\s:()]+\.php):(\d+)/', $linha, $ms, PREG_SET_ORDER)) {
                foreach ($ms as $m) {
                    $lugares[] = $m[1].':'.$m[2];
                }
            }

            foreach ($lugares as $lugar) {
                if (! str_contains($lugar, '/vendor/')) {
                    return $lugar;
                }
            }
        }

        return null;
    }

    private static function pacoteDeFora(string $quadro): bool
    {
        foreach (self::PACOTES_DE_FORA as $prefixo) {
            if (str_starts_with($quadro, $prefixo)) {
                return true;
            }
        }

        return false;
    }
}
