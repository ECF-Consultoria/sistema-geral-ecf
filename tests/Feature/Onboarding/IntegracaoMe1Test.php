<?php

namespace Tests\Feature\Onboarding;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * TKT-0053 — coluna "Integração anúncios ME1" do Painel Polos.
 *
 * Quando o cliente salva a Planilha de Produtos e um produto ENTRA na regra do ME1 (2+
 * volumes ou embalagem fora dos limites do Mercado Envios), a coluna vira "Configurar",
 * inclusive se a equipe já tinha marcado "Configurado".
 *
 * O que estes testes protegem (e não é óbvio no código):
 *   - salvar de novo os mesmos produtos não desfaz o "Configurado" da equipe;
 *   - produto novo na regra volta para "Configurar" mesmo depois de "Configurado";
 *   - a edição da equipe (célula ou em massa) vira "alterado manualmente", sem travar;
 *   - o estado inicial das fichas antigas só é gravado com --apply.
 *
 * @group onboarding
 */
class IntegracaoMe1Test extends TestCase
{
    use RefreshDatabase;

    private function ficha(array $attrs = []): MlbImplementacao
    {
        $empresa = MlbEmpresa::create([
            'nome' => 'Loja Exemplo ' . Str::random(4), 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M1',
            'polo' => 'Arapongas', 'estagio' => 'Não Listado',
        ]);

        return MlbImplementacao::create(array_merge([
            'empresa_id' => $empresa->id,
            'token'      => Str::random(48),
            'dados'      => MlbImplementacao::dadosPadrao(),
        ], $attrs))->refresh();
    }

    private function salvarProdutos(MlbImplementacao $impl, array $produtos)
    {
        return $this->patch(route('implementacao.salvar', $impl->token), [
            'id' => 'planilha_produtos', 'campo' => 'produtos', 'valor' => $produtos,
        ]);
    }

    private function cabe(string $sku, string $nome): array
    {
        return ['sku' => $sku, 'produto' => $nome, 'altura_emb' => '40', 'largura_emb' => '40', 'prof_emb' => '40', 'peso_emb_kg' => '5'];
    }

    private function doisVolumes(string $sku, string $nome): array
    {
        return $this->cabe($sku, $nome) + ['volumes_extras' => [['altura' => '30', 'largura' => '30', 'prof' => '30', 'peso' => '3']]];
    }

    public function test_ficha_nasce_com_nao_e_necessario(): void
    {
        $this->assertSame('Não é necessário', $this->ficha()->integracao_me1);
    }

    public function test_produto_com_dois_volumes_vira_configurar_com_o_motivo(): void
    {
        $impl = $this->ficha();

        $this->salvarProdutos($impl, [$this->cabe('A1', 'MESA'), $this->doisVolumes('C1', 'CADEIRA UM')])->assertOk();

        $impl->refresh();
        $this->assertSame('Configurar', $impl->integracao_me1);
        $this->assertSame('auto', $impl->integracao_me1_origem);
        $this->assertSame('2 volumes em CADEIRA UM', $impl->integracao_me1_motivo);
        $this->assertSame(['sku:C1'], $impl->integracao_me1_produtos);
        // Mesma regra do ME1 da conta: 2 volumes também é "Precisa de ME1".
        $this->assertSame('Precisa de ME1', $impl->me1);

        $log = Activity::where('log_name', 'implementacao')->where('description', 'like', '%Integração anúncios ME1%')->first();
        $this->assertNotNull($log);
        $this->assertSame('Não é necessário', $log->properties['anterior']);
    }

    public function test_salvar_de_novo_os_mesmos_produtos_nao_desfaz_o_configurado(): void
    {
        $impl = $this->ficha();
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM')])->assertOk();
        $impl->refresh()->update(['integracao_me1' => 'Configurado', 'integracao_me1_origem' => 'manual']);

        // O cliente mexe no estoque do mesmo produto.
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM') + ['estoque' => '9']])->assertOk();

        $this->assertSame('Configurado', $impl->refresh()->integracao_me1);
    }

    public function test_produto_novo_na_regra_volta_para_configurar_mesmo_configurado(): void
    {
        $impl = $this->ficha();
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM')])->assertOk();
        $impl->refresh()->update(['integracao_me1' => 'Configurado', 'integracao_me1_origem' => 'manual']);

        $sofa = array_merge($this->cabe('S1', 'SOFÁ'), ['altura_emb' => '210']);
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM'), $sofa])->assertOk();

        $impl->refresh();
        $this->assertSame('Configurar', $impl->integracao_me1);
        $this->assertSame('auto', $impl->integracao_me1_origem);
        $this->assertSame('lado acima de 200 cm em SOFÁ', $impl->integracao_me1_motivo);
    }

    public function test_produto_que_sai_da_regra_e_volta_conta_como_novo(): void
    {
        $impl = $this->ficha();
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM')])->assertOk();
        $impl->refresh()->update(['integracao_me1' => 'Configurado', 'integracao_me1_origem' => 'manual']);

        // Tirou o 2º volume: sai da regra, a coluna fica como a equipe deixou.
        $this->salvarProdutos($impl, [$this->cabe('C1', 'CADEIRA UM')])->assertOk();
        $this->assertSame('Configurado', $impl->refresh()->integracao_me1);
        $this->assertSame([], $impl->integracao_me1_produtos);

        // Pôs de novo: é produto novo nessa condição.
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM')])->assertOk();
        $this->assertSame('Configurar', $impl->refresh()->integracao_me1);
    }

    public function test_edicao_da_equipe_vira_alterado_manualmente(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $impl  = $this->ficha();
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM')])->assertOk();

        // Célula do painel (bloco Logística da ficha).
        $this->actingAs($admin)
            ->patch(route('mlb.implementacao.bloco.logistica', $impl->id), ['integracao_me1' => 'Configurado'])
            ->assertSessionHasNoErrors();
        $impl->refresh();
        $this->assertSame('Configurado', $impl->integracao_me1);
        $this->assertSame('manual', $impl->integracao_me1_origem);

        // Valor fora da lista é recusado.
        $this->actingAs($admin)
            ->patch(route('mlb.implementacao.bloco.logistica', $impl->id), ['integracao_me1' => 'Qualquer coisa'])
            ->assertSessionHasErrors('integracao_me1');

        // Edição em massa também.
        $outra = $this->ficha(['integracao_me1_origem' => 'auto', 'integracao_me1' => 'Configurar']);
        $this->actingAs($admin)
            ->post(route('mlb.polos-painel.bulk'), ['items' => [['id' => $outra->empresa_id, 'changes' => ['integracao_me1' => 'Aguardando Ativação']]]])
            ->assertOk();
        $outra->refresh();
        $this->assertSame('Aguardando Ativação', $outra->integracao_me1);
        $this->assertSame('manual', $outra->integracao_me1_origem);
    }

    public function test_painel_manda_a_coluna_com_a_origem_e_as_opcoes(): void
    {
        $impl = $this->ficha();
        $this->salvarProdutos($impl, [$this->doisVolumes('C1', 'CADEIRA UM')])->assertOk();

        $this->withoutVite();
        $resposta = $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('mlb.polos-painel'));
        $resposta->assertOk();
        $props = $resposta->viewData('page')['props'];
        $linha = collect($props['empresas'])->firstWhere('id', $impl->empresa_id);

        $this->assertSame('Configurar', $linha['integracao_me1']);
        $this->assertSame('auto', $linha['integracao_me1_origem']);
        $this->assertSame('2 volumes em CADEIRA UM', $linha['integracao_me1_motivo']);
        $this->assertSame(MlbImplementacao::ONB_INTEGRACAO_ME1_OPCOES, $props['opcoes']['integracao_me1']);
    }

    public function test_estado_inicial_das_fichas_antigas_so_com_apply(): void
    {
        $dados = MlbImplementacao::dadosPadrao();
        $dados['itens']['planilha_produtos']['produtos'] = [$this->doisVolumes('C1', 'CADEIRA UM')];
        $antiga = $this->ficha(['dados' => $dados]);
        $semNada = $this->ficha();

        $this->artisan('onboarding:integracao-me1')->expectsOutputToContain('1 ficha(s)')->assertExitCode(0);
        $this->assertSame('Não é necessário', $antiga->refresh()->integracao_me1);

        $this->artisan('onboarding:integracao-me1', ['--apply' => true])->assertExitCode(0);
        $this->assertSame('Configurar', $antiga->refresh()->integracao_me1);
        $this->assertSame('2 volumes em CADEIRA UM', $antiga->integracao_me1_motivo);
        $this->assertSame('Não é necessário', $semNada->refresh()->integracao_me1);

        // Rodar de novo não muda nada (a ficha já tem origem).
        $this->artisan('onboarding:integracao-me1')->expectsOutputToContain('0 ficha(s)')->assertExitCode(0);
    }
}
