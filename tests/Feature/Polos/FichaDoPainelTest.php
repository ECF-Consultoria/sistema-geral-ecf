<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\PoloAnunciosAtivos;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * TKT-0048 — a ficha que abre ao clicar no nome da empresa no Painel Polos ganhou um topo
 * fixo (fase, responsável, polo, X/17, ML, último acesso, anúncios ativos) e a lista das
 * etapas que faltam. O que os testes protegem:
 *   - a lista de etapas fecha com o X/17 (mesma conta de progresso());
 *   - os anúncios ativos vêm da leitura do ML (polos_anuncios_ativos), com a data e se a
 *     leitura ainda é recente; sem leitura, null (a tela mostra "—", não 0);
 *   - o Painel e a tela de Onboarding mandam os dois campos (a ficha é a mesma nas duas).
 *
 * @group polos
 */
class FichaDoPainelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function empresaComFicha(string $nome, array $feitos = []): MlbEmpresa
    {
        $empresa = MlbEmpresa::create([
            'nome' => $nome, 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M1',
            'polo' => 'Arapongas', 'estagio' => 'Não Listado', 'cust_id' => (string) random_int(100000, 999999),
        ]);

        $itens = [];
        foreach ($feitos as $id) {
            $itens[$id] = ['feito' => true];
        }
        MlbImplementacao::create(['empresa_id' => $empresa->id, 'token' => Str::random(32), 'dados' => ['itens' => $itens]]);

        return $empresa->fresh();
    }

    public function test_etapas_pendentes_fecham_com_o_progresso_e_seguem_a_ordem_da_ficha(): void
    {
        $ids     = array_column(MlbImplementacao::CHECKLIST, 'id');
        $titulos = array_column(MlbImplementacao::CHECKLIST, 'titulo', 'id');

        $impl = $this->empresaComFicha('Loja Exemplo Etapas', [$ids[0], $ids[2]])->implementacao;
        $p    = $impl->progresso();

        $pendentes = $impl->etapasPendentes();
        $this->assertCount($p['total'] - $p['feitos'], $pendentes);
        $this->assertNotContains($titulos[$ids[0]], $pendentes);
        $this->assertNotContains($titulos[$ids[2]], $pendentes);
        $this->assertSame($titulos[$ids[1]], $pendentes[0], 'na ordem do checklist');

        $todas = $this->empresaComFicha('Loja Exemplo Completa', $ids)->implementacao;
        $this->assertSame([], $todas->etapasPendentes());
    }

    public function test_painel_manda_etapas_e_anuncios_ativos_do_ml(): void
    {
        $fresca = $this->empresaComFicha('Loja Exemplo Fresca');
        $velha  = $this->empresaComFicha('Loja Exemplo Velha');
        $this->empresaComFicha('Loja Exemplo Sem Leitura');

        PoloAnunciosAtivos::create(['mlb_empresa_id' => $fresca->id, 'ativos' => 42, 'verificado_em' => now()->subHour()]);
        PoloAnunciosAtivos::create([
            'mlb_empresa_id' => $velha->id, 'ativos' => 7,
            'verificado_em'  => now()->subHours(PoloAnunciosAtivos::FRESCOR_HORAS + 5),
        ]);

        $linhas = collect($this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('mlb.polos-painel'))->assertOk()
            ->viewData('page')['props']['empresas'])->keyBy('nome');

        $f = $linhas['Loja Exemplo Fresca'];
        $this->assertSame(42, $f['anuncios_ativos']['ativos']);
        $this->assertTrue($f['anuncios_ativos']['fresco']);
        $this->assertNotNull($f['anuncios_ativos']['lido_em']);
        $this->assertCount($f['progresso']['total'] - $f['progresso']['feitos'], $f['etapas_pendentes']);

        $this->assertSame(7, $linhas['Loja Exemplo Velha']['anuncios_ativos']['ativos']);
        $this->assertFalse($linhas['Loja Exemplo Velha']['anuncios_ativos']['fresco'], 'leitura antiga aparece marcada');

        $this->assertNull($linhas['Loja Exemplo Sem Leitura']['anuncios_ativos'], 'sem leitura é null, não 0');
    }

    public function test_onboarding_manda_os_mesmos_campos_para_a_ficha(): void
    {
        $empresa = $this->empresaComFicha('Loja Exemplo Onboarding');
        PoloAnunciosAtivos::create(['mlb_empresa_id' => $empresa->id, 'ativos' => 3, 'verificado_em' => now()]);

        $linhas = collect($this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('mlb.implementacao.index'))->assertOk()
            ->viewData('page')['props']['empresas'])->keyBy('nome');

        $linha = $linhas['Loja Exemplo Onboarding'];
        $this->assertSame(3, $linha['anuncios_ativos']['ativos']);
        $this->assertIsArray($linha['etapas_pendentes']);
        $this->assertCount($linha['progresso']['total'] - $linha['progresso']['feitos'], $linha['etapas_pendentes']);
    }
}
