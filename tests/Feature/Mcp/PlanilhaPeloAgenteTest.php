<?php

namespace Tests\Feature\Mcp;

use App\Models\Tarefa;
use App\Models\TarefaAnexo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

/**
 * `ver_anexo` lê .xlsx e devolve CSV: o agente de outra central deixa de pedir
 * que o dono copie a planilha da produção à mão.
 *
 * As planilhas são montadas aqui, parte por parte do zip, com dado inventado.
 */
class PlanilhaPeloAgenteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    /**
     * @param  array<string, string>  $abas  nome => XML do <sheetData>
     */
    private function xlsx(array $abas, string $textos = '', string $estilos = ''): string
    {
        $arquivo = 'planilha-'.uniqid().'.xlsx';
        $caminho = Storage::disk('public')->path($arquivo);
        @mkdir(dirname($caminho), 0777, true);

        $zip = new ZipArchive;
        $zip->open($caminho, ZipArchive::CREATE);

        $folhas = '';
        $relacoes = '';
        $i = 0;
        foreach ($abas as $nome => $dados) {
            $i++;
            $folhas .= '<sheet name="'.$nome.'" sheetId="'.$i.'" r:id="rId'.$i.'"/>';
            $relacoes .= '<Relationship Id="rId'.$i.'" Target="worksheets/sheet'.$i.'.xml"/>';
            $zip->addFromString('xl/worksheets/sheet'.$i.'.xml',
                '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$dados.'</sheetData></worksheet>');
        }

        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$folhas.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relacoes.'</Relationships>');

        if ($textos !== '') {
            $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$textos.'</sst>');
        }
        if ($estilos !== '') {
            $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$estilos.'</styleSheet>');
        }

        $zip->close();

        return $arquivo;
    }

    private function anexar(string $arquivo, string $nome = 'dados.xlsx', string $mime = 'application/octet-stream'): TarefaAnexo
    {
        return Tarefa::factory()->create()->anexos()->create([
            'autor_id' => User::factory()->create()->id,
            'nome_original' => $nome,
            'nome_arquivo' => $arquivo,
            'mime' => $mime,
            'caminho' => $arquivo,
            'tamanho' => filesize(Storage::disk('public')->path($arquivo)),
        ]);
    }

    /** @return array<string, mixed> */
    private function ver(TarefaAnexo $anexo): array
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'ver_anexo', 'arguments' => ['anexo' => $anexo->id]],
        ], ['Accept' => 'application/json, text/event-stream'])->assertOk()->json('result');
    }

    public function test_planilha_com_tres_abas_volta_como_csv_com_titulo_por_aba(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['mcp']);

        $arquivo = $this->xlsx([
            'Alunos' => '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
                .'<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2"><v>10</v></c></row>',
            'Vazia' => '',
            'Notas' => '<row r="1"><c r="A1" t="inlineStr"><is><t>solto</t></is></c><c r="C1"><v>3</v></c></row>',
        ], '<si><t>nome</t></si><si><t>idade</t></si><si><t>Ana, a "boa"</t></si>');

        $texto = $this->ver($this->anexar($arquivo))['content'][0]['text'];

        $this->assertStringContainsString("=== Aba: Alunos ===\nnome,idade\n\"Ana, a \"\"boa\"\"\",10", $texto);
        $this->assertStringContainsString('=== Aba: Vazia ===', $texto);
        $this->assertStringContainsString('(aba vazia)', $texto);
        $this->assertStringContainsString("=== Aba: Notas ===\nsolto,,3", $texto);
    }

    public function test_formula_devolve_o_valor_e_data_volta_como_data(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['mcp']);

        $arquivo = $this->xlsx([
            'Conta' => '<row r="1"><c r="A1"><v>2</v></c><c r="B1"><v>3</v></c><c r="C1"><f>A1+B1</f><v>5</v></c>'
                .'<c r="D1" s="1"><v>46358</v></c><c r="E1"><v>0.30000000000000004</v></c><c r="F1" t="b"><v>1</v></c></row>',
        ], '', '<numFmts count="0"/><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs>');

        $texto = $this->ver($this->anexar($arquivo))['content'][0]['text'];

        $this->assertStringContainsString('2,3,5,2026-12-02,0.3,VERDADEIRO', $texto);
        $this->assertStringNotContainsString('A1+B1', $texto);
    }

    public function test_planilha_grande_e_cortada_com_aviso(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['mcp']);

        $linhas = '';
        for ($r = 1; $r <= 250; $r++) {
            $colunas = '';
            foreach (range('A', 'Z') as $l) {
                $colunas .= '<c r="'.$l.$r.'"><v>'.$r.'</v></c>';
            }
            foreach (['AA', 'AB', 'AC', 'AD', 'AE'] as $l) {
                $colunas .= '<c r="'.$l.$r.'"><v>1</v></c>';
            }
            $linhas .= '<row r="'.$r.'">'.$colunas.'</row>';
        }

        $texto = $this->ver($this->anexar($this->xlsx(['Grande' => $linhas])))['content'][0]['text'];

        $this->assertStringContainsString('[cortado: mostrando as primeiras 200 de 250 linhas; só as primeiras 30 colunas]', $texto);
        $this->assertStringContainsString("\n200,200,", $texto);
        $this->assertStringNotContainsString("\n201,201,", $texto);
    }

    public function test_arquivo_corrompido_ou_xls_antigo_recebe_frase_clara_e_nao_erro_500(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['mcp']);

        Storage::disk('public')->put('quebrada.xlsx', 'isto não é um zip');
        $resultado = $this->ver($this->anexar('quebrada.xlsx', 'quebrada.xlsx'));

        $this->assertTrue($resultado['isError']);
        $this->assertStringContainsString('corrompido, protegido por senha ou não é .xlsx', $resultado['content'][0]['text']);

        Storage::disk('public')->put('velha.xls', 'binario');
        $resultado = $this->ver($this->anexar('velha.xls', 'velha.xls', 'application/vnd.ms-excel'));

        $this->assertTrue($resultado['isError']);
        $this->assertStringContainsString('.xls antiga', $resultado['content'][0]['text']);
    }

    public function test_quem_nao_enxerga_o_quadro_nao_le_a_planilha(): void
    {
        Sanctum::actingAs(User::factory()->semPerfil()->create(), ['mcp']);

        $resultado = $this->ver($this->anexar($this->xlsx(['A' => '<row r="1"><c r="A1"><v>1</v></c></row>'])));

        $this->assertTrue($resultado['isError']);
        $this->assertStringContainsString('não tem permissão', $resultado['content'][0]['text']);
    }
}
