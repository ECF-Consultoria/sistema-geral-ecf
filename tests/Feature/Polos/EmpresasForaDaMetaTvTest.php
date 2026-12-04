<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\MlToken;
use App\Models\PoloAdsBonificacao;
use App\Models\PoloAnunciosAtivos;
use App\Models\PolosPendenciaConta;
use App\Models\PolosPendenciaContaEvento;
use App\Models\User;
use App\Services\Polos\ForaDaMetaPolos;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TKT-0044 — lista "Empresas fora da meta" do Modo TV (tela Faturamento).
 *
 * As linhas de entrada têm o formato de PolosController::linhasDaVisaoCompleta (o Faturamento
 * Polos); aqui se confere o que a lista acrescenta: quem entra, a ordem, os motivos e a linha do
 * Analista de Conta.
 *
 * @group polos
 */
class EmpresasForaDaMetaTvTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $hoje;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hoje = CarbonImmutable::parse('2026-12-04 10:00', 'America/Sao_Paulo');
        $this->travel(0)->seconds();
        CarbonImmutable::setTestNow($this->hoje);
        \Illuminate\Support\Carbon::setTestNow($this->hoje);
    }

    private function empresa(string $nome, string $cust, array $attrs = []): MlbEmpresa
    {
        return MlbEmpresa::create(array_merge([
            'nome' => $nome, 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M3',
            'cust_id' => $cust, 'polo' => 'Arapongas', 'estagio' => 'Estágio 3',
        ], $attrs));
    }

    private function linha(MlbEmpresa $e, string $status, float $fat, float $meta = 4000, array $extra = []): array
    {
        return array_merge([
            'cust_id' => $e->cust_id, 'mlb_empresa_id' => $e->id, 'nome' => $e->nome, 'fase' => $e->fase,
            'faturamento' => $fat, 'meta' => $meta, 'pct' => $meta > 0 ? round($fat / $meta * 100, 1) : 0,
            'status' => $status, 'problema' => false, 'problema_nota' => null, 'polo' => 'Arapongas',
            'responsavel' => 'Elvis Souza', 'ads_campanha' => 'ativa',
        ], $extra);
    }

    private function bonus(string $cust, float $saldo, string $programa = 'manual-credits'): void
    {
        PoloAdsBonificacao::create([
            'cust_id' => $cust, 'saldo' => $saldo, 'vence_em' => '2026-12-20', 'verificado_em' => now(),
            'itens' => [['nivel' => 'account', 'programa' => $programa, 'valor' => 3000, 'saldo' => $saldo, 'vence_em' => '2026-12-20']],
        ]);
    }

    public function test_entra_so_em_progresso_e_nao_na_ordem_da_meta(): void
    {
        $a = $this->empresa('Perto', '1');
        $b = $this->empresa('Longe', '2');
        $c = $this->empresa('Bateu', '3');
        $d = $this->empresa('Zerada', '4');
        $p = $this->empresa('Problema', '5');

        $r = (new ForaDaMetaPolos())->montar([
            $this->linha($b, 'Em progresso', 1000),
            $this->linha($c, 'Sim', 5000),
            $this->linha($d, 'Não', 0),
            $this->linha($a, 'Em progresso', 3500),
            $this->linha($p, 'Problema', 100),
        ], true, $this->hoje);

        $this->assertSame(['Perto', 'Longe', 'Zerada'], array_column($r['empresas'], 'nome'));
        $this->assertSame(['total' => 3, 'em_progresso' => 2, 'nao' => 1, 'com_acao' => 0], $r['resumo']);
        $this->assertSame(500.0, $r['empresas'][0]['falta']);
        $this->assertSame('Elvis', $r['empresas'][0]['responsavel']);
    }

    public function test_motivos_seguem_as_regras_do_ticket(): void
    {
        $semVenda = $this->empresa('Sem venda', '10');
        $parado   = $this->empresa('Bonus parado', '11');
        $decola   = $this->empresa('So Decola', '12');
        $nota     = $this->empresa('Com nota', '13');
        $poucos   = $this->empresa('Poucos', '14');

        $this->bonus('11', 1881.4);
        $this->bonus('12', 250, 'seller-startup-program');
        $this->bonus('13', 500);
        $this->bonus('14', 999);
        MlbImplementacao::create(['empresa_id' => $nota->id, 'token' => 'x1', 'dados' => []]);
        MlbImplementacao::create(['empresa_id' => $poucos->id, 'token' => 'x2', 'dados' => ['ml_oauth' => ['autorizado_em' => now()->toISOString(), 'cust_id' => '14']]]);
        PoloAnunciosAtivos::create(['mlb_empresa_id' => $poucos->id, 'ativos' => 7, 'verificado_em' => now()]);

        $r = collect((new ForaDaMetaPolos())->montar([
            $this->linha($semVenda, 'Não', 0, 4000, ['ads_campanha' => 'desligada']),
            $this->linha($parado, 'Em progresso', 100, 4000, ['ads_campanha' => 'sem_campanha']),
            $this->linha($decola, 'Em progresso', 200),
            $this->linha($nota, 'Em progresso', 300, 4000, ['problema' => true, 'problema_nota' => 'Perdeu a Central de Promoções, reputação baixa e risco de CHURN; cadastro incompleto']),
            $this->linha($poucos, 'Em progresso', 400),
        ], true, $this->hoje)['empresas'])->keyBy('nome')->map(fn ($e) => array_column($e['motivos'], 'texto'));

        $this->assertSame(['Sem vendas no mês', 'Sem bônus de publicidade', 'Ads desligado'], $r['Sem venda']);
        $this->assertSame(['R$ 1.881 de bônus parado (vence 20/12)', 'Sem campanha de Ads'], $r['Bonus parado']);
        $this->assertSame(['Sem bônus de publicidade'], $r['So Decola'], 'Decola (seller-startup-program) não conta como bônus');
        $this->assertSame(['Conta não autorizada no sistema', 'Sem central de promoções', 'Reputação baixa', 'Risco de churn', 'Cadastro de produtos incompleto'], $r['Com nota']);
        $this->assertSame(['Poucos produtos (7 ativos)'], $r['Poucos'], 'conta autorizada e saldo < R$ 1.000 não viram motivo');
    }

    public function test_mes_fechado_nao_mostra_bonus_nem_ads(): void
    {
        $e = $this->empresa('Fechado', '20');

        $r = (new ForaDaMetaPolos())->montar([$this->linha($e, 'Em progresso', 100, 4000, ['ads_campanha' => 'desligada'])], false, $this->hoje);

        $this->assertSame([], $r['empresas'][0]['motivos']);
    }

    public function test_linha_do_analista_de_conta(): void
    {
        $pedinte  = User::factory()->create(['name' => 'Jhonatan Ads']);
        $analista = User::factory()->create(['name' => 'Bruno Conta']);
        $comAcao  = $this->empresa('Com acao', '30');
        $semReg   = $this->empresa('Sem registro', '31');
        $nada     = $this->empresa('Sem pendencia', '32');

        $p1 = PolosPendenciaConta::create(['mlb_empresa_id' => $comAcao->id, 'tipo' => 'publicacao', 'descricao' => 'x', 'prioridade' => 'media', 'status' => 'em_andamento', 'solicitante_id' => $pedinte->id]);
        PolosPendenciaContaEvento::create(['pendencia_id' => $p1->id, 'user_id' => $pedinte->id, 'tipo' => 'comentario', 'texto' => 'cobrando']);
        $ev = PolosPendenciaContaEvento::create(['pendencia_id' => $p1->id, 'user_id' => $analista->id, 'tipo' => 'comentario', 'texto' => "Reanunciou e   colocou\nna Central"]);
        $ev->forceFill(['created_at' => '2026-11-23 15:00:00'])->save();

        $p2 = PolosPendenciaConta::create(['mlb_empresa_id' => $semReg->id, 'tipo' => 'ajuste', 'descricao' => 'y', 'prioridade' => 'alta', 'status' => 'aberta', 'solicitante_id' => $pedinte->id]);
        $p2->forceFill(['created_at' => '2026-11-29 09:00:00'])->save();

        $r = collect((new ForaDaMetaPolos())->montar([
            $this->linha($comAcao, 'Em progresso', 100),
            $this->linha($semReg, 'Em progresso', 90),
            $this->linha($nada, 'Em progresso', 80),
        ], true, $this->hoje)['empresas'])->keyBy('nome');

        $this->assertSame(['tipo' => 'ok', 'autor' => 'Bruno', 'em' => '23/11', 'texto' => 'Reanunciou e colocou na Central'], $r['Com acao']['analista']);
        $this->assertSame(['tipo' => 'pendente', 'autor' => 'Analista de Conta', 'dias' => 5], $r['Sem registro']['analista']);
        $this->assertNull($r['Sem pendencia']['analista']);
    }

    public function test_endpoint_e_so_para_admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'consultor']))
            ->getJson('/mlb/polos-painel/fora-da-meta')
            ->assertForbidden();
    }

    public function test_comando_grava_anuncios_ativos_so_da_conta_que_confere(): void
    {
        $ok    = $this->empresa('Conectada', '40', ['fase' => 'M2']);
        $outra = $this->empresa('Outra conta', '41', ['fase' => 'M2']);
        foreach ([[$ok, '40'], [$outra, '999']] as [$e, $conta]) {
            MlToken::create([
                'mlb_empresa_id' => $e->id, 'ml_user_id' => $conta, 'access_token' => "APP_USR-{$conta}",
                'refresh_token' => "TG-{$conta}", 'expires_at' => now()->addHours(5), 'status' => 'active',
            ]);
        }
        Http::fake(['api.mercadolibre.com/users/40/items/search*' => Http::response(['paging' => ['total' => 6]])]);

        $this->artisan('polos:anuncios-ativos --apply')->assertSuccessful();

        $this->assertSame(6, PoloAnunciosAtivos::where('mlb_empresa_id', $ok->id)->value('ativos'));
        $this->assertFalse(PoloAnunciosAtivos::where('mlb_empresa_id', $outra->id)->exists());
        Http::assertSent(fn ($req) => str_contains($req->url(), 'status=active'));
    }
}
