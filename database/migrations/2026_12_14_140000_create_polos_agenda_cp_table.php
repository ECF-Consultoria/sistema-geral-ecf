<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agenda da conferência de CP dos Polos (TKT-0056, DEV-101): em que dia da semana cada
 * empresa tem a Central de Promoções conferida.
 *
 * Decisões de schema (escritas ANTES de existir a tabela — CLAUDE.md):
 *
 *  - **Nos moldes de `polos_agenda_revisao`**, mas com ciclo SEMANAL (Seg–Sex): o ticket pede
 *    ~16 empresas por dia numa carteira de ~80, ou seja, cada empresa uma vez por semana.
 *    Tabela própria (e não uma coluna na agenda da revisão): os dias são outros e quem
 *    confere não é quem revisa.
 *
 *  - **Chave é `mlb_empresa_id`, uma linha por empresa (`unique`); sem dia = sem linha.**
 *    O dia é da empresa, não de quem confere: trocou o conferente, a agenda continua.
 *
 *  - `dia_semana` 0–4: 0 = segunda … 4 = sexta.
 *
 *  - `updated_at` é usado pela regra: a empresa não fica atrasada por um dia que passou
 *    ANTES de ela ganhar aquele dia na agenda (ConferenciaCpPolos::situacao).
 *
 *  - FK de users `nullable + nullOnDelete` (MariaDB — erro 1830). Índice único nomeado à
 *    mão, curto (limite de 64 do MariaDB — erro 1059).
 *
 * Migration idempotente: re-rodar não recria a tabela existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('polos_agenda_cp')) {
            return;
        }

        Schema::create('polos_agenda_cp', function (Blueprint $table) {
            $table->id();

            $table->foreignId('mlb_empresa_id')->constrained('mlb_empresas')->cascadeOnDelete();

            $table->unsignedTinyInteger('dia_semana');

            $table->foreignId('definido_por')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique('mlb_empresa_id', 'polos_agenda_cp_empresa_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('polos_agenda_cp');
    }
};
