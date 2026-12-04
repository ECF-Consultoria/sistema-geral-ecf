<?php

namespace Tests\Feature\Mlb;

use App\Models\MlbEmpresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * TKT-0043: empresa em Churn/Encerrado sai da fila do time de Publicação.
 *
 * Fase Encerrado/Churn/Desistência ou estágio Churn = fora do time. "Protocolo Churn" é
 * retenção em curso e continua. Nada é apagado: em Publicação > Empresas elas vêm marcadas
 * (`fora_do_time`) e a tela as esconde por padrão.
 */
class EmpresaForaDoTimePublicacaoTest extends TestCase
{
    use RefreshDatabase;

    private function empresa(string $nome, ?string $fase, ?string $estagio = 'Estágio 1', array $extra = []): MlbEmpresa
    {
        return MlbEmpresa::create(array_merge([
            'nome'    => $nome,
            'fase'    => $fase,
            'estagio' => $estagio,
            'projeto' => 'POLOS',
        ], $extra));
    }

    public function test_escopo_e_flag_separam_quem_saiu_do_time(): void
    {
        $this->empresa('Ativa M2', 'M2');
        $this->empresa('Protocolo', 'Protocolo Churn');
        $this->empresa('Sem fase', null, null);
        $this->empresa('Encerrada', 'Encerrado');
        $this->empresa('Churn fase', 'Churn');
        $this->empresa('Desistiu', 'Desistência');
        $this->empresa('Churn estagio', 'M3', 'Churn');

        $noTime = MlbEmpresa::noTimeDePublicacao()->orderBy('nome')->pluck('nome')->all();
        $this->assertSame(['Ativa M2', 'Protocolo', 'Sem fase'], $noTime);

        $this->assertTrue(MlbEmpresa::where('nome', 'Churn estagio')->first()->foraDoTime());
        $this->assertFalse(MlbEmpresa::where('nome', 'Protocolo')->first()->foraDoTime());
    }

    public function test_tela_publicacao_nao_oferece_empresa_que_saiu(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->empresa('Ativa M2', 'M2');
        $this->empresa('Encerrada', 'Encerrado');
        $this->empresa('Churn estagio', 'M3', 'Churn');

        $this->actingAs($admin)->get('/mlb/publicacoes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Mlb/Publicacoes')
                ->has('empresas', 1)
                ->where('empresas.0.nome', 'Ativa M2')
            );
    }

    public function test_tela_empresas_marca_quem_saiu_sem_apagar(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->empresa('Ativa M2', 'M2');
        $this->empresa('Encerrada', 'Encerrado');

        $this->actingAs($admin)->get('/mlb/empresas')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Mlb/Empresas')
                ->has('empresas', 2)
                ->where('empresas', fn ($lista) => collect($lista)->pluck('fora_do_time', 'nome')->all()
                    === ['Ativa M2' => false, 'Encerrada' => true])
            );
    }

    /** O Dashboard usa DATE_FORMAT (só MariaDB): a distribuição por estágio é conferida pela query. */
    public function test_filtro_vale_tambem_na_query_crua_da_distribuicao_por_estagio(): void
    {
        $this->empresa('Ativa M2', 'M2', 'Estágio 2');
        $this->empresa('Churn estagio', 'M3', 'Churn');
        $this->empresa('Encerrada', 'Encerrado', 'Estágio 2');
        $this->empresa('Sem fase', null, null);

        $dist = MlbEmpresa::aplicarNoTime(\Illuminate\Support\Facades\DB::table('mlb_empresas'))
            ->selectRaw("COALESCE(estagio, 'Não Listado') as estagio, COUNT(*) as total")
            ->groupByRaw("COALESCE(estagio, 'Não Listado')")
            ->pluck('total', 'estagio')->map(fn ($n) => (int) $n)->sortKeys()->all();

        $this->assertSame(['Estágio 2' => 1, 'Não Listado' => 1], $dist);
    }

    public function test_meu_painel_nao_lista_problema_de_empresa_que_saiu(): void
    {
        $pub = User::factory()->create(['role' => 'admin']);
        $this->empresa('Ativa com problema', 'M2', 'Estágio 1', ['responsavel_id' => $pub->id, 'problema' => true, 'problema_nota' => 'x']);
        $this->empresa('Churn com problema', 'Churn', 'Churn', ['responsavel_id' => $pub->id, 'problema' => true, 'problema_nota' => 'churn']);

        $this->actingAs($pub)->get('/mlb/meu-painel?pub=' . $pub->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('problemas.empresas', fn ($lista) => collect($lista)->pluck('nome')->all() === ['Ativa com problema'])
            );
    }
}
