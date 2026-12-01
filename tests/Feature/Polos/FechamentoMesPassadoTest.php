<?php

namespace Tests\Feature\Polos;

use App\Http\Controllers\PolosController;
use App\Models\MlbEmpresa;
use App\Models\PoloFaturamentoSnapshot;
use App\Models\PoloRosterSnapshot;
use App\Services\AdmanService;
use App\Services\MlCategoriaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Fechamento do mês passado no Faturamento Polos — queixa de 01/12/2026: "o mês vira, os M
 * avançam, e o fechamento do mês passado simplesmente não aparece".
 *
 * O CSV POLOS_MENSAL da Comercial parou em 28/10/2026, sem nenhuma linha de novembro. O
 * seletor listava só os meses do CSV mais o corrente: novembro só existia enquanto era o
 * corrente e sumiu na virada (Dezembro pulava para Outubro). E mesmo listado, o mês
 * fechado tirava a coorte M1 do CSV (vazia) e o faturamento parava no penúltimo dia (D-1).
 *
 * @group polos
 */
class FechamentoMesPassadoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(9, 30));
        config([
            'services.ecf.base'           => 'https://files.ecfconsultoria.com.br/api/v1',
            'services.ecf.key'            => 'test-key',
            'services.adman.polos_pausa_ms' => 0,
        ]);
        Cache::flush();
    }

    /** CSV só com outubro — o estado de produção em 01/12/2026. */
    private function csvParadoEmOutubro(array $linhas = []): void
    {
        $linhas = $linhas ?: [
            ['TIM_MONTH_ID' => '202610', 'COMPARATIVO' => 'PARCIAL', 'CUS_CUST_ID_SEL' => '9999,0', 'MESES_NO_PROGRAMA' => '1', 'CUS_NICKNAME' => 'OUTUBRO', 'LOCALIDADE' => 'Arapongas'],
        ];

        Http::fake([
            '*/files/*/json*' => Http::response(['returned' => count($linhas), 'limited' => false, 'rows' => $linhas], 200),
            '*/files*'        => Http::response(['data' => [[
                'id' => 'arquivo-polos-01', 'filename' => 'SFTP_ECF_COMERCIO_POLOS_MENSAL.csv',
                'etlStatus' => 'done', 'downloadedAt' => '2026-10-28T15:00:04Z',
            ]], 'total' => 1], 200),
        ]);
    }

    private function empresa(string $nome, string $cust, string $fase): MlbEmpresa
    {
        return MlbEmpresa::create([
            'nome' => $nome, 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => $fase,
            'polo' => 'Arapongas', 'estagio' => 'Não Listado', 'cust_id' => $cust,
        ]);
    }

    private function congelada(string $mes, MlbEmpresa $e, string $fase): void
    {
        PoloRosterSnapshot::create([
            'mes' => $mes, 'cust_id' => $e->cust_id, 'mlb_empresa_id' => $e->id, 'nome' => $e->nome,
            'fase' => $fase, 'polo' => 'Arapongas', 'problema' => false, 'problema_desconsidera_meta' => false,
            'origem' => PoloRosterSnapshot::ORIGEM_VIVO, 'congelado_em' => now(),
        ]);
    }

    private function faturou(string $mes, string $cust, float $valor): void
    {
        PoloFaturamentoSnapshot::create([
            'mes' => $mes, 'cust_id' => $cust, 'faturamento' => $valor,
            'faturamento_moveis' => $valor, 'ads' => 0, 'synced_at' => now(),
        ]);
    }

    private function meses(array $ck): array
    {
        return array_column($ck['meses'], 'parcial', 'value');
    }

    public function test_mes_passado_aparece_fechado_mesmo_sem_linha_no_csv(): void
    {
        $this->csvParadoEmOutubro();

        $ck = app(PolosController::class)->montarCockpit();

        $this->assertSame(['202612' => true, '202611' => false, '202610' => false], $this->meses($ck),
            'Novembro tem de estar entre dezembro e outubro, como mês fechado.');
        $this->assertSame('202612', $ck['mesSelecionado'], 'O padrão continua sendo o mês corrente.');
    }

    public function test_buraco_de_varios_meses_entre_o_csv_e_o_corrente_e_preenchido(): void
    {
        $this->travelTo(now()->setDate(2027, 2, 3));
        $this->csvParadoEmOutubro();

        $ck = app(PolosController::class)->montarCockpit();

        $this->assertSame(['202702', '202701', '202612', '202611', '202610'], array_column($ck['meses'], 'value'));
    }

    public function test_sem_csv_nenhum_o_mes_passado_entra_mesmo_assim(): void
    {
        Http::fake([
            '*/files/*/json*' => Http::response(['returned' => 0, 'limited' => false, 'rows' => []], 200),
            '*/files*'        => Http::response(['data' => [['id' => 'a', 'etlStatus' => 'done', 'downloadedAt' => now()->toIso8601String()]]], 200),
        ]);

        $ck = app(PolosController::class)->montarCockpit();

        $this->assertSame(['202612' => true, '202611' => false], $this->meses($ck));
    }

    public function test_fechamento_de_novembro_sem_csv_usa_a_foto_congelada_com_a_coorte_m1(): void
    {
        $this->csvParadoEmOutubro();

        // Novembro: M4 que bateu a meta (hoje Encerrado), M2 abaixo, M1 vendendo e M0.
        $m4 = $this->empresa('Graduou', '1111', 'Encerrado');
        $m2 = $this->empresa('Segundo', '2222', 'M3');
        $m1 = $this->empresa('Entrante', '3333', 'M2');
        $m0 = $this->empresa('Implantando', '4444', 'M1');
        $this->congelada('202611', $m4, 'M4');
        $this->congelada('202611', $m2, 'M2');
        $this->congelada('202611', $m1, 'M1');
        $this->congelada('202611', $m0, 'M0');
        $this->faturou('202611', '1111', 20000);
        $this->faturou('202611', '2222', 500);
        $this->faturou('202611', '3333', 3000);

        $ck = app(PolosController::class)->montarCockpit('202611');

        $this->assertSame('202611', $ck['mesSelecionado']);
        $this->assertFalse($ck['parcial']);
        $this->assertSame(2, $ck['statusDist']['total'], 'A meta conta só M2–M4: a coorte M1 congelada fica fora.');
        $this->assertSame(1, $ck['statusDist']['Sim']);
        $this->assertSame(2, $ck['m1']['total'], 'A coorte M1 (M1 + M0) vem da foto, não do CSV vazio.');
        $this->assertSame(1, $ck['m1']['faturando']);

        $porFase = array_column($ck['faturamentoPorFase'], 'faturamento', 'fase');
        $this->assertEquals(3000.0, $porFase['M1'], 'O total de novembro soma o M1 — sem ele o fechamento ficava menor.');
        $this->assertEquals(20000.0, $porFase['M4']);
    }

    public function test_congelar_ao_vivo_guarda_a_coorte_m1_e_a_fase_da_meta_vence_no_cust_repetido(): void
    {
        $this->empresa('Ativa', '5001', 'M3');
        $this->empresa('Onboarding', '5002', 'M1');
        $this->empresa('Implantacao', '5003', 'M0');
        $this->empresa('Duplicada M0', '5004', 'M0'); // criada antes: vem primeiro no banco
        $this->empresa('Duplicada M2', '5004', 'M2');

        $this->artisan('polos:congelar-roster', ['--apply' => true])->assertSuccessful();

        $this->assertSame(
            ['5001' => 'M3', '5002' => 'M1', '5003' => 'M0', '5004' => 'M2'],
            PoloRosterSnapshot::where('mes', '202612')->orderBy('cust_id')->pluck('fase', 'cust_id')->all(),
        );
    }

    public function test_completar_mes_passado_so_com_a_coorte_m1_nao_mexe_na_foto_dos_ativos(): void
    {
        // Foto de 30/11: a M4 está congelada; o log diz outra coisa sobre ela, mas a foto manda.
        $m4 = $this->empresa('Graduou', '6001', 'Encerrado');
        $this->congelada('202611', $m4, 'M4');
        $entrante = $this->empresa('Entrante', '6002', 'M2'); // era M1 em novembro
        $velha = $this->empresa('Ja saiu', '6003', 'M2');
        $this->congelada('202611', $velha, 'M3');

        // Todas existiam em novembro (o backfill descarta quem foi criada depois do mês).
        DB::table('mlb_empresas')->update(['created_at' => '2026-10-01 00:00:00']);

        DB::table('activity_log')->insert([
            'log_name' => 'default', 'description' => 'Empresa MLB atualizada', 'subject_type' => MlbEmpresa::class,
            'subject_id' => $entrante->id, 'created_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00',
            'properties' => json_encode(['old' => ['fase' => 'M1'], 'attributes' => ['fase' => 'M2']]),
        ]);

        $this->artisan('polos:congelar-roster', [
            '--mes' => '202611', '--do-log' => true, '--fases' => 'M1,M0', '--apply' => true,
        ])->assertSuccessful();

        $this->assertSame(
            ['6001' => 'M4', '6002' => 'M1', '6003' => 'M3'],
            PoloRosterSnapshot::where('mes', '202611')->orderBy('cust_id')->pluck('fase', 'cust_id')->all(),
            'Só a coorte M1 entra; as linhas dos ativos ficam como a foto do último dia.',
        );
    }

    public function test_fases_invalida_e_recusada(): void
    {
        $this->artisan('polos:congelar-roster', ['--fases' => 'M9'])->assertFailed();
    }

    private function admanFake(array &$chamados): void
    {
        $this->mock(AdmanService::class, function ($m) use (&$chamados) {
            $m->shouldReceive('fetchPerformanceBreakdown')->andReturnUsing(
                function ($cust, $de = null, $ate = null) use (&$chamados) {
                    $chamados[] = substr(str_replace('-', '', (string) $de), 0, 6) . ":{$cust}";

                    return ['gross_billing' => 1000.0, 'net_por_categoria' => []];
                },
            );
            $m->shouldReceive('fetchAdsInvestmentTotal')->andReturn(0.0);
            $m->shouldIgnoreMissing();
        });
        $this->mock(MlCategoriaService::class)->shouldIgnoreMissing();
    }

    public function test_warm_do_dia_1_refaz_o_mes_que_fechou_com_quem_era_m4_nele(): void
    {
        $graduou = $this->empresa('Graduou', '7001', 'Encerrado'); // M4 em novembro
        $this->congelada('202611', $graduou, 'M4');
        $this->empresa('Ativa', '7002', 'M3');

        $chamados = [];
        $this->admanFake($chamados);

        $this->artisan('polos:warm')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['7001', '7002'],
            PoloFaturamentoSnapshot::where('mes', '202611')->pluck('cust_id')->all(),
            'O fechamento de novembro é refeito, inclusive para quem virou Encerrado.');
        $this->assertSame(['7002'], PoloFaturamentoSnapshot::where('mes', '202612')->pluck('cust_id')->all(),
            'O mês corrente segue só com o cadastro ao vivo.');
    }

    public function test_warm_do_meio_do_mes_nao_refaz_o_mes_passado(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 15));
        $this->empresa('Ativa', '7002', 'M3');

        $chamados = [];
        $this->admanFake($chamados);

        $this->artisan('polos:warm')->assertSuccessful();

        $this->assertSame(0, PoloFaturamentoSnapshot::where('mes', '202611')->count());
        $this->assertSame(1, PoloFaturamentoSnapshot::where('mes', '202612')->count());
    }
}
