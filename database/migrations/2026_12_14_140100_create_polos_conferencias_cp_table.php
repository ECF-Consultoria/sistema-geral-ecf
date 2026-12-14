<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conferências de CP dos Polos (TKT-0056, DEV-101): quem conferiu a Central de Promoções de
 * qual empresa, quando, o que viu e se a ficha passou para "Sim" por causa dela.
 *
 * Decisões de schema (escritas ANTES de existir a tabela — CLAUDE.md):
 *
 *  - **Uma conferência por empresa por dia** (`unique (mlb_empresa_id, data)`), como
 *    `polos_revisoes`: registrar de novo no mesmo dia corrige a do dia; desfazer apaga.
 *    `data` é o dia em Brasília, separado de `conferido_em`, para a regra comparar dia com dia.
 *
 *  - `em_cp`: a resposta da conferência ("a loja está na Central de Promoções?"). Com "sim",
 *    o campo Central de Promoção da ficha (`mlb_implementacoes.central_promocao`) passa para
 *    "Sim" — nunca rebaixa, a mesma regra da leitura automática do ML (TKT-0050).
 *
 *  - `ficha_atualizada`: a conferência foi o que mudou a ficha para "Sim". Fica aqui para o
 *    Relatório diário contar "entrou em CP" sem garimpar o activity_log; o histórico
 *    completo (de → para) vai para o activity_log (log `implementacao`), como no automático.
 *
 *  - `texto` opcional: o que a pessoa viu ou fez. Não vai para os comentários do Faturamento
 *    Polos: é sobre promoções, não sobre a revisão da conta.
 *
 *  - FK de users `nullable + nullOnDelete` (usuário removido, a conferência continua).
 *    Índices nomeados à mão, curtos (MariaDB — erros 1830 e 1059).
 *
 * Migration idempotente: re-rodar não recria a tabela existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('polos_conferencias_cp')) {
            return;
        }

        Schema::create('polos_conferencias_cp', function (Blueprint $table) {
            $table->id();

            $table->foreignId('mlb_empresa_id')->constrained('mlb_empresas')->cascadeOnDelete();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

            // Dia da conferência em America/Sao_Paulo.
            $table->date('data');
            $table->dateTime('conferido_em');

            $table->boolean('em_cp');
            $table->boolean('ficha_atualizada')->default(false);
            $table->text('texto')->nullable();

            $table->timestamps();

            $table->unique(['mlb_empresa_id', 'data'], 'polos_conf_cp_empresa_data_unique');
            // A tela e o relatório leem "conferências do dia" e "última conferência de cada empresa".
            $table->index('data', 'polos_conf_cp_data_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('polos_conferencias_cp');
    }
};
