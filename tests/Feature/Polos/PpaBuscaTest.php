<?php

namespace Tests\Feature\Polos;

use App\Models\Company;
use App\Models\MlbEmpresa;
use App\Models\Ppa;
use App\Models\PpaTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TKT-0054 — achar o PPA pelo nome da empresa ou pelo Cust ID.
 *
 * Antes a busca da tela varria só a página aberta (20 planos) e não olhava o Cust ID:
 * o plano de uma empresa na página 3 "não existia". Agora ela vai ao banco, nas duas
 * telas (PPA Polos e PPA de carteira), e o Cust ID vale nos dois escopos —
 * `mlb_empresas.cust_id` no Polos e `companies.ml_store_id` na carteira.
 *
 * @group polos
 */
class PpaBuscaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function empresaPolos(string $nome, ?string $cust): MlbEmpresa
    {
        return MlbEmpresa::create([
            'nome' => $nome, 'cust_id' => $cust, 'tipo' => 'POLO', 'projeto' => 'POLOS',
            'fase' => 'M2', 'polo' => 'Arapongas', 'estagio' => 'Não Listado',
        ]);
    }

    private function planoPolos(MlbEmpresa $empresa, User $mentor, string $titulo = 'Plano'): Ppa
    {
        return Ppa::create([
            'escopo' => Ppa::ESCOPO_POLOS, 'mlb_empresa_id' => $empresa->id,
            'mentor_id' => $mentor->id, 'title' => $titulo, 'status' => 'draft',
        ]);
    }

    /** Ids dos planos que a tela recebe para a busca (todas as páginas somadas pelo total). */
    private function busca(string $rota, User $quem, string $termo): array
    {
        $props = $this->actingAs($quem)->get(route($rota, ['busca' => $termo]))
            ->assertOk()->viewData('page')['props'];

        return [
            'ids'   => collect($props['ppas']['data'])->pluck('id')->all(),
            'total' => $props['ppas']['total'],
            'busca' => $props['filtros']['busca'],
        ];
    }

    public function test_polos_acha_pelo_nome_e_pelo_cust_id_em_qualquer_pagina(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        // 25 planos de outras empresas: o procurado cairia na página 2 sem a busca no banco.
        for ($i = 1; $i <= 25; $i++) {
            $this->planoPolos($this->empresaPolos("Loja Outra {$i}", (string) (9000000000 + $i)), $admin);
        }
        $alvo  = $this->empresaPolos('Móveis Exemplo Sul', '3712129094');
        $plano = $this->planoPolos($alvo, $admin, 'Plano de dezembro');

        foreach (['exemplo sul', '3712129094', 'Cust 3712129094', '12129'] as $termo) {
            $r = $this->busca('mlb.polos-ppa.index', $admin, $termo);
            $this->assertSame([$plano->id], $r['ids'], "busca por '{$termo}'");
            $this->assertSame(1, $r['total']);
        }

        // Sem busca a lista segue paginada como antes.
        $todas = $this->actingAs($admin)->get(route('mlb.polos-ppa.index'))->viewData('page')['props'];
        $this->assertSame(26, $todas['ppas']['total']);
        $this->assertNull($todas['filtros']['busca']);
    }

    public function test_tambem_acha_pelo_titulo_da_tarefa_e_por_quem_fez_o_plano(): void
    {
        $admin  = User::factory()->create(['role' => 'admin', 'name' => 'Analista Exemplo']);
        $outro  = User::factory()->create(['role' => 'admin', 'name' => 'Outra Pessoa']);
        $comTarefa = $this->planoPolos($this->empresaPolos('Loja A', '1111111111'), $outro);
        PpaTask::create(['ppa_id' => $comTarefa->id, 'title' => 'Ajustar frete grátis', 'status' => 'todo', 'order' => 1]);
        $doAnalista = $this->planoPolos($this->empresaPolos('Loja B', '2222222222'), $admin);

        $this->assertSame([$comTarefa->id], $this->busca('mlb.polos-ppa.index', $admin, 'frete grátis')['ids']);
        $this->assertSame([$doAnalista->id], $this->busca('mlb.polos-ppa.index', $admin, 'Analista Exemplo')['ids']);
    }

    public function test_numero_curto_nao_vira_busca_por_cust(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->planoPolos($this->empresaPolos('Loja C', '3712129094'), $admin);

        // "12" casaria com quase todo Cust ID; só 4 dígitos ou mais buscam no Cust.
        $this->assertSame(0, $this->busca('mlb.polos-ppa.index', $admin, '12')['total']);
    }

    public function test_carteira_acha_pelo_nome_e_pelo_seller_id(): void
    {
        $admin   = User::factory()->create(['role' => 'admin']);
        $empresa = Company::factory()->create(['name' => 'Casa Exemplo Ltda', 'ml_store_id' => '555123987']);
        $plano   = Ppa::create([
            'escopo' => Ppa::ESCOPO_GERAL, 'company_id' => $empresa->id,
            'mentor_id' => $admin->id, 'title' => 'Plano', 'status' => 'draft',
        ]);
        Ppa::create([
            'escopo' => Ppa::ESCOPO_GERAL, 'company_id' => Company::factory()->create(['name' => 'Outra Loja', 'ml_store_id' => '777'])->id,
            'mentor_id' => $admin->id, 'title' => 'Plano', 'status' => 'draft',
        ]);

        $this->assertSame([$plano->id], $this->busca('ppa.index', $admin, 'casa exemplo')['ids']);
        $this->assertSame([$plano->id], $this->busca('ppa.index', $admin, '555123987')['ids']);
    }
}
