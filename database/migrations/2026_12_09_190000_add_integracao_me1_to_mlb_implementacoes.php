<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coluna "Integração anúncios ME1" do Painel Polos (TKT-0053).
 *
 * Diz se os anúncios do seller precisam de configuração de envio por ME1: algum produto
 * da Planilha de Produtos tem 2+ volumes ou embalagem fora dos limites do Mercado Envios.
 * Valores: Não é necessário (padrão) / Aguardando Ativação / Configurar / Configurado.
 *
 *  - origem: 'auto' (a regra da Planilha marcou "Configurar") ou 'manual' (a equipe editou);
 *  - motivo: o que a regra encontrou, ex. "2 volumes em CADEIRA UM";
 *  - produtos: os produtos que estavam na regra no último salvamento — só um produto que
 *    ENTRA na regra volta a coluna para "Configurar" (inclusive se estava "Configurado").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mlb_implementacoes', function (Blueprint $table) {
            $table->string('integracao_me1', 60)->nullable()->default('Não é necessário')->after('me1_manual');
            $table->string('integracao_me1_origem', 10)->nullable()->after('integracao_me1');
            $table->string('integracao_me1_motivo', 255)->nullable()->after('integracao_me1_origem');
            $table->json('integracao_me1_produtos')->nullable()->after('integracao_me1_motivo');
        });
    }

    public function down(): void
    {
        Schema::table('mlb_implementacoes', function (Blueprint $table) {
            $table->dropColumn(['integracao_me1', 'integracao_me1_origem', 'integracao_me1_motivo', 'integracao_me1_produtos']);
        });
    }
};
