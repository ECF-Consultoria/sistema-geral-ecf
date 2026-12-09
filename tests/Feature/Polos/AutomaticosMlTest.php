<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\MlToken;
use App\Models\PoloAutomaticosMl;
use App\Models\User;
use App\Services\Polos\AutomaticosMlPolos;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * TKT-0050 — Central de Promoção, ME1 e Places do Painel Polos marcados pelo Mercado Livre.
 *
 * O `polos:automaticos-ml` lê, com o token de cada empresa dos polos, a preferência de envio
 * (ME1 e Places) e as campanhas da Central de Promoções, e promove a ficha para "Sim"/"Ativo".
 *
 * O que estes testes protegem (e não é óbvio no código):
 *   - só promove: o ML dizer "não" não mexe no que o time marcou (Solicitado, Em contratação...);
 *   - campanha criada pelo próprio vendedor não conta para a Central de Promoção;
 *   - parte que o ML não respondeu não apaga a última leitura boa;
 *   - token de outra conta (não a do Cust ID) nem chega a consultar;
 *   - a Planilha de Produtos não derruba o ME1 "Ativo" para "Precisa de ME1".
 *
 * @group polos
 */
class AutomaticosMlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** Empresa POLOS com ficha e conta do ML conectada. `$opts`: ficha (attrs), conta (ml_user_id). */
    private function empresa(string $cust, array $ficha = [], array $opts = []): MlbEmpresa
    {
        $empresa = MlbEmpresa::create([
            'nome' => "Loja Exemplo {$cust}", 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M2',
            'cust_id' => $cust, 'polo' => 'Arapongas', 'estagio' => 'Não Listado',
        ]);
        MlbImplementacao::create(array_merge(['empresa_id' => $empresa->id, 'token' => "tok{$empresa->id}"], $ficha));
        MlToken::create([
            'mlb_empresa_id' => $empresa->id,
            'ml_user_id'     => $opts['conta'] ?? $cust,
            'access_token'   => "APP_USR-{$cust}",
            'refresh_token'  => "TG-{$cust}",
            'expires_at'     => now()->addHours(5),
            'status'         => 'active',
        ]);

        return $empresa;
    }

    /** Preferência de envio no formato do ML. */
    private function prefs(bool $me1, bool $places): array
    {
        $tiposMe2 = [['type' => 'drop_off', 'status' => 'active']];
        if ($places) {
            $tiposMe2[] = ['type' => 'xd_drop_off', 'status' => 'active'];
        }
        $logistica = [['mode' => 'me2', 'types' => $tiposMe2]];
        if ($me1) {
            $logistica[] = ['mode' => 'me1', 'types' => [['type' => 'default', 'status' => 'active']]];
        }

        return ['modes' => $me1 ? ['me2', 'me1', 'custom'] : ['me2', 'custom'], 'logistics' => $logistica];
    }

    /**
     * O ML de mentira, por conta (quem decide é o token do pedido). Cada conta:
     * prefs (array ou código de erro) e campanhas (lista de [id, type, itens por status]).
     */
    private function mlResponde(array $porCust): void
    {
        Http::fake(function ($request) use ($porCust) {
            $url  = $request->url();
            $cust = str_replace('Bearer APP_USR-', '', $request->header('Authorization')[0] ?? '');
            $conf = $porCust[$cust] ?? null;
            if ($conf === null) {
                return Http::response(['message' => 'conta não esperada'], 404);
            }

            if (str_contains($url, '/shipping_preferences')) {
                $p = $conf['prefs'] ?? 404;

                return is_int($p) ? Http::response(['message' => 'erro'], $p) : Http::response($p);
            }
            if (str_contains($url, '/seller-promotions/users/')) {
                $results = array_map(fn ($c) => [
                    'id' => $c[0], 'type' => $c[1], 'status' => 'started', 'name' => "Campanha {$c[0]}",
                    'finish_date' => now()->addDays(10)->toIso8601String(),
                ], $conf['campanhas'] ?? []);

                return Http::response(['results' => $results, 'paging' => ['total' => count($results)]]);
            }
            foreach ($conf['campanhas'] ?? [] as $c) {
                if (str_contains($url, "/promotions/{$c[0]}/items")) {
                    $itens = array_map(fn ($s, $i) => ['id' => 'MLB' . (1000 + $i), 'status' => $s], $c[2], array_keys($c[2]));

                    return Http::response(['results' => $itens, 'paging' => ['total' => count($itens), 'limit' => 50]]);
                }
            }
            if (preg_match('#/users/\d+$#', parse_url($url, PHP_URL_PATH) ?? '')) {
                return Http::response(['id' => (int) $cust, 'seller_reputation' => []]);
            }

            return Http::response(['message' => 'não esperado: ' . $url], 404);
        });
    }

    private function ficha(MlbEmpresa $empresa): MlbImplementacao
    {
        return MlbImplementacao::where('empresa_id', $empresa->id)->first();
    }

    // ─── Promoção ────────────────────────────────────────────────────────────

    public function test_o_ml_confirma_e_a_ficha_sobe_para_sim_e_ativo(): void
    {
        $empresa = $this->empresa('111', ['central_promocao' => 'Não', 'me1' => 'Em contratação', 'places' => 'Solicitado']);
        $this->mlResponde(['111' => [
            'prefs'     => $this->prefs(me1: true, places: true),
            'campanhas' => [['P-MLB100', 'DEAL', ['started', 'candidate']]],
        ]]);

        $this->artisan('polos:automaticos-ml', ['--apply' => true])->assertExitCode(0);

        $ficha = $this->ficha($empresa);
        $this->assertSame('Sim', $ficha->central_promocao);
        $this->assertSame('Ativo', $ficha->me1);
        $this->assertSame('Ativo', $ficha->places);

        $leitura = PoloAutomaticosMl::where('mlb_empresa_id', $empresa->id)->first();
        $this->assertTrue($leitura->central_promocao);
        $this->assertTrue($leitura->me1);
        $this->assertTrue($leitura->places);
        $this->assertTrue($leitura->fresca());

        // Histórico: quem mudou foi o ML, com o valor anterior de cada coluna.
        $log = Activity::where('log_name', 'implementacao')->latest('id')->first();
        $this->assertSame('mercado_livre', $log->properties['origem']);
        $this->assertSame('Em contratação', $log->properties['mudancas']['me1']['anterior']);
        $this->assertSame('Solicitado', $log->properties['mudancas']['places']['anterior']);
        $this->assertStringContainsString('Central de Promoção = "Sim"', $log->description);
    }

    public function test_so_promove_nunca_rebaixa(): void
    {
        $empresa = $this->empresa('222', ['central_promocao' => 'Sim', 'me1' => 'Em contratação', 'places' => 'Falta certificado A1']);
        $this->mlResponde(['222' => [
            'prefs'     => $this->prefs(me1: false, places: false),
            'campanhas' => [],
        ]]);

        $this->artisan('polos:automaticos-ml', ['--apply' => true])->assertExitCode(0);

        $ficha = $this->ficha($empresa);
        $this->assertSame('Sim', $ficha->central_promocao);
        $this->assertSame('Em contratação', $ficha->me1);
        $this->assertSame('Falta certificado A1', $ficha->places);
        $this->assertSame(0, Activity::where('log_name', 'implementacao')->count());

        // A leitura fica guardada (o ML disse "não"), só não mexe na ficha.
        $leitura = PoloAutomaticosMl::where('mlb_empresa_id', $empresa->id)->first();
        $this->assertFalse($leitura->central_promocao);
        $this->assertFalse($leitura->me1);
        $this->assertFalse($leitura->places);
    }

    public function test_campanha_do_vendedor_e_campanha_sem_anuncio_ativo_nao_contam(): void
    {
        $empresa = $this->empresa('333', ['central_promocao' => 'Não']);
        $this->mlResponde(['333' => [
            'prefs'     => $this->prefs(me1: false, places: false),
            'campanhas' => [
                ['P-MLB400', 'SELLER_CAMPAIGN', ['started', 'started']],   // do vendedor
                ['P-MLB500', 'DEAL', ['candidate', 'candidate']],          // só elegível
                ['P-MLB600', 'SMART', ['pending']],                        // programado
            ],
        ]]);

        $this->artisan('polos:automaticos-ml', ['--apply' => true])->assertExitCode(0);

        $this->assertSame('Não', $this->ficha($empresa)->central_promocao);
        $this->assertFalse(PoloAutomaticosMl::where('mlb_empresa_id', $empresa->id)->value('central_promocao'));
    }

    public function test_parte_sem_resposta_guarda_a_ultima_leitura_boa(): void
    {
        $empresa = $this->empresa('444', ['me1' => 'Ativo', 'places' => 'Ativo']);
        PoloAutomaticosMl::create([
            'mlb_empresa_id' => $empresa->id, 'central_promocao' => false, 'me1' => true, 'places' => true,
            'verificado_em' => now()->subDay(),
        ]);
        $this->mlResponde(['444' => [
            'prefs'     => 500,   // shipping_preferences fora do ar
            'campanhas' => [['P-MLB100', 'DEAL', ['started']]],
        ]]);

        $this->artisan('polos:automaticos-ml', ['--apply' => true])->assertExitCode(0);

        $leitura = PoloAutomaticosMl::where('mlb_empresa_id', $empresa->id)->first();
        $this->assertTrue($leitura->central_promocao);
        $this->assertTrue($leitura->me1, 'sem resposta não apaga o ME1 lido antes');
        $this->assertTrue($leitura->places);
        $this->assertSame('Sim', $this->ficha($empresa)->central_promocao);
    }

    public function test_conta_conectada_diferente_do_cust_nao_e_consultada(): void
    {
        $empresa = $this->empresa('555', ['me1' => 'Em contratação'], ['conta' => '999']);
        $this->mlResponde(['555' => ['prefs' => $this->prefs(me1: true, places: true)]]);

        $this->artisan('polos:automaticos-ml', ['--apply' => true])
            ->expectsOutputToContain('a conta conectada não é a do Cust ID')
            ->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertSame('Em contratação', $this->ficha($empresa)->me1);
        $this->assertNull(PoloAutomaticosMl::where('mlb_empresa_id', $empresa->id)->first());
    }

    public function test_sem_apply_so_mostra_e_nao_grava(): void
    {
        $empresa = $this->empresa('666', ['me1' => 'Em contratação']);
        $this->mlResponde(['666' => ['prefs' => $this->prefs(me1: true, places: false), 'campanhas' => []]]);

        $this->artisan('polos:automaticos-ml')
            ->expectsOutputToContain('ME1 sim (ficha: Em contratação)')
            ->assertExitCode(0);

        $this->assertSame('Em contratação', $this->ficha($empresa)->me1);
        $this->assertSame(0, PoloAutomaticosMl::count());
    }

    public function test_places_e_o_tipo_xd_drop_off_ativo_no_me2(): void
    {
        $this->assertTrue(AutomaticosMlPolos::temPlaces($this->prefs(me1: false, places: true)));
        $this->assertFalse(AutomaticosMlPolos::temPlaces($this->prefs(me1: false, places: false)));
        $this->assertFalse(AutomaticosMlPolos::temPlaces(['logistics' => [
            ['mode' => 'me2', 'types' => [['type' => 'xd_drop_off', 'status' => 'inactive']]],
        ]]));
        $this->assertFalse(AutomaticosMlPolos::temPlaces([]));
    }

    // ─── Convivência com a regra da Planilha de Produtos ─────────────────────

    public function test_planilha_com_embalagem_grande_nao_derruba_o_me1_ativo(): void
    {
        $empresa = $this->empresa('777', ['me1' => 'Ativo', 'me1_manual' => false, 'dados' => MlbImplementacao::dadosPadrao(), 'token' => Str::random(48)]);
        $ficha   = $this->ficha($empresa);

        $this->patch(route('implementacao.salvar', $ficha->token), [
            'id'    => 'planilha_produtos',
            'campo' => 'produtos',
            'valor' => [['sku' => 'A1', 'produto' => 'Item grande', 'altura_emb' => '210', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '5']],
        ])->assertOk();

        $this->assertSame('Ativo', $ficha->fresh()->me1);
    }

    // ─── Tela e agendamento ──────────────────────────────────────────────────

    public function test_painel_manda_o_selo_so_com_leitura_fresca_e_confirmada(): void
    {
        $fresca = $this->empresa('801', ['me1' => 'Ativo', 'places' => 'Ativo']);
        $velha  = $this->empresa('802', ['me1' => 'Ativo']);
        $nada   = $this->empresa('803');

        PoloAutomaticosMl::create(['mlb_empresa_id' => $fresca->id, 'central_promocao' => false, 'me1' => true, 'places' => true, 'verificado_em' => now()->subHour()]);
        PoloAutomaticosMl::create(['mlb_empresa_id' => $velha->id, 'me1' => true, 'verificado_em' => now()->subDays(5)]);

        $this->withoutVite();
        $resposta = $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('mlb.polos-painel'));
        $resposta->assertOk();
        $linhas = collect($resposta->viewData('page')['props']['empresas'])->keyBy('id');

        $this->assertTrue($linhas[$fresca->id]['auto_ml']['me1']);
        $this->assertTrue($linhas[$fresca->id]['auto_ml']['places']);
        $this->assertFalse($linhas[$fresca->id]['auto_ml']['central_promocao']);
        $this->assertFalse($linhas[$velha->id]['auto_ml']['me1']);
        $this->assertNull($linhas[$nada->id]['auto_ml']);
    }

    public function test_roda_todo_dia_as_0850_depois_dos_anuncios_ativos(): void
    {
        $eventos = collect(app(Schedule::class)->events());
        $ev      = $eventos->first(fn ($e) => str_contains((string) $e->command, 'polos:automaticos-ml'));

        $this->assertNotNull($ev);
        $this->assertStringContainsString('--apply', (string) $ev->command);
        $this->assertSame('50 8 * * *', $ev->expression);
        $this->assertSame('America/Sao_Paulo', $ev->timezone);
    }
}
