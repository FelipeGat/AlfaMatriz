<?php

namespace Tests\Feature\IntegracaoMultiSistema;

use App\Models\Sistema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * O que a Matriz pode fazer com um sistema é declarado na linha dele, não
 * deduzido do slug. Estes testes protegem as duas pontas: a declaração chegar
 * em produção, e o código perguntar a coisa certa.
 */
class CapacidadesDoSistemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @spec:AC-155 O AlfaGym em produção acorda com as capacidades que já
     * exercia. A carga vive na migration porque o deploy roda `migrate`, não
     * `db:seed` — se dependesse do seeder, publicar a generalização faria as
     * ações de licença sumirem da tela sem nada acusar.
     */
    public function test_backfill_da_migration_da_ao_alfagym_o_que_ele_ja_fazia(): void
    {
        // Volta ao mundo anterior à migration: a coluna não existe e a linha do
        // AlfaGym está lá, como está em produção hoje.
        //
        // Aponta para a migration pelo caminho, não por `--step`: qualquer
        // migration criada depois desta faria o passo cair na errada, e o teste
        // passaria a provar outra coisa em silêncio.
        $this->artisan('migrate:rollback', [
            '--path' => 'database/migrations/2026_08_11_090000_adicionar_capacidades_aos_sistemas.php',
        ])->assertSuccessful();

        DB::table('sistemas')->insert([
            'nome' => 'AlfaGym', 'slug' => 'alfagym', 'categoria' => 'saas',
            'unidade_cobranca' => 'academia ativa', 'ativo' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // É a própria migration que precisa preencher — sem seeder nenhum,
        // exatamente como `deploy/publicar.sh` faz.
        $this->artisan('migrate')->assertSuccessful();

        $alfagym = Sistema::where('slug', 'alfagym')->firstOrFail();

        $this->assertTrue($alfagym->suporta('gerencia_licenca'), 'Sem esta capacidade as ações de licença somem da tela do gym.');
        $this->assertTrue($alfagym->suporta('provisiona_revenda'));
        $this->assertTrue($alfagym->suporta('provisiona_cliente'));
        $this->assertTrue($alfagym->suporta('exige_admin_no_cliente'));
        $this->assertTrue($alfagym->suporta('sincroniza'));
    }

    /**
     * @spec:AC-156 Um sistema sem a capacidade declarada não a tem. É o padrão
     * seguro: sistema novo não ganha poder por descuido.
     */
    public function test_sistema_sem_capacidade_declarada_nao_suporta_nada(): void
    {
        $sistema = Sistema::factory()->create();

        $this->assertFalse($sistema->suporta('gerencia_licenca'));
        $this->assertFalse($sistema->suporta('sincroniza'));
    }

    /**
     * @spec:AC-156 Capacidade nula (linha antiga, anterior ao backfill) não
     * quebra — responde "não sabe fazer", em vez de estourar.
     */
    public function test_capacidade_nula_nao_quebra(): void
    {
        $sistema = Sistema::factory()->create();
        DB::table('sistemas')->where('id', $sistema->id)->update(['capacidades' => null]);

        $this->assertFalse($sistema->fresh()->suporta('sincroniza'));
    }

    /**
     * @spec:AC-157 O AlfaControl saiu da fase só-leitura em 31/08/2026: lê e
     * gerencia licença pela Matriz. Cadastro (revenda/cliente) continua sendo
     * do painel dele — provisionar segue fora.
     */
    public function test_alfacontrol_gerencia_licenca_mas_nao_provisiona(): void
    {
        $alfacontrol = Sistema::factory()->alfacontrol()->create();

        $this->assertTrue($alfacontrol->suporta('sincroniza'));
        $this->assertTrue($alfacontrol->suporta('sincroniza_modulos'));
        $this->assertTrue($alfacontrol->suporta('sincroniza_licencas'));
        $this->assertTrue($alfacontrol->suporta('gerencia_licenca'));

        $this->assertFalse($alfacontrol->suporta('provisiona_revenda'));
        $this->assertFalse($alfacontrol->suporta('provisiona_cliente'));
        $this->assertFalse($alfacontrol->suporta('exige_admin_no_cliente'));
    }

    /**
     * T-598: a migração liga a licença do AlfaJornada num banco em que ele só
     * media uso — como está em produção — sem tirar o que ele já tinha, e o
     * down() tira só as duas que ela pôs.
     */
    public function test_migracao_liga_a_licenca_do_alfajornada_sem_perder_o_uso(): void
    {
        $migracao = 'database/migrations/2026_11_18_100000_licenca_no_alfajornada.php';

        $this->artisan('migrate:rollback', ['--path' => $migracao])->assertSuccessful();

        DB::table('sistemas')->insert([
            'nome' => 'AlfaJornada', 'slug' => 'alfajornada', 'categoria' => 'saas',
            'unidade_cobranca' => 'funcionário ativo', 'ativo' => true,
            'capacidades' => json_encode(['sincroniza', 'sincroniza_uso']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('migrate', ['--path' => $migracao])->assertSuccessful();

        $jornada = Sistema::where('slug', 'alfajornada')->firstOrFail();
        $this->assertTrue($jornada->suporta('sincroniza_licencas'));
        $this->assertTrue($jornada->suporta('gerencia_licenca'));
        $this->assertTrue($jornada->suporta('sincroniza_uso'), 'Ligar a licença não pode desligar a medição de uso.');
        $this->assertFalse($jornada->suporta('provisiona_cliente'));

        $this->artisan('migrate:rollback', ['--path' => $migracao])->assertSuccessful();

        $this->assertSame(
            ['sincroniza', 'sincroniza_uso'],
            $jornada->fresh()->capacidades
        );
    }

    /**
     * T-651: o AlfaHealth (ainda `alfamed` no cadastro) chega a produção sem
     * capacidade nenhuma. A migração o põe no ciclo com a licença ligada, sem
     * medir uso nem provisionar, e o down() devolve a lista vazia.
     */
    public function test_migracao_liga_o_ciclo_e_a_licenca_do_alfahealth(): void
    {
        $migracao = 'database/migrations/2026_11_24_100000_licenca_no_alfahealth.php';

        $this->artisan('migrate:rollback', ['--path' => $migracao])->assertSuccessful();

        DB::table('sistemas')->insert([
            'nome' => 'AlfaMed', 'slug' => 'alfamed', 'categoria' => 'saas',
            'unidade_cobranca' => 'vidas agregadas', 'ativo' => true,
            'capacidades' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('migrate', ['--path' => $migracao])->assertSuccessful();

        $health = Sistema::where('slug', 'alfamed')->firstOrFail();
        $this->assertTrue($health->suporta('sincroniza'), 'Sem `sincroniza` o ciclo horário nem o enxerga.');
        $this->assertTrue($health->suporta('sincroniza_licencas'));
        $this->assertTrue($health->suporta('gerencia_licenca'));
        $this->assertFalse($health->suporta('sincroniza_uso'));
        $this->assertFalse($health->suporta('provisiona_cliente'));
        $this->assertNull($health->base_url, 'Endereço se põe pela tela: por migração iria também para o staging.');

        $this->artisan('migrate:rollback', ['--path' => $migracao])->assertSuccessful();

        $this->assertSame([], $health->fresh()->capacidades);
    }

    /**
     * T-651: o nome vira AlfaHealth para o changelog achar o sistema pelo
     * cabeçalho; o slug fica, porque é a âncora do contrato. Nome posto à mão
     * não é sobrescrito, e o down() devolve o antigo.
     */
    public function test_migracao_renomeia_o_alfamed_para_alfahealth_sem_trocar_o_slug(): void
    {
        $migracao = 'database/migrations/2026_11_24_100100_alfamed_passa_a_se_chamar_alfahealth.php';

        $this->artisan('migrate:rollback', ['--path' => $migracao])->assertSuccessful();

        DB::table('sistemas')->insert([
            'nome' => 'AlfaMed', 'slug' => 'alfamed', 'categoria' => 'saas',
            'unidade_cobranca' => 'vidas agregadas', 'ativo' => true,
            'capacidades' => json_encode([]),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('migrate', ['--path' => $migracao])->assertSuccessful();

        $health = Sistema::where('slug', 'alfamed')->firstOrFail();
        $this->assertSame('AlfaHealth', $health->nome);

        $this->artisan('migrate:rollback', ['--path' => $migracao])->assertSuccessful();
        $this->assertSame('AlfaMed', $health->fresh()->nome);

        $health->update(['nome' => 'AlfaHealth Clínicas']);
        $this->artisan('migrate', ['--path' => $migracao])->assertSuccessful();
        $this->assertSame('AlfaHealth Clínicas', $health->fresh()->nome, 'Nome posto pela tela não pode ser sobrescrito.');
    }

    /**
     * @spec:AC-158 A consulta por capacidade acha os sistemas certos — é o que
     * substitui o `where('slug', 'alfagym')` espalhado pelos controllers.
     */
    public function test_consulta_por_capacidade_filtra_os_sistemas(): void
    {
        Sistema::factory()->alfagym()->create();
        Sistema::factory()->alfacontrol()->create();
        Sistema::factory()->create();

        $this->assertSame(
            ['alfacontrol', 'alfagym'],
            Sistema::comCapacidade('sincroniza')->pluck('slug')->sort()->values()->all()
        );

        $this->assertSame(
            ['alfacontrol', 'alfagym'],
            Sistema::comCapacidade('gerencia_licenca')->pluck('slug')->sort()->values()->all()
        );

        $this->assertSame(
            ['alfagym'],
            Sistema::comCapacidade('provisiona_cliente')->pluck('slug')->all()
        );
    }

    /**
     * @spec:AC-159 `integravel()` separa "cadastrado" de "pronto para
     * conversar". Sistema sem endereço ou sem chave é o estado normal entre
     * publicar a integração e configurá-la — não é erro, e o sync o ignora.
     */
    public function test_integravel_exige_ativo_endereco_e_chave(): void
    {
        $this->assertFalse(
            Sistema::factory()->create(['base_url' => 'https://x.test', 'token' => null])->integravel(),
            'Sem chave não dá para conversar.'
        );

        $this->assertFalse(
            Sistema::factory()->create(['base_url' => null, 'token' => 'x'])->integravel(),
            'Sem endereço não dá para conversar.'
        );

        $this->assertFalse(
            Sistema::factory()->create(['base_url' => 'https://x.test', 'token' => 'x', 'ativo' => false])->integravel(),
            'Sistema desativado não participa.'
        );

        $this->assertTrue(
            Sistema::factory()->configurado()->create()->integravel()
        );
    }

    /**
     * @spec:AC-160 A factory cria sistemas distintos sem colidir no slug
     * único. Sem isto nenhum teste multi-sistema é possível.
     */
    public function test_factory_cria_varios_sistemas_sem_colidir(): void
    {
        $sistemas = Sistema::factory()->count(3)->create();

        $this->assertCount(3, $sistemas->pluck('slug')->unique());
    }
}
