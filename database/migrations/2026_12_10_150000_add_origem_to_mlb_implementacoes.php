<?php

use App\Services\Polos\OrigemOnboardingPolos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * De onde veio a ficha de onboarding dos Polos (pedido do Maycon, 10/12/2026).
 *
 * O "+ Novo Onboarding" do Painel Polos cria a empresa em M0, e o filtro padrão "Só M1–M4"
 * a escondia logo depois de criada. A lente "Onboarding" do Painel mostra só as empresas que
 * nasceram desse botão, e para isso a ficha precisa dizer de onde veio:
 *
 *  - `origem = 'novo_onboarding'`: criada pelo botão "+ Novo Onboarding";
 *  - NULL: qualquer outro caminho (ativação manual pela empresa de Performance, "Criar ficha"
 *    numa linha do Painel, importação) ou ficha antiga que o registro não identifica.
 *
 * As fichas antigas criadas pelo botão são marcadas aqui mesmo, pelo registro que o botão
 * sempre deixou na Atividade (ver OrigemOnboardingPolos). Se essa marcação falhar, a coluna
 * fica e o deploy segue: a lente só começa vazia.
 *
 * Idempotente: re-rodar não recria a coluna nem remarca ficha.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mlb_implementacoes', 'origem')) {
            Schema::table('mlb_implementacoes', function (Blueprint $table) {
                $table->string('origem', 30)->nullable()->after('token');
                $table->index('origem', 'mlb_impl_origem_idx');
            });
        }

        try {
            $n = OrigemOnboardingPolos::marcarHistorico();
            Log::info("[Polos] Origem das fichas: {$n} ficha(s) antiga(s) marcada(s) como criadas pelo Novo Onboarding.");
        } catch (\Throwable $e) {
            Log::warning('[Polos] Origem das fichas: a marcação das antigas falhou — ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mlb_implementacoes', 'origem')) {
            Schema::table('mlb_implementacoes', function (Blueprint $table) {
                $table->dropIndex('mlb_impl_origem_idx');
                $table->dropColumn('origem');
            });
        }
    }
};
