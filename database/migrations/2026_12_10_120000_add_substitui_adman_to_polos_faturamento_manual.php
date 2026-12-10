<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lançamento manual que vale POR CIMA da Adman (decisão do Maycon, 10/12/2026, TKT-0055).
 *
 * Até aqui a regra era só "a Adman prevalece" (22/10/2026): com dado dela no mês, o manual
 * era recusado. O caso que mudou isso: em dez/2026 o Mercado Livre ainda conta para a meta
 * algumas categorias que a Adman não põe em `faturamento_moveis` (ex.: venda da Elevi em
 * Mais Categorias > Outros), e a Adman grava R$ 0 — que é dado e não deixava lançar.
 *
 * `substitui_adman = true` marca o lançamento feito de propósito no lugar do número da
 * Adman, com observação obrigatória (o motivo). O padrão é false: os lançamentos de antes
 * seguem valendo só onde a Adman não tem dado. A regra de leitura continua num lugar só,
 * PolosController::faturamentoVigenteDoMes().
 *
 * Idempotente: re-rodar não recria a coluna.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('polos_faturamento_manual') || Schema::hasColumn('polos_faturamento_manual', 'substitui_adman')) {
            return;
        }

        Schema::table('polos_faturamento_manual', function (Blueprint $table) {
            $table->boolean('substitui_adman')->default(false)->after('observacao');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('polos_faturamento_manual', 'substitui_adman')) {
            Schema::table('polos_faturamento_manual', function (Blueprint $table) {
                $table->dropColumn('substitui_adman');
            });
        }
    }
};
