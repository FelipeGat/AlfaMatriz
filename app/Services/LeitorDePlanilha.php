<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Lê uma planilha .xlsx e devolve o conteúdo como CSV, uma aba atrás da outra.
 *
 * Existe para o `ver_anexo`: o agente não abre planilha, e cada frente que
 * precisava de uma pedia ao dono para copiar o arquivo da produção à mão. O
 * repositório não tem leitor de planilha (nem phpspreadsheet nem openspout), e
 * um .xlsx é só um zip de XMLs — por isso o leitor é este, com ZipArchive e
 * XMLReader, sem dependência nova.
 *
 * O que decide o desenho:
 * - A planilha chega de fora (anexo de cliente). Cada parte do zip é medida
 *   ANTES de abrir, e as abas são lidas em fluxo, parando no teto de linhas:
 *   um .xlsx pequeno pode expandir para centenas de MB de XML.
 * - Fórmula devolve o VALOR que o Excel guardou junto (`<v>`), nunca a fórmula.
 * - Número com formato de data volta como data: sem isso o agente leria 45992
 *   onde a pessoa vê 02/12/2026.
 * - Toda falha vira RuntimeException com frase pronta para quem lê.
 */
class LeitorDePlanilha
{
    public const MAX_LINHAS = 200;

    public const MAX_COLUNAS = 30;

    /** Teto do XML descompactado de cada parte lida. */
    private const PARTE_ATE = 80 * 1024 * 1024;

    /** @var list<string> */
    private array $textos = [];

    /** @var array<int, bool> estilo (índice de cellXfs) => é data/hora */
    private array $estiloEhData = [];

    /**
     * @return array{abas: list<array{nome: string, linhas: list<list<string>>, total_linhas: int, cortou_colunas: bool}>}
     */
    public function ler(string $caminho): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Este servidor não tem a extensão que abre .xlsx (zip).');
        }

        $zip = new ZipArchive;

        if ($zip->open($caminho, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Não consegui abrir como planilha .xlsx: o arquivo está corrompido, protegido por senha ou não é .xlsx.');
        }

        try {
            if ($zip->locateName('xl/workbook.xml') === false) {
                throw new RuntimeException('O arquivo abre como zip, mas não tem a estrutura de uma planilha .xlsx.');
            }

            $this->textos = $this->lerTextosCompartilhados($zip);
            $this->estiloEhData = $this->lerEstilos($zip);

            $abas = [];
            foreach ($this->listarAbas($zip) as $nome => $parte) {
                $abas[] = ['nome' => $nome] + $this->lerAba($zip, $parte);
            }

            return ['abas' => $abas];
        } finally {
            $zip->close();
        }
    }

    /** O texto final: título por aba, CSV, e avisos do que foi cortado. */
    public function emCsv(string $caminho): string
    {
        $saida = [];

        foreach ($this->ler($caminho)['abas'] as $aba) {
            $saida[] = '=== Aba: '.$aba['nome'].' ===';

            if ($aba['linhas'] === []) {
                $saida[] = '(aba vazia)';

                continue;
            }

            foreach ($aba['linhas'] as $linha) {
                $saida[] = $this->linhaCsv($linha);
            }

            $avisos = [];
            if ($aba['total_linhas'] > count($aba['linhas'])) {
                $avisos[] = 'mostrando as primeiras '.count($aba['linhas']).' de '.$aba['total_linhas'].' linhas';
            }
            if ($aba['cortou_colunas']) {
                $avisos[] = 'só as primeiras '.self::MAX_COLUNAS.' colunas';
            }
            if ($avisos !== []) {
                $saida[] = '[cortado: '.implode('; ', $avisos).']';
            }
        }

        return implode("\n", $saida);
    }

    /** @param list<string> $campos */
    private function linhaCsv(array $campos): string
    {
        return implode(',', array_map(function (string $c): string {
            return preg_match('/[,"\r\n]/', $c) ? '"'.str_replace('"', '""', $c).'"' : $c;
        }, $campos));
    }

    private function conteudo(ZipArchive $zip, string $parte): ?string
    {
        $info = $zip->statName($parte);

        if ($info === false) {
            return null;
        }

        if ($info['size'] > self::PARTE_ATE) {
            throw new RuntimeException('A planilha é grande demais para ler por aqui (uma parte passa de 80 MB descompactada).');
        }

        $xml = $zip->getFromName($parte);

        return $xml === false ? null : $xml;
    }

    /** @return list<string> */
    private function lerTextosCompartilhados(ZipArchive $zip): array
    {
        $xml = $this->conteudo($zip, 'xl/sharedStrings.xml');

        if ($xml === null) {
            return [];
        }

        $leitor = new XMLReader;
        $leitor->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);

        $textos = [];
        while ($leitor->read()) {
            if ($leitor->nodeType === XMLReader::ELEMENT && $leitor->localName === 'si') {
                $textos[] = $this->textoDoSi($leitor);
            }
        }
        $leitor->close();

        return $textos;
    }

    /** Junta os `<t>` de um `<si>` ou `<is>` (texto rico vem em pedaços; o fonético `<rPh>` fica de fora). */
    private function textoDoSi(XMLReader $leitor): string
    {
        $texto = '';
        $nome = $leitor->localName;
        $fonetico = 0;

        if ($leitor->isEmptyElement) {
            return '';
        }

        while ($leitor->read()) {
            if ($leitor->nodeType === XMLReader::END_ELEMENT) {
                if ($leitor->localName === 'rPh') {
                    $fonetico--;
                } elseif ($leitor->localName === $nome) {
                    break;
                }

                continue;
            }

            if ($leitor->nodeType === XMLReader::ELEMENT) {
                if ($leitor->localName === 'rPh' && ! $leitor->isEmptyElement) {
                    $fonetico++;
                } elseif ($leitor->localName === 't' && $fonetico === 0 && ! $leitor->isEmptyElement) {
                    $texto .= $leitor->readString();
                }
            }
        }

        return $texto;
    }

    /** @return array<int, bool> */
    private function lerEstilos(ZipArchive $zip): array
    {
        $xml = $this->conteudo($zip, 'xl/styles.xml');

        if ($xml === null) {
            return [];
        }

        $personalizados = [];
        $leitor = new XMLReader;
        $leitor->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);

        $estilos = [];
        $dentroDeCellXfs = false;

        while ($leitor->read()) {
            if ($leitor->nodeType === XMLReader::END_ELEMENT && $leitor->localName === 'cellXfs') {
                $dentroDeCellXfs = false;
            }

            if ($leitor->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if ($leitor->localName === 'numFmt') {
                $personalizados[(int) $leitor->getAttribute('numFmtId')] = (string) $leitor->getAttribute('formatCode');
            } elseif ($leitor->localName === 'cellXfs') {
                $dentroDeCellXfs = true;
            } elseif ($dentroDeCellXfs && $leitor->localName === 'xf') {
                $estilos[] = (int) $leitor->getAttribute('numFmtId');
            }
        }
        $leitor->close();

        return array_map(fn (int $id): bool => $this->formatoEhData($id, $personalizados[$id] ?? null), $estilos);
    }

    private function formatoEhData(int $id, ?string $codigo): bool
    {
        if (($id >= 14 && $id <= 22) || ($id >= 45 && $id <= 47)) {
            return true;
        }

        if ($codigo === null) {
            return false;
        }

        // Tira o que é literal ("dias", [Red], \d, _x) antes de procurar d/m/y/h/s.
        $codigo = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\.|_.|\*./', '', $codigo) ?? $codigo;

        return (bool) preg_match('/[dmyhs]/i', $codigo);
    }

    /**
     * Nome da aba => caminho da parte no zip, na ordem do arquivo.
     *
     * @return array<string, string>
     */
    private function listarAbas(ZipArchive $zip): array
    {
        $relacoes = [];
        $xmlRel = $this->conteudo($zip, 'xl/_rels/workbook.xml.rels');

        if ($xmlRel !== null) {
            $leitor = new XMLReader;
            $leitor->XML($xmlRel, null, LIBXML_NONET | LIBXML_COMPACT);
            while ($leitor->read()) {
                if ($leitor->nodeType === XMLReader::ELEMENT && $leitor->localName === 'Relationship') {
                    $relacoes[(string) $leitor->getAttribute('Id')] = (string) $leitor->getAttribute('Target');
                }
            }
            $leitor->close();
        }

        $leitor = new XMLReader;
        $leitor->XML((string) $this->conteudo($zip, 'xl/workbook.xml'), null, LIBXML_NONET | LIBXML_COMPACT);

        $abas = [];
        while ($leitor->read()) {
            if ($leitor->nodeType !== XMLReader::ELEMENT || $leitor->localName !== 'sheet') {
                continue;
            }

            $nome = (string) $leitor->getAttribute('name');
            $id = (string) ($leitor->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships') ?? '');
            $alvo = $relacoes[$id] ?? 'worksheets/sheet'.(count($abas) + 1).'.xml';
            $alvo = ltrim($alvo, '/');
            $abas[$nome] = str_starts_with($alvo, 'xl/') ? $alvo : 'xl/'.$alvo;
        }
        $leitor->close();

        if ($abas === []) {
            throw new RuntimeException('A planilha não tem nenhuma aba legível.');
        }

        return $abas;
    }

    /** @return array{linhas: list<list<string>>, total_linhas: int, cortou_colunas: bool} */
    private function lerAba(ZipArchive $zip, string $parte): array
    {
        $xml = $this->conteudo($zip, $parte);

        if ($xml === null) {
            return ['linhas' => [], 'total_linhas' => 0, 'cortou_colunas' => false];
        }

        $leitor = new XMLReader;
        $leitor->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);

        $linhas = [];
        $total = 0;
        $cortouColunas = false;

        while ($leitor->read()) {
            if ($leitor->nodeType !== XMLReader::ELEMENT || $leitor->localName !== 'row') {
                continue;
            }

            if ($leitor->isEmptyElement) {
                continue;
            }

            // Passou do teto: só conta as linhas com dado, sem montar nada.
            if (count($linhas) >= self::MAX_LINHAS) {
                // Sem `next()`: ele pularia a linha seguinte junto, porque o
                // `read()` do laço avança mais um nó.
                $total += $this->linhaTemDado($leitor) ? 1 : 0;

                continue;
            }

            [$campos, $cortou] = $this->lerLinha($leitor);

            if ($campos === []) {
                continue;
            }

            $total++;
            $cortouColunas = $cortouColunas || $cortou;
            $linhas[] = $campos;
        }
        $leitor->close();

        return ['linhas' => $linhas, 'total_linhas' => $total, 'cortou_colunas' => $cortouColunas];
    }

    private function linhaTemDado(XMLReader $leitor): bool
    {
        $interno = $leitor->readInnerXml();

        return str_contains($interno, '<v') || str_contains($interno, '<is');
    }

    /** @return array{0: list<string>, 1: bool} */
    private function lerLinha(XMLReader $leitor): array
    {
        $campos = [];
        $cortou = false;
        $proxima = 0;
        $profundidade = $leitor->depth;

        while ($leitor->read()) {
            if ($leitor->nodeType === XMLReader::END_ELEMENT && $leitor->depth === $profundidade) {
                break;
            }

            if ($leitor->nodeType !== XMLReader::ELEMENT || $leitor->localName !== 'c') {
                continue;
            }

            $ref = (string) $leitor->getAttribute('r');
            $coluna = $ref !== '' ? $this->indiceDaColuna($ref) : $proxima;
            $proxima = $coluna + 1;
            $tipo = (string) $leitor->getAttribute('t');
            $estilo = (int) $leitor->getAttribute('s');
            $valor = $leitor->isEmptyElement ? '' : $this->valorDaCelula($leitor, $tipo, $estilo);

            if ($coluna >= self::MAX_COLUNAS) {
                $cortou = $cortou || $valor !== '';

                continue;
            }

            if ($valor !== '') {
                $campos = array_pad($campos, $coluna, '');
                $campos[$coluna] = $valor;
            }
        }

        return [$campos, $cortou];
    }

    private function valorDaCelula(XMLReader $leitor, string $tipo, int $estilo): string
    {
        $profundidade = $leitor->depth;
        $bruto = '';
        $texto = null;

        while ($leitor->read()) {
            if ($leitor->nodeType === XMLReader::END_ELEMENT && $leitor->depth === $profundidade) {
                break;
            }

            if ($leitor->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if ($leitor->localName === 'v' && ! $leitor->isEmptyElement) {
                $bruto = $leitor->readString();
            } elseif ($leitor->localName === 'is') {
                $texto = $this->textoDoSi($leitor);
            }
        }

        return match ($tipo) {
            's' => $this->textos[(int) $bruto] ?? '',
            'inlineStr' => $texto ?? '',
            'str', 'e' => $bruto,
            'b' => $bruto === '1' ? 'VERDADEIRO' : ($bruto === '' ? '' : 'FALSO'),
            'd' => $bruto,
            default => $this->numero($bruto, $estilo),
        };
    }

    private function numero(string $bruto, int $estilo): string
    {
        if ($bruto === '' || ! is_numeric($bruto)) {
            return $bruto;
        }

        if ($this->estiloEhData[$estilo] ?? false) {
            return $this->data((float) $bruto);
        }

        if (! str_contains($bruto, '.') && ! stripos($bruto, 'e')) {
            return $bruto;
        }

        // 0.1+0.2 chega como 0.30000000000000004: o ruído de ponto flutuante não é dado.
        $arredondado = rtrim(rtrim(number_format((float) $bruto, 10, '.', ''), '0'), '.');

        return $arredondado === '' || $arredondado === '-0' ? '0' : $arredondado;
    }

    private function data(float $serial): string
    {
        if ($serial < 0 || $serial > 2958465) {
            return (string) $serial;
        }

        $dias = (int) floor($serial);
        $segundos = (int) round(($serial - $dias) * 86400);
        $momento = CarbonImmutable::create(1899, 12, 30, 0, 0, 0, 'UTC')->addDays($dias)->addSeconds($segundos);

        if ($dias === 0) {
            return $momento->format('H:i:s');
        }

        return $segundos === 0 ? $momento->format('Y-m-d') : $momento->format('Y-m-d H:i:s');
    }

    /** "AB12" => 27 (base zero). */
    private function indiceDaColuna(string $ref): int
    {
        preg_match('/^[A-Za-z]+/', $ref, $m);
        $letras = strtoupper($m[0] ?? 'A');
        $indice = 0;

        foreach (str_split($letras) as $letra) {
            $indice = $indice * 26 + (ord($letra) - 64);
        }

        return $indice - 1;
    }
}
