<?php

namespace Tests\Feature\Redesign;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A marca tem um par de arquivos por tema. Faltando um deles, a tela só quebra
 * em metade dos temas, e quem testa no escuro não vê.
 */
class MarcaTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_marca_da_tela_traz_o_par_dos_dois_temas_e_os_arquivos_existem(): void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();

        preg_match_all('/<img src="([^"?]+)[^"]*"[^>]*class="(marca-(?:escuro|claro))/', $html, $achados);

        $this->assertSame(
            ['marca-escuro', 'marca-claro', 'marca-escuro', 'marca-claro'],
            $achados[2],
            'Ícone e nome precisam de uma versão para cada tema.'
        );

        foreach ($achados[1] as $arquivo) {
            $this->assertFileExists(public_path(ltrim($arquivo, '/')));
        }
    }
}
