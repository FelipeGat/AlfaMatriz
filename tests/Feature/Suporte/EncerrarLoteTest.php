<?php

namespace Tests\Feature\Suporte;

use App\Models\SuporteConversa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** O lote de limpeza de 01/12/2026: simula sem gravar, e com APPLY=1 encerra só o decidido. Dados fictícios. */
class EncerrarLoteTest extends TestCase
{
    use RefreshDatabase;

    private function conversa(int $g, string $nome): SuporteConversa
    {
        return SuporteConversa::create(['telefone' => '5527988'.str_pad((string) $g, 6, '0', STR_PAD_LEFT), 'nome_perfil' => $nome, 'situacao' => 'humano',
            'nao_lidas' => 7, 'gestor_conversa_id' => $g, 'ultima_entrada_em' => now()->subDays(5)]);
    }

    public function test_simulacao_nao_grava(): void
    {
        putenv('APPLY');
        $c = $this->conversa(48, 'Patricia');
        $this->artisan('suporte:encerrar-lote')->assertSuccessful();
        $this->assertSame(7, $c->fresh()->nao_lidas);
        $this->assertSame('humano', $c->fresh()->situacao);
    }

    public function test_aplicar_encerra_o_lote_e_poupa_o_resto(): void
    {
        putenv('APPLY=1');
        $lote = $this->conversa(48, 'Patricia');
        $thaynnan = $this->conversa(73, 'Thaynnan');
        $teste = $this->conversa(57, 'Felipe Gat');
        $alexandre = $this->conversa(58, 'Alexandre');
        $geise = $this->conversa(67, 'Geise');
        try {
            $this->artisan('suporte:encerrar-lote')->assertSuccessful();
        } finally {
            putenv('APPLY');
        }
        foreach ([$lote, $thaynnan, $teste] as $c) {
            $this->assertSame('pedro', $c->fresh()->situacao);
            $this->assertSame(0, $c->fresh()->nao_lidas);
        }
        $this->assertSame(7, $alexandre->fresh()->nao_lidas);
        $this->assertSame('humano', $geise->fresh()->situacao);
        $this->assertSame(0, $thaynnan->mensagens()->count(), 'janela fechada: o aviso não sai');
    }
}
