<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Mcp\ChamaMcp;
use Tests\TestCase;

/**
 * TKT-0047 — o "+ Novo Onboarding" foi para o topo do Painel Polos quando a aba Onboarding
 * saiu do menu. O botão segue a MESMA régua de quem cria pela tela de Onboarding
 * (AcessoImplementacaoPolos): quem abre o painel sem poder criar não vê o botão, e criar
 * pelo painel volta para o painel com a empresa nova.
 *
 * @group polos
 */
class NovoOnboardingNoPainelTest extends TestCase
{
    use ChamaMcp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function podeCriar(User $usuario): bool
    {
        $resposta = $this->actingAs($usuario)->get(route('mlb.polos-painel'));
        $resposta->assertOk();

        return $resposta->viewData('page')['props']['podeCriarOnboarding'];
    }

    public function test_quem_cria_onboarding_ve_o_botao_no_painel(): void
    {
        $this->assertTrue($this->podeCriar(User::factory()->create(['role' => 'admin'])));
        $this->assertTrue($this->podeCriar($this->comPermissoes(['mlb.projetos', 'mlb.implementacao'])));
    }

    public function test_quem_so_abre_o_painel_nao_ve_o_botao(): void
    {
        $this->assertFalse($this->podeCriar($this->comPermissoes(['mlb.projetos'])));
    }

    public function test_criar_pelo_painel_volta_para_o_painel_com_a_empresa_nova(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('mlb.polos-painel'))
            ->post(route('mlb.implementacao.criar'), ['nome' => 'Loja Exemplo Painel'])
            ->assertRedirect(route('mlb.polos-painel'));

        $empresa = MlbEmpresa::where('nome', 'Loja Exemplo Painel')->first();
        $this->assertNotNull($empresa);
        $this->assertNotNull($empresa->implementacao);
    }
}
