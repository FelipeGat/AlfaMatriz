<?php

namespace Tests\Feature\Redesign;

use Tests\TestCase;

/**
 * A fundação do sistema visual: os tokens dos dois temas e as três famílias
 * tipográficas.
 *
 * Estes testes leem os arquivos-fonte em vez de renderizar tela, porque o que
 * está sendo provado é o CONTRATO — se o token existe, se os dois temas o
 * declaram e se a cor resultante é legível. Contraste é conta, não opinião:
 * a razão é recalculada aqui a cada execução, então clarear um cinza "só um
 * pouquinho" reprova na hora.
 */
class TokensTest extends TestCase
{
    /** Tokens que toda tela pode usar — os dois temas precisam declarar todos. */
    private const TOKENS_OBRIGATORIOS = [
        // estrutura
        'canvas', 'panel', 'panel-raised', 'head', 'surface', 'subtle',
        'board', 'input', 'chip', 'card-grad',
        // linhas
        'line', 'rule', 'rule-strong', 'btn-line', 'bar-track',
        // tinta
        'ink', 'ink-dim', 'ink-mute', 'ink-faint',
        // marca
        'brand', 'brand-text', 'brand-bright', 'brand-mute', 'on-brand',
        'accent', 'glow', 'nav-active',
        // sinal
        'good', 'warn', 'crit', 'crit-solid', 'amber', 'chart-out',
        'good-tint', 'good-line', 'warn-tint', 'warn-line', 'crit-tint',
        // as notícias do card — uma cor por notícia (AC-358)
        'pergunta', 'exame', 'bloqueio', 'retorno', 'triagem',
        'pergunta-tint', 'pergunta-line', 'exame-tint', 'exame-line',
        'bloqueio-tint', 'bloqueio-line', 'retorno-tint', 'retorno-line',
        'triagem-tint', 'triagem-line',
        'tint-alpha', 'grid-line',
    ];

    /** Tintas de texto e o mínimo que cada uma precisa alcançar. */
    private const TINTAS = ['ink', 'ink-dim', 'ink-mute', 'ink-faint', 'brand-text'];

    private const CONTRASTE_MINIMO = 4.5;

    private function css(): string
    {
        return file_get_contents(base_path('resources/css/app.css'));
    }

    private function tailwind(): string
    {
        return file_get_contents(base_path('tailwind.config.js'));
    }

    /**
     * Recorta o corpo de um seletor do CSS (`:root { … }`) e devolve os pares
     * `--token => valor`.
     *
     * @return array<string, string>
     */
    private function tokensDe(string $seletor): array
    {
        $css = $this->css();
        $inicio = strpos($css, $seletor.' {');
        $this->assertNotFalse($inicio, "O bloco `{$seletor}` não existe em resources/css/app.css.");

        $fim = strpos($css, "\n}", $inicio);
        $corpo = substr($css, $inicio, $fim - $inicio);

        preg_match_all('/--([a-z0-9-]+)\s*:\s*([^;]+);/i', $corpo, $achados, PREG_SET_ORDER);

        $tokens = [];
        foreach ($achados as $achado) {
            $tokens[$achado[1]] = trim($achado[2]);
        }

        return $tokens;
    }

    /** Luminância relativa (WCAG) de uma cor em canais `R G B`. */
    private function luminancia(string $canais): float
    {
        $partes = preg_split('/\s+/', trim($canais));

        $linear = array_map(function (string $canal): float {
            $c = ((float) $canal) / 255;

            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $partes);

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /** Razão de contraste (WCAG) entre duas cores em canais `R G B`. */
    private function contraste(string $frente, string $fundo): float
    {
        $a = $this->luminancia($frente);
        $b = $this->luminancia($fundo);

        [$claro, $escuro] = $a > $b ? [$a, $b] : [$b, $a];

        return ($claro + 0.05) / ($escuro + 0.05);
    }

    /**
     * @spec:AC-032 Os tokens do design existem e alimentam os dois temas — cada
     * cor da interface é declarada uma vez só, com a versão escura e a clara
     * lado a lado, e as telas consomem o token em vez do hexadecimal cru.
     */
    public function test_os_dois_temas_declaram_o_mesmo_conjunto_de_tokens(): void
    {
        $escuro = $this->tokensDe(':root');
        $claro = $this->tokensDe('.theme-light');

        foreach (self::TOKENS_OBRIGATORIOS as $token) {
            $this->assertArrayHasKey(
                $token,
                $escuro,
                "O tema escuro (`:root`) não declara `--{$token}`."
            );
            $this->assertArrayHasKey(
                $token,
                $claro,
                "O tema claro (`.theme-light`) não declara `--{$token}` — trocar de tema deixaria essa cor presa no escuro."
            );
        }

        // A marca é a mesma nos dois temas; o que muda é a marca em texto.
        $this->assertSame(
            $escuro['brand'],
            $claro['brand'],
            'A cor de marca (#029caf) precisa ser idêntica nos dois temas.'
        );
        $this->assertNotSame(
            $escuro['brand-text'],
            $claro['brand-text'],
            'A marca em TEXTO precisa mudar por tema — #5be3ef não contrasta sobre fundo branco.'
        );

        // O Tailwind só dá nome ao token: quem guarda valor é o CSS. As duas
        // funções auxiliares do config (`cheia` para cor com opacidade,
        // `veu` para superfície que já traz alpha) são o único caminho.
        $tailwind = $this->tailwind();
        $this->assertStringContainsString(
            'var(--${nome})',
            $tailwind,
            'As cores do Tailwind precisam ser montadas a partir da custom property.'
        );

        foreach (['canvas', 'panel', 'ink', 'ink-faint', 'brand', 'rule', 'chip', 'good', 'warn', 'crit'] as $token) {
            $this->assertMatchesRegularExpression(
                '/(cheia|veu)\(\''.preg_quote($token, '/').'\'\)/',
                $tailwind,
                "O tailwind.config.js não aponta `{$token}` para a custom property — se ele guardar o valor, o tema não troca."
            );
        }
        $this->assertStringNotContainsString(
            '#029caf',
            $tailwind,
            'A marca não pode estar hard-coded no tailwind.config.js: o valor mora no CSS.'
        );

        // As telas consomem token, não hexadecimal. (welcome.blade.php é a
        // página padrão do Laravel, fora do painel e fora do redesign; o
        // documento dos Relatórios — prévia/PDF/impressão — é papel, que
        // circula impresso fora do tema: lá o hexadecimal é o meio, não fuga
        // do token.)
        $cruas = [];
        foreach ($this->viewsDoPainel() as $view) {
            if (preg_match_all('/#[0-9a-fA-F]{6}\b/', file_get_contents($view), $achados)) {
                $cruas[] = str_replace(base_path().'/', '', $view).': '.implode(', ', array_unique($achados[0]));
            }
        }
        $this->assertSame(
            [],
            $cruas,
            "Estas telas escrevem cor em hexadecimal em vez de usar o token — elas não vão trocar de tema:\n".implode("\n", $cruas)
        );
    }

    /**
     * @spec:AC-033 O texto informativo é legível nos dois temas — toda tinta de
     * texto alcança pelo menos 4,5:1 contra o fundo da aplicação e contra a
     * superfície de painel do próprio tema.
     */
    public function test_toda_tinta_de_texto_alcanca_45_de_contraste_nos_dois_temas(): void
    {
        $temas = [
            'escuro' => $this->tokensDe(':root'),
            'claro' => $this->tokensDe('.theme-light'),
        ];

        foreach ($temas as $nome => $tokens) {
            foreach (['canvas' => 'o fundo da aplicação', 'panel' => 'a superfície de painel'] as $fundo => $descricao) {
                foreach (self::TINTAS as $tinta) {
                    $razao = $this->contraste($tokens[$tinta], $tokens[$fundo]);

                    $this->assertGreaterThanOrEqual(
                        self::CONTRASTE_MINIMO,
                        $razao,
                        sprintf(
                            'No tema %s, `%s` sobre %s dá %.2f:1 — abaixo do mínimo de %.1f:1. '
                            .'Escureça (tema claro) ou clareie (tema escuro) a tinta; não afrouxe o mínimo.',
                            $nome,
                            $tinta,
                            $descricao,
                            $razao,
                            self::CONTRASTE_MINIMO
                        )
                    );
                }
            }
        }

        // Sinal também é texto ("há 48 dias", "vence hoje"): vale o mesmo mínimo.
        foreach ($temas as $nome => $tokens) {
            foreach (['good', 'warn', 'crit', 'amber', 'pergunta', 'exame', 'bloqueio', 'retorno', 'triagem'] as $sinal) {
                foreach (['canvas', 'panel'] as $fundo) {
                    $this->assertGreaterThanOrEqual(self::CONTRASTE_MINIMO, $this->contraste($tokens[$sinal], $tokens[$fundo]), "No tema {$nome}, `{$sinal}` sobre `{$fundo}` não se lê.");
                }
            }
            $this->assertGreaterThanOrEqual(self::CONTRASTE_MINIMO, $this->contraste('255 255 255', $tokens['crit-solid']), "No tema {$nome}, o branco sobre `crit-solid` não se lê.");
        }

        // No escuro há também um TETO: contraste demais faz a letra clara vazar no fundo para quem tem
        // astigmatismo (pedido do dono em 29/12/2026).
        $this->assertLessThanOrEqual(13.0, $this->contraste($temas['escuro']['ink'], $temas['escuro']['canvas']));

        // O cinza reprovado na revisão do handoff não pode voltar por descuido.
        $this->assertStringNotContainsString(
            '149 163 168',
            $this->css(),
            'O cinza #95a3a8 mede 2,6:1 no tema claro e já foi reprovado uma vez.'
        );
    }

    /**
     * @spec:AC-034 Cada família tipográfica tem um papel e está disponível —
     * Alfa Display nos títulos e números de destaque, Alfa Sans em todo o
     * resto, inclusive rótulos em caixa alta, códigos, números e datas.
     */
    public function test_as_familias_da_alfa_carregam_e_tem_papel_declarado(): void
    {
        $css = $this->css();

        // Procurar a URL do CDN no CSS dava verde mesmo com a fonte inalcançável:
        // bloqueador de rastreio, DNS filtrado ou proxy derrubava as três de uma
        // vez, a tela caía em `system-ui` e o teste continuava passando. Falha em
        // fonte não gera erro visível, então o defeito só aparecia como "ficou
        // estranho". Disponível agora quer dizer: declarada e presente no repo.
        $familias = [
            'Alfa Sans' => ['alfa-sans-400.woff2', 'alfa-sans-500.woff2', 'alfa-sans-600.woff2', 'alfa-sans-700.woff2'],
            'Alfa Display' => ['alfa-display-400.woff2', 'alfa-display-500.woff2', 'alfa-display-600.woff2', 'alfa-display-700.woff2'],
        ];

        foreach ($familias as $familia => $arquivos) {
            $this->assertMatchesRegularExpression(
                "/@font-face\s*\{[^}]*font-family:\s*'".preg_quote($familia, '/')."'/s",
                $css,
                "A família {$familia} precisa de uma @font-face em resources/css/app.css."
            );

            foreach ($arquivos as $arquivo) {
                $this->assertFileExists(
                    resource_path('fonts/'.$arquivo),
                    "O arquivo {$arquivo} da família {$familia} precisa estar versionado em resources/fonts."
                );
                $this->assertStringContainsString(
                    "url('../fonts/{$arquivo}')",
                    $css,
                    "Nenhuma @font-face usa {$arquivo} — o peso cairia no vizinho sem avisar."
                );
            }
        }

        // Sem os comentários: o texto que explica por que os CDNs saíram cita os
        // três pelo nome, e citar não é depender.
        $semComentarios = preg_replace('#/\*.*?\*/#s', '', $css);

        foreach (['fonts.googleapis.com', 'fonts.bunny.net', 'fonts.gstatic.com'] as $cdn) {
            $this->assertStringNotContainsString(
                $cdn,
                $semComentarios,
                "A tipografia voltou a depender de {$cdn}. As famílias são "
                .'servidas pelo próprio projeto justamente para não caírem juntas.'
            );
        }

        $tailwind = $this->tailwind();

        // O papel de cada família é o que amarra o desenho: `font-sans` é
        // corpo e número (com `.tabular`), `font-display` é destaque, e
        // `font-mono` é caixa alta e identificador, na mesma
        // Alfa Sans, com algarismos tabulares.
        $papeis = [
            'sans' => 'Alfa Sans',
            'display' => 'Alfa Display',
            'mono' => 'Alfa Sans',
        ];

        foreach ($papeis as $papel => $familia) {
            $this->assertMatchesRegularExpression(
                '/'.$papel.':[\s\[\'"]+'.preg_quote($familia, '/').'[\'"]/',
                $tailwind,
                "A família `{$papel}` do Tailwind precisa começar por {$familia}."
            );
        }

        // Letra de fora não volta por descuido: nem declarada, nem pedida direto
        // num atributo de SVG, que é por onde a Geist Mono escapava do Tailwind.
        foreach (array_merge($this->viewsDoPainel(), [resource_path('css/app.css'), base_path('tailwind.config.js')]) as $arquivo) {
            $conteudo = preg_replace(['#/\*.*?\*/#s', '#\{\{--.*?--\}\}#s'], '', file_get_contents($arquivo));

            $this->assertDoesNotMatchRegularExpression(
                '/Geist|Space Grotesk|monospace/',
                $conteudo,
                str_replace(base_path().'/', '', $arquivo).' pede uma letra que não é da Alfa.'
            );
        }

        // Rótulo é em caixa de frase (`caixa-frase`), e não em caixa alta. A única
        // exceção é o campo de UF, que é sigla.
        foreach ($this->viewsDoPainel() as $arquivo) {
            $conteudo = preg_replace(['#\{\{--.*?--\}\}#s', '#<input x-ref="uf"[^>]*>#'], '', file_get_contents($arquivo));

            $this->assertDoesNotMatchRegularExpression(
                '/(?<![\w-])uppercase(?![\w-])/',
                $conteudo,
                str_replace(base_path().'/', '', $arquivo).' voltou a usar caixa alta; use `caixa-frase`.'
            );
        }

        // A Inter era a fonte de corpo antes do redesign; deixá-la no topo da
        // pilha faria o painel inteiro continuar com a tipografia antiga.
        $this->assertDoesNotMatchRegularExpression(
            "/sans:\s*\['Inter'/",
            $tailwind,
            'A Inter não é mais a fonte de corpo — o corpo é Alfa Sans.'
        );
    }

    /**
     * As telas do painel — tudo em resources/views, menos a página inicial
     * padrão do Laravel, que não faz parte do produto.
     *
     * @return list<string>
     */
    private function viewsDoPainel(): array
    {
        $iterador = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('resources/views'))
        );

        $views = [];
        foreach ($iterador as $arquivo) {
            if ($arquivo->isFile()
                && str_ends_with($arquivo->getFilename(), '.blade.php')
                && $arquivo->getFilename() !== 'welcome.blade.php'
                && ! str_ends_with($arquivo->getPathname(), 'relatorios/documento.blade.php')
                // A proposta VixCard (orcamentos-vixcard) também é papel: as cores são as da marca (VixCard no
                // clássico, VixHouse no modelo de sistemas, orcamentos/pdf/), não do tema.
                && ! str_ends_with($arquivo->getPathname(), 'orcamentos/pdf.blade.php')
                && ! str_contains($arquivo->getPathname(), 'orcamentos/pdf/')) {
                $views[] = $arquivo->getPathname();
            }
        }

        sort($views);

        return $views;
    }
}
