<?php

namespace Tests\Feature\Deploy;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class ScriptBackupTest extends TestCase
{
    private string $dir;

    private string $anexos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/backup-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);

        $this->anexos = sys_get_temp_dir().'/anexos-'.bin2hex(random_bytes(6));
        mkdir($this->anexos, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->apagarPasta($this->dir);
        $this->apagarPasta($this->anexos);
        if ($this->base !== '') {
            $this->apagarPasta($this->base);
        }

        parent::tearDown();
    }

    /**
     * @spec:AC-011 A cópia diária mantém as sete mais recentes e apaga as
     * mais antigas — o teste cria dez cópias com datas diferentes e confere
     * quais sobreviveram.
     */
    public function test_retencao_mantem_as_sete_copias_mais_recentes(): void
    {
        // Dez cópias, da mais antiga para a mais nova.
        $todas = [];
        for ($dia = 1; $dia <= 10; $dia++) {
            $nome = sprintf('%s/alfamatriz-2026-07-%02d.sql.gz', $this->dir, $dia);
            file_put_contents($nome, "dump falso do dia {$dia}");
            // ls -1t ordena por data de modificação: escalona para não empatar.
            touch($nome, time() - ((10 - $dia) * 3600));
            $todas[$dia] = $nome;
        }

        $processo = $this->rodar(['--dir', $this->dir, '--sem-dump']);

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput().$processo->getOutput());

        $restantes = glob($this->dir.'/alfamatriz-*.sql.gz') ?: [];
        $this->assertCount(7, $restantes, 'Devem sobrar exatamente sete cópias.');

        // As sete mais recentes são os dias 4 a 10.
        for ($dia = 4; $dia <= 10; $dia++) {
            $this->assertFileExists($todas[$dia], "A cópia do dia {$dia} é recente e deveria ter ficado.");
        }

        for ($dia = 1; $dia <= 3; $dia++) {
            $this->assertFileDoesNotExist($todas[$dia], "A cópia do dia {$dia} passou de sete dias e deveria ter saído.");
        }
    }

    /** @spec:AC-011 Com menos de sete cópias, nenhuma é apagada. */
    public function test_com_poucas_copias_nada_e_apagado(): void
    {
        for ($dia = 1; $dia <= 3; $dia++) {
            file_put_contents(sprintf('%s/alfamatriz-2026-07-%02d.sql.gz', $this->dir, $dia), 'dump');
        }

        $processo = $this->rodar(['--dir', $this->dir, '--sem-dump']);

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput());
        $this->assertCount(3, glob($this->dir.'/alfamatriz-*.sql.gz') ?: []);
    }

    /**
     * @spec:AC-011 A cópia leva os anexos junto com o banco. O dump guarda só
     * o caminho do arquivo: sem esta metade, restaurar devolve a linha da
     * cobrança e não o PDF.
     */
    public function test_a_copia_leva_os_anexos_junto(): void
    {
        mkdir($this->anexos.'/cobrancas', 0755, true);
        file_put_contents($this->anexos.'/cobrancas/nota.pdf', 'conteúdo do PDF');
        // Arquivo oculto: a pasta de anexos tem um .gitignore, e ele precisa
        // entrar na cópia como qualquer outro.
        file_put_contents($this->anexos.'/.gitignore', "*\n");

        $processo = $this->rodar(['--dir', $this->dir, '--sem-dump', '--anexos', $this->anexos]);

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput().$processo->getOutput());

        // O nome sai do `date` do SHELL, que segue o relógio do sistema; o
        // `date()` do PHP segue o fuso da aplicação (America/Sao_Paulo). Num
        // servidor em UTC os dois discordam do dia entre 21h e a meia-noite, e
        // montar o nome esperado aqui reprovaria o portão do staging só nesse
        // intervalo — foi o que aconteceu em 13/08/2026. A pasta é temporária e
        // nasce vazia: o arquivo que apareceu é o que o script acabou de gerar.
        $copias = glob($this->dir.'/alfamatriz-anexos-*.tar.gz') ?: [];
        $this->assertCount(1, $copias, 'A cópia dos anexos deveria ter sido gerada.');

        $copia = $copias[0];
        $this->assertMatchesRegularExpression(
            '/alfamatriz-anexos-\d{4}-\d{2}-\d{2}\.tar\.gz$/',
            $copia,
            'A cópia dos anexos é datada, para parear com o dump do banco do mesmo dia.'
        );

        $listagem = new Process(['tar', '-tzf', $copia]);
        $listagem->run();
        $this->assertSame(0, $listagem->getExitCode(), $listagem->getErrorOutput());

        $this->assertStringContainsString('cobrancas/nota.pdf', $listagem->getOutput());
        $this->assertStringContainsString('.gitignore', $listagem->getOutput());
    }

    /**
     * @spec:AC-011 A retenção dos anexos é contada à parte, para que cada dump
     * do banco encontre os anexos da mesma data. Contadas juntas, a série mais
     * curta sumiria antes da outra.
     */
    public function test_retencao_conta_banco_e_anexos_em_series_separadas(): void
    {
        // Sete cópias do banco e sete dos anexos: catorze arquivos ao todo,
        // sete de cada régua. Nenhuma pode sair.
        for ($dia = 1; $dia <= 7; $dia++) {
            file_put_contents(sprintf('%s/alfamatriz-2026-07-%02d.sql.gz', $this->dir, $dia), 'dump');
            file_put_contents(sprintf('%s/alfamatriz-anexos-2026-07-%02d.tar.gz', $this->dir, $dia), 'tar');
        }

        $processo = $this->rodar(['--dir', $this->dir, '--sem-dump']);

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput());
        $this->assertCount(7, glob($this->dir.'/alfamatriz-*.sql.gz') ?: [], 'As sete cópias do banco continuam.');
        $this->assertCount(7, glob($this->dir.'/alfamatriz-anexos-*.tar.gz') ?: [], 'As sete cópias dos anexos continuam.');
    }

    /**
     * @spec:AC-011 Pasta de anexos ausente avisa, mas não derruba a rodada: o
     * dump do banco já está pronto neste ponto, e perdê-lo por causa dos
     * anexos seria trocar a proteção maior pela menor.
     */
    public function test_pasta_de_anexos_ausente_avisa_sem_derrubar_a_rodada(): void
    {
        $processo = $this->rodar([
            '--dir', $this->dir,
            '--sem-dump',
            '--anexos', $this->anexos.'/nao-existe',
        ]);

        $this->assertSame(0, $processo->getExitCode(), 'A rodada não pode falhar por causa da pasta ausente.');
        $this->assertStringContainsString('AVISO', $processo->getOutput());
        $this->assertStringContainsString('NÃO foram copiados', $processo->getOutput());
        $this->assertCount(0, glob($this->dir.'/alfamatriz-anexos-*.tar.gz') ?: []);
    }

    /**
     * T-665: sem o arquivo de ambiente (ou sem rclone) o --drive não faz nada
     * além da cópia local, como o script sempre fez. Nenhum aviso sai.
     */
    public function test_drive_sem_arquivo_de_ambiente_faz_so_a_copia_local(): void
    {
        $this->prepararFalsos();
        file_put_contents($this->anexos.'/nota.pdf', 'pdf');

        $processo = $this->rodar([
            '--dir', $this->dir, '--sem-dump', '--anexos', $this->anexos,
            '--drive', '--env', $this->base.'/nao-existe.env', '--remoto', 'fake:Backups',
        ], $this->ambienteFalso());

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput().$processo->getOutput());
        $this->assertStringContainsString('só a cópia local', $processo->getOutput());
        $this->assertCount(1, glob($this->dir.'/alfamatriz-anexos-*.tar.gz') ?: []);
        $this->assertFileDoesNotExist($this->base.'/curl.log');
        $this->assertDirectoryDoesNotExist($this->base.'/drive');
    }

    /**
     * T-665: o caminho feliz — envia ao Drive, faz a faxina ANTES do envio
     * (pasta fora dos 7 dias e pasta incompleta saem; a completa e recente
     * fica) e avisa ✅ sem deixar o token no log.
     */
    public function test_drive_envia_faz_a_faxina_e_avisa_sucesso_sem_vazar_o_token(): void
    {
        $this->prepararFalsos();
        file_put_contents($this->anexos.'/nota.pdf', 'pdf');

        // As datas de 2020 e 2099 não dependem do relógio de quem roda o teste.
        $this->criarPastaNoDrive('2020-01-01', ['alfamatriz-2020-01-01.sql.gz', 'alfamatriz-anexos-2020-01-01.tar.gz']);
        $this->criarPastaNoDrive('2099-01-01', ['alfamatriz-2099-01-01.sql.gz']); // incompleta
        $this->criarPastaNoDrive('2099-01-02', ['alfamatriz-2099-01-02.sql.gz', 'alfamatriz-anexos-2099-01-02.tar.gz']);

        $processo = $this->rodar([
            '--dir', $this->dir, '--sem-dump', '--anexos', $this->anexos,
            '--drive', '--env', $this->escreverEnv(), '--remoto', 'fake:Backups',
        ], $this->ambienteFalso());

        $saida = $processo->getOutput().$processo->getErrorOutput();
        $this->assertSame(0, $processo->getExitCode(), $saida);

        $this->assertDirectoryDoesNotExist($this->base.'/drive/Backups/2020-01-01', 'A pasta fora dos 7 dias sai.');
        $this->assertDirectoryDoesNotExist($this->base.'/drive/Backups/2099-01-01', 'A pasta incompleta sai.');
        $this->assertDirectoryExists($this->base.'/drive/Backups/2099-01-02', 'A pasta completa e recente fica.');

        $hoje = glob($this->base.'/drive/Backups/[0-9]*-*-*') ?: [];
        $enviadas = array_filter($hoje, fn ($p) => glob($p.'/alfamatriz-anexos-*.tar.gz'));
        $this->assertNotEmpty($enviadas, 'A pasta do dia, com os anexos, deveria estar no Drive.');

        $aviso = file_get_contents($this->base.'/curl.log');
        $this->assertStringContainsString('✅ Backup AlfaMatriz concluído', $aviso);
        $this->assertStringContainsString('Local + Google Drive', $aviso);

        $this->assertStringContainsString('telegram: ok=true', $saida);
        $this->assertStringNotContainsString('TOKEN-SECRETO', $saida, 'O token nunca vai para o log.');
        $this->assertStringNotContainsString('api.telegram.org', $saida);
    }

    /**
     * T-665: Drive fora do ar não derruba a rodada — a cópia local existe — e
     * o aviso diz que ficou SEM CÓPIA EXTERNA.
     */
    public function test_falha_no_drive_avisa_sem_copia_externa_e_nao_derruba_a_rodada(): void
    {
        $this->prepararFalsos();
        file_put_contents($this->anexos.'/nota.pdf', 'pdf');

        $processo = $this->rodar([
            '--dir', $this->dir, '--sem-dump', '--anexos', $this->anexos,
            '--drive', '--env', $this->escreverEnv(), '--remoto', 'fake:Backups',
        ], $this->ambienteFalso(['FAKE_FALHA_COPY' => '1']));

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput().$processo->getOutput());
        $this->assertCount(1, glob($this->dir.'/alfamatriz-anexos-*.tar.gz') ?: []);
        $this->assertStringContainsString('Backup AlfaMatriz SEM CÓPIA EXTERNA', file_get_contents($this->base.'/curl.log'));
    }

    /** T-665: falha da própria cópia local sai com erro e avisa ❌ com a etapa. */
    public function test_falha_da_copia_local_avisa_com_a_etapa(): void
    {
        $this->prepararFalsos();
        // Um arquivo no lugar da pasta: o mkdir não consegue criar o destino.
        file_put_contents($this->base.'/arquivo', 'x');

        $processo = $this->rodar([
            '--dir', $this->base.'/arquivo/dentro', '--sem-dump',
            '--drive', '--env', $this->escreverEnv(), '--remoto', 'fake:Backups',
        ], $this->ambienteFalso());

        $this->assertNotSame(0, $processo->getExitCode());
        $aviso = file_get_contents($this->base.'/curl.log');
        $this->assertStringContainsString('❌ Backup AlfaMatriz FALHOU', $aviso);
        $this->assertStringContainsString('Etapa:', $aviso);
    }

    /** T-665: a conferência das 08:00 avisa quando a pasta do dia não chegou. */
    public function test_conferir_drive_avisa_quando_a_pasta_do_dia_falta(): void
    {
        $this->prepararFalsos();

        $processo = $this->rodar(
            ['--conferir-drive', '--env', $this->escreverEnv(), '--remoto', 'fake:Backups'],
            $this->ambienteFalso()
        );

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput().$processo->getOutput());
        $this->assertStringContainsString('INCOMPLETO no Google Drive', file_get_contents($this->base.'/curl.log'));
    }

    /** T-665: com a pasta do dia completa no Drive, a conferência fica calada. */
    public function test_conferir_drive_fica_calado_quando_esta_completo(): void
    {
        $this->prepararFalsos();
        $hoje = trim((new Process(['date', '+%Y-%m-%d']))->mustRun()->getOutput());
        $this->criarPastaNoDrive($hoje, ["alfamatriz-{$hoje}.sql.gz", "alfamatriz-anexos-{$hoje}.tar.gz"]);

        $processo = $this->rodar(
            ['--conferir-drive', '--env', $this->escreverEnv(), '--remoto', 'fake:Backups'],
            $this->ambienteFalso()
        );

        $this->assertSame(0, $processo->getExitCode(), $processo->getErrorOutput().$processo->getOutput());
        $this->assertFileDoesNotExist($this->base.'/curl.log');
    }

    private string $base = '';

    /**
     * rclone e curl de mentira: o rclone espelha o Drive numa pasta local, para
     * a faxina e o envio serem conferidos de verdade, e o curl só registra o
     * aviso que o script tentou mandar.
     */
    private function prepararFalsos(): void
    {
        $this->base = sys_get_temp_dir().'/falsos-'.bin2hex(random_bytes(6));
        mkdir($this->base.'/bin', 0755, true);

        file_put_contents($this->base.'/bin/rclone', <<<'SH'
#!/usr/bin/env bash
cmd="$1"; shift
args=(); fmt=""; dirs=0; files=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        --dirs-only) dirs=1 ;;
        --files-only) files=1 ;;
        --format) fmt="$2"; shift ;;
        --drive-use-trash=*) ;;
        *) args+=("$1") ;;
    esac
    shift
done
mapear() { echo "$FAKE_DRIVE/${1#*:}"; }
case "$cmd" in
    mkdir) mkdir -p "$(mapear "${args[0]}")" ;;
    lsf)
        d="$(mapear "${args[0]}")"
        [[ -d "$d" ]] || exit 3
        for f in "$d"/*; do
            [[ -e "$f" ]] || continue
            n="$(basename "$f")"
            if [[ -d "$f" ]]; then
                [[ "$files" -eq 1 ]] && continue
                echo "$n/"
            else
                [[ "$dirs" -eq 1 ]] && continue
                if [[ "$fmt" == sp ]]; then echo "$(wc -c < "$f" | tr -d ' ');$n"; else echo "$n"; fi
            fi
        done
        ;;
    purge) rm -rf "$(mapear "${args[0]}")" ;;
    copy)
        [[ -n "${FAKE_FALHA_COPY:-}" ]] && exit 1
        d="$(mapear "${args[1]}")"
        mkdir -p "$d"
        cp "${args[0]}" "$d/"
        ;;
esac
SH);
        file_put_contents($this->base.'/bin/curl', <<<'SH'
#!/usr/bin/env bash
{ echo "ARGS: $*"; cat; } >> "$FAKE_CURL_LOG"
echo '{"ok":true}'
SH);
        chmod($this->base.'/bin/rclone', 0755);
        chmod($this->base.'/bin/curl', 0755);
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function ambienteFalso(array $extra = []): array
    {
        return array_merge([
            'PATH' => $this->base.'/bin:'.getenv('PATH'),
            'FAKE_DRIVE' => $this->base.'/drive',
            'FAKE_CURL_LOG' => $this->base.'/curl.log',
        ], $extra);
    }

    private function escreverEnv(): string
    {
        $arquivo = $this->base.'/backup.env';
        file_put_contents($arquivo, "TELEGRAM_BOT_TOKEN=TOKEN-SECRETO\nTELEGRAM_CHAT_ID=-100123\n");

        return $arquivo;
    }

    /**
     * @param  array<int, string>  $arquivos
     */
    private function criarPastaNoDrive(string $data, array $arquivos): void
    {
        $pasta = $this->base.'/drive/Backups/'.$data;
        mkdir($pasta, 0755, true);
        foreach ($arquivos as $arquivo) {
            file_put_contents($pasta.'/'.$arquivo, 'conteúdo');
        }
    }

    /**
     * @param  array<int, string>  $argumentos
     * @param  array<string, string>  $ambiente
     */
    private function rodar(array $argumentos, array $ambiente = []): Process
    {
        $processo = new Process(array_merge(['bash', base_path('deploy/backup.sh')], $argumentos), null, $ambiente ?: null);
        $processo->run();

        return $processo;
    }

    private function apagarPasta(string $caminho): void
    {
        if (! is_dir($caminho)) {
            return;
        }

        foreach (glob($caminho.'/{,.}*', GLOB_BRACE) ?: [] as $item) {
            if (basename($item) === '.' || basename($item) === '..') {
                continue;
            }

            is_dir($item) ? $this->apagarPasta($item) : unlink($item);
        }

        rmdir($caminho);
    }
}
