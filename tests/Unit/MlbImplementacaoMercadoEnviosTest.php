<?php

namespace Tests\Unit;

use App\Models\MlbImplementacao;
use Tests\TestCase;

/**
 * Testes da regra do Mercado Envios sobre as MEDIDAS DA EMBALAGEM da Planilha
 * de Produtos (Onboarding /implementacao).
 *
 * MlbImplementacao::planilhaExcedeMercadoEnvios() decide se algum produto
 * ultrapassa os limites logísticos do Mercado Envios:
 *   - maior lado > 200 cm
 *   - soma dos DOIS MAIORES lados > 300 cm (era a soma dos três até o TKT-0053)
 *   - peso > 50 kg
 *   - 2 ou mais volumes no mesmo produto (TKT-0053)
 * Quando excede, o controller marca o me1 da empresa como "Precisa de ME1".
 *
 * @group onboarding
 */
class MlbImplementacaoMercadoEnviosTest extends TestCase
{
    // Sem RefreshDatabase — planilhaExcedeMercadoEnvios() é estática, só memória.

    /** Monta um produto com as medidas da embalagem informadas. */
    private function produto(array $emb): array
    {
        return array_merge(
            ['altura_emb' => '', 'largura_emb' => '', 'prof_emb' => '', 'peso_emb_kg' => ''],
            $emb
        );
    }

    public function test_planilha_vazia_nao_excede(): void
    {
        $this->assertFalse(MlbImplementacao::planilhaExcedeMercadoEnvios([]));
    }

    public function test_dentro_dos_limites_nao_excede(): void
    {
        // maior lado 100, soma 250, peso 40 — tudo dentro do limite
        $produtos = [$this->produto([
            'altura_emb' => '100', 'largura_emb' => '100', 'prof_emb' => '50', 'peso_emb_kg' => '40',
        ])];
        $this->assertFalse(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_nos_limites_exatos_nao_excede(): void
    {
        // Limites são "não pode passar" — igual ao limite NÃO excede.
        // maior lado 200, soma 300 (200+50+50), peso 50
        $produtos = [$this->produto([
            'altura_emb' => '200', 'largura_emb' => '50', 'prof_emb' => '50', 'peso_emb_kg' => '50',
        ])];
        $this->assertFalse(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_maior_lado_acima_de_200_excede(): void
    {
        $produtos = [$this->produto([
            'altura_emb' => '201', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '5',
        ])];
        $this->assertTrue(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_soma_dos_dois_maiores_lados_acima_de_300_excede(): void
    {
        // Nenhum lado passa de 200, mas os dois maiores somam 160+150 = 310 > 300
        $produtos = [$this->produto([
            'altura_emb' => '50', 'largura_emb' => '160', 'prof_emb' => '150', 'peso_emb_kg' => '5',
        ])];
        $this->assertTrue(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_o_terceiro_lado_nao_entra_na_soma(): void
    {
        // 150+150 = 300 (no limite); o terceiro lado (50) não conta mais (TKT-0053).
        $produtos = [$this->produto([
            'altura_emb' => '150', 'largura_emb' => '150', 'prof_emb' => '50', 'peso_emb_kg' => '5',
        ])];
        $this->assertFalse(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_dois_volumes_vao_por_me1_mesmo_cabendo(): void
    {
        $produto = $this->produto(['altura_emb' => '40', 'largura_emb' => '40', 'prof_emb' => '40', 'peso_emb_kg' => '5'])
            + ['sku' => 'CAD-1', 'produto' => 'CADEIRA UM', 'volumes_extras' => [['altura' => '30', 'largura' => '30', 'prof' => '30', 'peso' => '3']]];

        $this->assertTrue(MlbImplementacao::planilhaExcedeMercadoEnvios([$produto]));
        $this->assertSame(
            [['chave' => 'sku:CAD-1', 'nome' => 'CADEIRA UM', 'motivo' => '2 volumes']],
            MlbImplementacao::produtosParaMe1([$produto]),
        );
    }

    public function test_volume_extra_vazio_nao_conta(): void
    {
        $produto = $this->produto(['altura_emb' => '40', 'largura_emb' => '40', 'prof_emb' => '40', 'peso_emb_kg' => '5'])
            + ['volumes_extras' => [['altura' => '', 'largura' => '', 'prof' => '', 'peso' => '']]];

        $this->assertFalse(MlbImplementacao::planilhaExcedeMercadoEnvios([$produto]));
    }

    public function test_motivo_diz_o_limite_que_passou(): void
    {
        $produto = $this->produto(['altura_emb' => '210', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '5'])
            + ['produto' => 'SOFÁ'];

        $this->assertSame('lado acima de 200 cm', MlbImplementacao::produtosParaMe1([$produto])[0]['motivo']);
        $this->assertSame('nome:sofá', MlbImplementacao::produtosParaMe1([$produto])[0]['chave']);
    }

    public function test_peso_acima_de_50_excede(): void
    {
        $produtos = [$this->produto([
            'altura_emb' => '10', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '50.5',
        ])];
        $this->assertTrue(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_aceita_virgula_como_separador_decimal(): void
    {
        // 50,5 kg (vírgula) deve ser lido como 50.5 → excede
        $produtos = [$this->produto([
            'altura_emb' => '10', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '50,5',
        ])];
        $this->assertTrue(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_campos_vazios_nao_excedem(): void
    {
        // Produto sem medidas de embalagem preenchidas não deve disparar a regra.
        $produtos = [$this->produto([])];
        $this->assertFalse(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_basta_um_produto_excedente(): void
    {
        // Primeiro dentro do limite, segundo estoura o peso → excede.
        $produtos = [
            $this->produto(['altura_emb' => '10', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '5']),
            $this->produto(['altura_emb' => '10', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '80']),
        ];
        $this->assertTrue(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }

    public function test_ignora_entradas_nao_array(): void
    {
        // Robustez: entradas malformadas não devem quebrar a avaliação.
        $produtos = [
            null,
            'lixo',
            $this->produto(['altura_emb' => '250', 'largura_emb' => '10', 'prof_emb' => '10', 'peso_emb_kg' => '5']),
        ];
        $this->assertTrue(MlbImplementacao::planilhaExcedeMercadoEnvios($produtos));
    }
}
