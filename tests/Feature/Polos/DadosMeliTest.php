<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\MlToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TKT-0049 — aba "Dados Meli" da ficha: reputação e Central de Promoções lidas AO VIVO no ML
 * com o token da própria empresa.
 *
 * O que os testes protegem (e não é óbvio no código):
 *   - só campanhas do ML: campanha/cupom/desconto criados pelo vendedor não aparecem;
 *   - "Participando" = campanha com item `started`; "Disponíveis sem opt-in" = só `candidate`,
 *     sem nada ativo nem programado (`pending`) — programado não é "sem opt-in";
 *   - campanha com mais de 50 itens é contada pelo paging.total de cada status;
 *   - token de outra conta (não a do Cust ID) não lê nada — nem chama o ML;
 *   - leitura que falhou não fica em cache.
 *
 * @group polos
 */
class DadosMeliTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'api.mercadolibre.com';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function ficha(string $cust = '111', array $token = []): MlbImplementacao
    {
        $empresa = MlbEmpresa::create([
            'nome' => "Loja Exemplo {$cust}", 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M2',
            'cust_id' => $cust, 'polo' => 'Arapongas', 'estagio' => 'Não Listado',
        ]);

        if ($token !== ['sem']) {
            MlToken::create(array_merge([
                'mlb_empresa_id' => $empresa->id,
                'ml_user_id'     => $cust,
                'access_token'   => "APP_USR-{$cust}",
                'refresh_token'  => "TG-{$cust}",
                'expires_at'     => now()->addHours(5),
                'status'         => 'active',
            ], $token));
        }

        return MlbImplementacao::create(['empresa_id' => $empresa->id, 'token' => "tok{$empresa->id}"]);
    }

    private function itens(array $status, ?int $total = null): array
    {
        return [
            'results' => array_map(fn ($s, $i) => ['id' => 'MLB' . (1000 + $i), 'status' => $s], $status, array_keys($status)),
            'paging'  => ['total' => $total ?? count($status), 'limit' => 50],
        ];
    }

    /** O ML de mentira: campanhas da conta, itens por campanha (e por status) e o /users. */
    private function mlComCampanhas(): void
    {
        $campanhas = ['results' => [
            ['id' => 'P-MLB100', 'type' => 'DEAL', 'status' => 'started', 'name' => 'Black Friday Casa', 'finish_date' => '2026-12-20T03:00:00Z', 'deadline_date' => '2026-12-15T03:00:00Z'],
            ['id' => 'P-MLB200', 'type' => 'MARKETPLACE_CAMPAIGN', 'status' => 'started', 'name' => 'Natal Móveis', 'finish_date' => '2026-12-26T03:00:00Z', 'deadline_date' => '2026-12-18T03:00:00Z'],
            ['id' => 'P-MLB300', 'type' => 'SMART', 'status' => 'pending', 'name' => 'Programada', 'finish_date' => '2026-12-31T03:00:00Z'],
            ['id' => 'P-MLB400', 'type' => 'SELLER_CAMPAIGN', 'status' => 'started', 'name' => 'Do vendedor'],
            ['id' => 'P-MLB500', 'type' => 'DEAL', 'status' => 'finished', 'name' => 'Acabou'],
            ['id' => 'P-MLB600', 'type' => 'VOLUME', 'status' => 'started', 'name' => 'Grande', 'finish_date' => '2027-01-10T03:00:00Z', 'deadline_date' => '2027-01-05T03:00:00Z'],
        ], 'paging' => ['total' => 6]];

        Http::fake(function ($request) use ($campanhas) {
            $url = $request->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            if (str_contains($url, '/seller-promotions/users/')) {
                return Http::response($campanhas);
            }
            if (str_contains($url, '/users/111')) {
                return Http::response(['id' => 111, 'seller_reputation' => [
                    'level_id' => '4_light_green', 'power_seller_status' => 'gold',
                    'metrics'  => [
                        'claims' => ['rate' => 0.012], 'delayed_handling_time' => ['rate' => 0.03],
                        'cancellations' => ['rate' => 0], 'sales' => ['completed' => 320],
                    ],
                ]]);
            }
            if (str_contains($url, '/promotions/P-MLB100/items')) {
                return Http::response($this->itens(['started', 'started', 'candidate']));
            }
            if (str_contains($url, '/promotions/P-MLB200/items')) {
                return Http::response($this->itens(['candidate', 'candidate', 'candidate']));
            }
            if (str_contains($url, '/promotions/P-MLB300/items')) {
                return Http::response($this->itens(['pending', 'candidate']));
            }
            if (str_contains($url, '/promotions/P-MLB600/items')) {
                // 120 itens: a 1ª página traz 50 candidatos; a contagem vem do paging.total.
                if (($q['status'] ?? null) === 'candidate') {
                    return Http::response($this->itens(['candidate'], 120));
                }
                if (in_array($q['status'] ?? null, ['started', 'pending'], true)) {
                    return Http::response($this->itens([], 0));
                }

                return Http::response($this->itens(array_fill(0, 50, 'candidate'), 120));
            }

            return Http::response(['message' => 'não esperado: ' . $url], 404);
        });
    }

    private function abrir(MlbImplementacao $impl, bool $atualizar = false)
    {
        $admin = User::factory()->create(['role' => 'admin']);

        return $this->actingAs($admin)
            ->getJson(route('mlb.implementacao.dados-meli', $impl->id) . ($atualizar ? '?atualizar=1' : ''))
            ->assertOk();
    }

    public function test_separa_participando_de_disponiveis_e_ignora_as_do_vendedor(): void
    {
        $this->mlComCampanhas();

        $r = $this->abrir($this->ficha())->json();

        $this->assertSame('ok', $r['situacao']);

        $this->assertSame(['P-MLB100'], array_column($r['participando'], 'id'));
        $this->assertSame(2, $r['participando'][0]['anuncios']);
        $this->assertSame('Campanha tradicional', $r['participando'][0]['rotulo']);

        // Prazo de adesão mais curto primeiro; programada (pending) não é "sem opt-in".
        $this->assertSame(['P-MLB200', 'P-MLB600'], array_column($r['disponiveis'], 'id'));
        $this->assertSame(3, $r['disponiveis'][0]['elegiveis']);
        $this->assertSame(120, $r['disponiveis'][1]['elegiveis'], 'mais de 50 itens: conta pelo paging.total');

        $ids = [...array_column($r['participando'], 'id'), ...array_column($r['disponiveis'], 'id')];
        $this->assertNotContains('P-MLB400', $ids, 'campanha do vendedor não entra');
        $this->assertNotContains('P-MLB500', $ids, 'campanha encerrada não entra');
        $this->assertNotContains('P-MLB300', $ids);

        $this->assertSame(4, $r['reputacao']['nivel']);
        $this->assertSame('gold', $r['reputacao']['medalha']);
        $this->assertEquals(1.2, $r['reputacao']['reclamacoes']);
        $this->assertEquals(0, $r['reputacao']['cancelamentos']);
    }

    public function test_conta_de_outra_loja_nao_le_nada(): void
    {
        Http::fake();

        $r = $this->abrir($this->ficha('111', ['ml_user_id' => '999']))->json();

        $this->assertSame('conta_diferente', $r['situacao']);
        $this->assertSame('999', $r['conta']);
        Http::assertNothingSent();
    }

    public function test_sem_conta_conectada(): void
    {
        Http::fake();

        $this->assertSame('sem_conta', $this->abrir($this->ficha('111', ['sem']))->json('situacao'));
        $this->assertSame('sem_conta', $this->abrir($this->ficha('222', ['status' => 'revoked']))->json('situacao'));
        Http::assertNothingSent();
    }

    public function test_falha_do_ml_nao_fica_em_cache(): void
    {
        $impl = $this->ficha();
        Http::fake(['*' => Http::response(['message' => 'fora do ar'], 500)]);

        $this->assertSame('erro', $this->abrir($impl)->json('situacao'));

        // O ML voltou: a próxima abertura lê de novo em vez de repetir o erro.
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->mlComCampanhas();
        $this->assertSame('ok', $this->abrir($impl)->json('situacao'));
    }

    public function test_quem_nao_abre_a_ficha_recebe_403(): void
    {
        $impl = $this->ficha();
        $consultor = User::factory()->create(['role' => 'consultor']);

        $this->actingAs($consultor)->getJson(route('mlb.implementacao.dados-meli', $impl->id))->assertForbidden();
    }
}
