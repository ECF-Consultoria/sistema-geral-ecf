<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\User;
use App\Services\Polos\OrigemOnboardingPolos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lente "Onboarding" do Painel Polos (pedido do Maycon, 10/12/2026).
 *
 * O "+ Novo Onboarding" cria a empresa em M0 e o filtro padrão "Só M1–M4" a escondia logo
 * depois de criada. A lente lista as fichas que nasceram desse botão — o que estes testes
 * travam é a ORIGEM: o botão grava, os outros caminhos não, a linha do Painel manda, e as
 * fichas antigas são reconhecidas pelo registro que o botão deixou na Atividade.
 *
 * @group polos
 */
class LenteOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function linhaDoPainel(MlbEmpresa $empresa): array
    {
        $this->withoutVite();
        $resposta = $this->actingAs($this->admin())->get(route('mlb.polos-painel'));
        $resposta->assertOk();

        return collect($resposta->viewData('page')['props']['empresas'])->firstWhere('id', $empresa->id);
    }

    // ─── O botão grava a origem ─────────────────────────────────────────────

    public function test_o_botao_grava_a_origem_na_ficha_da_empresa_nova(): void
    {
        $this->actingAs($this->admin())
            ->from(route('mlb.polos-painel'))
            ->post(route('mlb.implementacao.criar'), ['nome' => 'Loja Exemplo Nova'])
            ->assertRedirect(route('mlb.polos-painel'));

        $empresa = MlbEmpresa::where('nome', 'Loja Exemplo Nova')->sole();
        $this->assertSame('M0', $empresa->fase);
        $this->assertSame(MlbImplementacao::ORIGEM_NOVO_ONBOARDING, $empresa->implementacao->origem);
    }

    public function test_o_botao_grava_a_origem_tambem_ao_vincular_empresa_que_ja_existia(): void
    {
        $empresa = MlbEmpresa::create(['nome' => 'Loja Exemplo Antiga', 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M2', 'estagio' => 'Não Listado']);

        $this->actingAs($this->admin())
            ->from(route('mlb.polos-painel'))
            ->post(route('mlb.implementacao.criar'), ['nome' => 'Loja Exemplo Antiga', 'confirmar' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame(MlbImplementacao::ORIGEM_NOVO_ONBOARDING, $empresa->refresh()->implementacao->origem);
    }

    public function test_ficha_criada_por_outro_caminho_fica_sem_origem(): void
    {
        $empresa = MlbEmpresa::create(['nome' => 'Loja Exemplo Sem Ficha', 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M1', 'estagio' => 'Não Listado']);

        // "Criar ficha" numa linha do Painel (empresa já cadastrada, sem onboarding).
        $this->actingAs($this->admin())->post(route('mlb.implementacao.gerar', $empresa));

        $this->assertNotNull($empresa->refresh()->implementacao);
        $this->assertNull($empresa->implementacao->origem);
    }

    // ─── A linha do Painel ──────────────────────────────────────────────────

    public function test_a_linha_do_painel_manda_a_origem_e_o_dia_da_ficha(): void
    {
        $this->actingAs($this->admin())
            ->from(route('mlb.polos-painel'))
            ->post(route('mlb.implementacao.criar'), ['nome' => 'Loja Exemplo Linha']);

        $empresa = MlbEmpresa::where('nome', 'Loja Exemplo Linha')->sole();
        $linha   = $this->linhaDoPainel($empresa);

        $this->assertSame('novo_onboarding', $linha['onb_origem']);
        $this->assertSame(now()->format('Y-m-d'), $linha['onb_criado_em']);
    }

    // ─── Fichas antigas: reconhecidas pelo registro da Atividade ────────────

    private function fichaEm(string $nome, Carbon $quando, ?string $origem = null): MlbImplementacao
    {
        $empresa = MlbEmpresa::create(['nome' => $nome, 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M0', 'estagio' => 'Não Listado']);
        $ficha   = MlbImplementacao::create(['empresa_id' => $empresa->id, 'token' => Str::random(48), 'dados' => [], 'origem' => $origem]);
        DB::table('mlb_implementacoes')->where('id', $ficha->id)->update(['created_at' => $quando, 'updated_at' => $quando]);

        return $ficha;
    }

    private function registroDoBotao(string $nome, Carbon $quando): void
    {
        DB::table('activity_log')->insert([
            'log_name'    => 'implementacao',
            'description' => 'Implementação MLB criada para "' . $nome . '"',
            'properties'  => json_encode(['empresa' => $nome, 'vinculada' => false]),
            'created_at'  => $quando,
            'updated_at'  => $quando,
        ]);
    }

    public function test_marca_a_ficha_antiga_pelo_registro_do_botao(): void
    {
        $t = Carbon::parse('2026-11-20 10:00:00');
        $doBotao = $this->fichaEm('Loja Exemplo Um', $t);
        $semRegistro = $this->fichaEm('Loja Exemplo Dois', Carbon::parse('2026-11-21 15:00:00'));
        $this->registroDoBotao('Loja Exemplo Um', $t->copy()->addSecond());

        $this->assertSame(1, OrigemOnboardingPolos::marcarHistorico());

        $this->assertSame('novo_onboarding', $doBotao->refresh()->origem);
        $this->assertNull($semRegistro->refresh()->origem);
    }

    public function test_empresa_renomeada_casa_pelo_horario_quando_so_ha_uma_ficha(): void
    {
        $t = Carbon::parse('2026-11-22 09:30:00');
        $ficha = $this->fichaEm('Nome Novo Exemplo', $t);
        $this->registroDoBotao('Nome Antigo Exemplo', $t);

        $this->assertSame(1, OrigemOnboardingPolos::marcarHistorico());
        $this->assertSame('novo_onboarding', $ficha->refresh()->origem);
    }

    public function test_duas_fichas_no_mesmo_instante_sem_nome_que_case_nao_chuta(): void
    {
        $t = Carbon::parse('2026-11-23 14:00:00');
        $a = $this->fichaEm('Loja Exemplo A', $t);
        $b = $this->fichaEm('Loja Exemplo B', $t->copy()->addSecond());
        $this->registroDoBotao('Outro Nome Exemplo', $t);

        $this->assertSame(0, OrigemOnboardingPolos::marcarHistorico());
        $this->assertNull($a->refresh()->origem);
        $this->assertNull($b->refresh()->origem);
    }

    public function test_rodar_de_novo_nao_muda_nada_e_nao_mexe_em_origem_ja_gravada(): void
    {
        $t = Carbon::parse('2026-11-24 11:00:00');
        $ficha = $this->fichaEm('Loja Exemplo Tres', $t);
        $outra = $this->fichaEm('Loja Exemplo Quatro', Carbon::parse('2026-11-25 11:00:00'), 'outra_origem');
        $this->registroDoBotao('Loja Exemplo Tres', $t);
        $this->registroDoBotao('Loja Exemplo Quatro', Carbon::parse('2026-11-25 11:00:00'));

        $this->assertSame(1, OrigemOnboardingPolos::marcarHistorico());
        $this->assertSame(0, OrigemOnboardingPolos::marcarHistorico());
        $this->assertSame('novo_onboarding', $ficha->refresh()->origem);
        $this->assertSame('outra_origem', $outra->refresh()->origem);
    }
}
