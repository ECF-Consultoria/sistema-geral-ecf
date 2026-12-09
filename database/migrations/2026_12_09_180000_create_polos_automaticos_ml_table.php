<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Última leitura do Mercado Livre para as três colunas automáticas do Painel Polos (TKT-0050):
 * Central de Promoção, ME1 e Places. Gravada pelo `polos:automaticos-ml` (08:50).
 *
 * Mesmo desenho de `polos_decola_status` e `polos_anuncios_ativos`:
 *  - **Tabela nova**, sem tocar tabela viva. Chave `mlb_empresa_id` (o token é da empresa).
 *  - **Linha só existe se o ML respondeu.** Cada coluna é nullable: null = aquela parte não
 *    foi lida (ex.: a preferência de envio respondeu e as promoções não).
 *  - `verificado_em` nullable de propósito (timestamp NOT NULL no MariaDB pode ganhar
 *    ON UPDATE CURRENT_TIMESTAMP implícito).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('polos_automaticos_ml', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mlb_empresa_id')->unique()->constrained('mlb_empresas')->cascadeOnDelete();
            $table->boolean('central_promocao')->nullable();
            $table->boolean('me1')->nullable();
            $table->boolean('places')->nullable();
            $table->timestamp('verificado_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('polos_automaticos_ml');
    }
};
