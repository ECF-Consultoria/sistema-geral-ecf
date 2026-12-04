<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quantos anúncios ATIVOS cada empresa dos polos tem no Mercado Livre (TKT-0044): alimenta o
 * motivo "Seller com poucos produtos" da lista "Empresas fora da meta" do Modo TV.
 *
 * Decisões de schema (mesmo desenho de `polos_decola_status`, TKT-0013):
 *  - **Tabela nova**, sem tocar tabela viva. Chave `mlb_empresa_id`: a leitura usa o token OAuth
 *    da empresa (`ml_tokens.mlb_empresa_id`).
 *  - **Linha só existe se o ML respondeu.** Conta não conectada ou consulta que falhou não ganha
 *    linha, e a empresa fica sem o motivo (não sabemos). Leitura velha também não vale
 *    (PoloAnunciosAtivos::FRESCOR_HORAS).
 *  - `verificado_em` nullable de propósito (timestamp NOT NULL no MariaDB pode ganhar
 *    ON UPDATE CURRENT_TIMESTAMP implícito).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('polos_anuncios_ativos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mlb_empresa_id')->unique()->constrained('mlb_empresas')->cascadeOnDelete();
            $table->unsignedInteger('ativos');
            $table->timestamp('verificado_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('polos_anuncios_ativos');
    }
};
