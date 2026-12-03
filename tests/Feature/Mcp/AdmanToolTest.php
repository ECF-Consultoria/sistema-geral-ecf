<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Adman\LeitorAdman;
use App\Models\AdmanCampaignMetric;
use App\Models\AdmanMetric;
use App\Models\MlbEmpresa;
use App\Models\User;
use App\Services\AdmanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as RequisicaoHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `adman` — o que o Admin guardou da Adman e as consultas ao vivo (API MCP da
 * Adman, mockada), com o recorte de conta de cada perfil.
 */
class AdmanToolTest extends TestCase
{
    use ChamaMcp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.adman_mcp.url'       => 'https://mcp.ad-man.io/v1/mcp',
            'services.adman_mcp.api_key'   => 'chave-principal',
            'services.adman.polos_api_key' => 'chave-polos',
        ]);
        // Lista de contas da chave dos Polos já lida: nenhuma chamada para descobrir a chave.
        Cache::forever(AdmanService::CACHE_CONTAS_CHAVE_POLOS, ['contas' => ['555001'], 'lido_em' => now()->toIso8601String()]);
    }

    // ═══ Apoio ═══

    private function adman(User $usuario, array $argumentos = []): array
    {
        $resultado = $this->rpc($usuario, 'tools/call', ['name' => 'adman', 'arguments' => (object) $argumentos])
            ->assertOk()
            ->json('result');

        $this->assertFalse(
            $resultado['isError'] ?? false,
            'A ferramenta respondeu erro: '.json_encode($resultado['content'] ?? null, JSON_UNESCAPED_UNICODE)
        );

        return json_decode($resultado['content'][0]['text'], true);
    }

    private function admanResponde(array $dados): void
    {
        Http::fake(['mcp.ad-man.io/*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['structuredContent' => $dados, 'content' => []]])]);
    }

    /** Resposta por ferramenta da Adman: ['get_accounts' => [...], ...]. */
    private function admanPorFerramenta(array $porNome): void
    {
        Http::fake(['mcp.ad-man.io/*' => fn (RequisicaoHttp $r) => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
            'structuredContent' => $porNome[$r['params']['name']] ?? [], 'content' => [],
        ]])]);
    }

    private function admanErra(string $mensagem): void
    {
        Http::fake(['mcp.ad-man.io/*' => Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['isError' => true, 'content' => [['type' => 'text', 'text' => $mensagem]]]])]);
    }

    private function polo(string $nome, string $cust): MlbEmpresa
    {
        return MlbEmpresa::create(['nome' => $nome, 'projeto' => 'POLOS', 'cust_id' => $cust, 'polo' => 'Arapongas', 'fase' => 'M2']);
    }

    private function custos(User $usuario): array
    {
        return array_column($this->adman($usuario)['itens'], 'cust_id');
    }

    // ═══ Quem vê o quê ═══

    public function test_cada_perfil_ve_so_as_contas_que_ve_no_admin(): void
    {
        $minha = $this->empresaPerformance(['name' => 'Loja Minha', 'adman_account_id' => '111001']);
        $this->empresaPerformance(['name' => 'Loja Alheia', 'adman_account_id' => '111002']);
        $this->empresaPerformance(['name' => 'Sem Cust', 'adman_account_id' => null, 'ml_store_id' => null]);
        $this->polo('Polo Um', '555001');

        $this->assertEqualsCanonicalizing(['111001', '111002', '555001'], $this->custos($this->admin()));

        // Analista: só a carteira dele, mesmo com core.empresas (Fase 157).
        $analista = $this->comCargo($this->comPermissoes(['core.empresas']), 'analista');
        $this->vincular($minha, $analista, 'consultor');
        $this->assertSame(['111001'], $this->custos($analista));

        // Polos: só quem abre o Faturamento Polos; mlb.projetos não mostra dinheiro.
        $this->assertSame(['555001'], $this->custos($this->comPermissoes(['mlb.faturamento_polos'])));
        $this->assertSame([], $this->custos($this->comPermissoes(['mlb.projetos'])));
    }

    public function test_quem_tem_o_mcp_consulta_conta_sem_cadastro_no_admin(): void
    {
        // Pedido de 03/12/2026: a loja só existe na Adman (caso UtiBom).
        $consultor = User::factory()->create(['role' => 'consultor', 'active' => true]);
        $this->assertContains('adman', $this->ferramentasVisiveis($consultor));

        $this->admanPorFerramenta([
            'get_accounts'        => ['accounts' => [
                ['custId' => 58622439, 'nickName' => 'UTIBOM', 'alias' => null, 'linked' => true],
                ['custId' => 58622440, 'nickName' => 'UTIBOMBRASIL', 'alias' => null, 'linked' => true],
            ], 'totalPages' => 1],
            'get_account_metrics' => ['metrics' => ['billing' => ['value' => 94951.66, 'diff' => 13.81, 'prev' => 83431.47]]],
        ]);

        // Pelo nome: acha na Adman (o nome exato vence o parecido) e consulta.
        $resposta = $this->adman($consultor, ['dado' => 'conta', 'conta' => 'UtiBom']);
        $this->assertSame('58622439', $resposta['conta']['cust_id']);
        $this->assertSame('UTIBOM', $resposta['conta']['conta']);
        $this->assertEquals(94951.66, $resposta['dados']['metrics']['billing']['value']);
        Http::assertSent(fn (RequisicaoHttp $r) => $r['params']['name'] === 'get_account_metrics'
            && ((array) $r['params']['arguments'])['custId'] === '58622439');

        // Pelo Cust ID também, e a busca na Adman marca quem pode consultar.
        $this->assertSame('58622440', $this->adman($consultor, ['dado' => 'conta', 'conta' => '58622440'])['conta']['cust_id']);
        $this->assertSame([true, true], array_column($this->adman($consultor, ['dado' => 'contas_adman', 'busca' => 'utibom'])['dados']['accounts'], 'pode_consultar'));

        // O banco não tem dado diário de conta sem cadastro.
        $this->assertStringContainsString('ao vivo', $this->erroDaFerramenta($consultor, 'adman', ['dado' => 'guardado', 'conta' => '58622439']));
    }

    public function test_conta_cadastrada_fora_do_recorte_nao_chega_na_adman(): void
    {
        $this->empresaPerformance(['name' => 'Loja Alheia', 'adman_account_id' => '111002']);
        $this->polo('Polo Arquivado', '555009')->update(['arquivado_em' => now()]);
        $analista = $this->comCargo($this->comPermissoes(['core.empresas']), 'analista');
        $this->admanPorFerramenta(['get_accounts' => ['accounts' => [['custId' => 111002, 'nickName' => 'LOJA_ALHEIA', 'alias' => 'Loja Alheia', 'linked' => true]], 'totalPages' => 1]]);

        foreach (['111002', '555009', 'Alheia'] as $conta) {
            $this->assertStringContainsString('fora do seu recorte', $this->erroDaFerramenta($analista, 'adman', ['dado' => 'conta', 'conta' => $conta]));
        }
        $this->assertSame([false], array_column($this->adman($analista, ['dado' => 'contas_adman'])['dados']['accounts'], 'pode_consultar'));
        Http::assertNotSent(fn (RequisicaoHttp $r) => $r['params']['name'] !== 'get_accounts');

        foreach (LeitorAdman::SO_ADMIN as $dado) {
            $this->assertStringContainsString('só de admin', $this->erroDaFerramenta($analista, 'adman', ['dado' => $dado]));
        }
        Http::assertNotSent(fn (RequisicaoHttp $r) => $r['params']['name'] !== 'get_accounts');
    }

    // ═══ Banco do Admin ═══

    public function test_guardado_soma_o_que_o_sync_gravou(): void
    {
        $a = $this->empresaPerformance(['name' => 'Loja A', 'adman_account_id' => '111001']);
        $b = $this->empresaPerformance(['name' => 'Loja B', 'adman_account_id' => '111002']);
        foreach ([[$a, '2026-10-01', 1000, 100], [$a, '2026-10-02', 500, 50], [$a, '2026-10-03', 9999, 1], [$b, '2026-10-01', 3000, 300]] as [$e, $dia, $fat, $ads]) {
            AdmanMetric::create(['company_id' => $e->id, 'reference_date' => $dia, 'revenue' => $fat, 'ad_spend' => $ads, 'sold_quantity' => 2, 'synced_at' => now()]);
        }
        AdmanCampaignMetric::create(['company_id' => $a->id, 'reference_date' => '2026-10-01', 'campaign_id' => 'c1', 'campaign_name' => 'Curva A', 'investment' => 100, 'revenue' => 400]);

        $uma = $this->adman($this->admin(), ['dado' => 'guardado', 'conta' => 'loja a', 'de' => '2026-10-01', 'ate' => '2026-10-02']);
        $this->assertEquals(1500, $uma['total']['faturamento']);
        $this->assertEquals(10, $uma['total']['tacos_pct']);
        $this->assertNull($uma['total']['custo_produto'], 'custo nunca gravado não é zero');
        $this->assertSame(4, $uma['total']['unidades']);
        $this->assertSame(['2026-10-01', '2026-10-02'], array_column($uma['por_dia'], 'dia'));
        $this->assertEquals(4, $uma['campanhas'][0]['roas']);

        $todas = $this->adman($this->admin(), ['dado' => 'guardado', 'de' => '2026-10-01', 'ate' => '2026-10-02']);
        $this->assertSame(['Loja B', 'Loja A'], array_column($todas['por_conta'], 'conta'));
        $this->assertEquals(4500, $todas['total']['faturamento']);

        // Um dia sem unidades: a soma seria errada, então vem vazia.
        AdmanMetric::where('company_id', $a->id)->where('revenue', 500)->update(['sold_quantity' => null]);
        $uma = $this->adman($this->admin(), ['dado' => 'guardado', 'conta' => '111001', 'de' => '2026-10-01', 'ate' => '2026-10-02']);
        $this->assertNull($uma['total']['unidades']);
        $this->assertSame([2, null], array_column($uma['por_dia'], 'unidades'));

        $this->polo('Polo Um', '555001');
        $this->assertStringContainsString('ao vivo', $this->erroDaFerramenta($this->admin(), 'adman', ['dado' => 'guardado', 'conta' => '555001']));
    }

    // ═══ Adman ao vivo ═══

    public function test_ao_vivo_consulta_com_a_chave_da_conta_e_guarda_em_cache(): void
    {
        $this->empresaPerformance(['name' => 'Loja A', 'adman_account_id' => '111001']);
        $this->polo('Polo Um', '555001');
        $admin = $this->admin();
        $this->admanResponde(['productAds' => [['listingId' => 'MLB1', 'thumbnail' => 'x.jpg', 'clicks' => ['value' => 0, 'diff' => 0, 'prev' => 0], 'cpc' => ['value' => 0.5, 'diff' => 10, 'prev' => 0.4]]], 'totalPages' => 3]);

        $args = ['dado' => 'anuncios', 'conta' => 'Loja A', 'de' => '2026-10-01', 'ate' => '2026-10-07', 'pagina' => 2];
        $resposta = $this->adman($admin, $args);
        $this->assertEquals(['listingId' => 'MLB1', 'clicks' => 0, 'cpc' => ['value' => 0.5, 'diff' => 10, 'prev' => 0.4]], $resposta['dados']['productAds'][0]);
        $this->adman($admin, $args);
        Http::assertSentCount(1);
        Http::assertSent(fn (RequisicaoHttp $r) => $r->hasHeader('integrator-api-key', 'chave-principal')
            && $r['params']['name'] === 'get_product_ads_metrics'
            && (array) $r['params']['arguments'] === ['marketplace' => 'meli', 'custId' => '111001', 'dateFrom' => '2026-10-01', 'dateTo' => '2026-10-07', 'page' => 2, 'itemsPerPage' => 20]);

        $this->adman($admin, ['dado' => 'conta', 'conta' => 'Polo Um']);
        Http::assertSent(fn (RequisicaoHttp $r) => $r->hasHeader('integrator-api-key', 'chave-polos')
            && ((array) $r['params']['arguments'])['custId'] === '555001');
    }

    public function test_so_consulta_ferramenta_de_leitura_da_adman(): void
    {
        foreach (LeitorAdman::CONSULTAS as $dado => [$ferramenta]) {
            $this->assertStringStartsWith('get_', $ferramenta, $dado);
            $this->assertArrayHasKey($dado, LeitorAdman::DADOS);
        }
    }

    public function test_parametro_obrigatorio_e_periodo_sao_conferidos_antes(): void
    {
        $this->empresaPerformance(['name' => 'Loja A', 'adman_account_id' => '111001']);
        $admin = $this->admin();

        $erro = fn (array $a) => $this->erroDaFerramenta($admin, 'adman', $a + ['conta' => 'Loja A']);
        $this->assertStringContainsString('"campanha"', $erro(['dado' => 'campanha']));
        $this->assertStringContainsString('"anuncios"', $erro(['dado' => 'estoque']));
        $this->assertStringContainsString('90 dias', $erro(['dado' => 'historico_campanha', 'campanha' => 'c1', 'de' => '2026-01-01', 'ate' => '2026-06-01']));
        $this->assertStringContainsString('Data inválida', $erro(['dado' => 'conta', 'de' => '2026-02-31']));
        Http::assertNothingSent();
    }

    public function test_erros_da_adman_viram_mensagem_legivel(): void
    {
        $this->empresaPerformance(['name' => 'Loja A', 'adman_account_id' => '111001']);
        $admin = $this->admin();

        $this->admanErra('Request to adman-api failed with status 429: Too Many Requests');
        $this->assertStringContainsString('limite de consultas', $this->erroDaFerramenta($admin, 'adman', ['dado' => 'conta', 'conta' => 'Loja A']));

        // Texto novo da Adman (12/2026), na busca por nome de quem não é admin.
        $this->admanErra('AdMan API rate limit reached (10 requests per minute per API key): the API answered 429 for this request.');
        $this->assertStringContainsString('limite de consultas', $this->erroDaFerramenta($this->comPermissoes([]), 'adman', ['dado' => 'conta', 'conta' => 'UtiBom']));
    }

    public function test_conta_que_a_adman_nao_enxerga(): void
    {
        $this->admanErra('Request failed with status 500: Customer not found');
        // Admin consulta pelo Cust ID conta que não está no Admin.
        $this->assertStringContainsString('não enxerga a conta 999888', $this->erroDaFerramenta($this->admin(), 'adman', ['dado' => 'conta', 'conta' => '999888']));
    }

    public function test_contas_da_adman_dizem_quais_estao_no_admin(): void
    {
        $this->empresaPerformance(['name' => 'Loja A', 'adman_account_id' => '111001']);
        $this->admanResponde(['accounts' => [
            ['custId' => 111001, 'nickName' => 'LOJA_A', 'email' => 'a@x.com', 'linked' => true],
            ['custId' => 777, 'nickName' => 'FORA', 'email' => 'b@x.com', 'linked' => true],
        ], 'totalPages' => 1]);

        $contas = $this->adman($this->admin(), ['dado' => 'contas_adman']);

        $this->assertSame(['Loja A', null], array_column($contas['dados']['accounts'], 'cadastro'));
        $this->assertStringNotContainsString('@x.com', json_encode($contas));
    }
}
