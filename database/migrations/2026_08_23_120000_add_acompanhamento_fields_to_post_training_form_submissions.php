<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-262 — Rework of the "Formulário de Acompanhamento" (acompanhamento-pos-formacao)
 * to the Adobe XD (academia-fase1 screens 05/08/09).
 *
 * The XD form is filled by the Diretor(a) de Academia each time they *call* the
 * consultor/DE. Step 1 asks "Atendeu? SIM/NÃO":
 *   - SIM  -> the full 30-day questionnaire (screen 05) is answered.
 *   - NÃO  -> the record is closed immediately (screen 09), no answers.
 *
 * These columns layer that flow on top of the existing submission model without
 * touching the send -> self-fill path (kept for #210 auto-send compatibility):
 *   - atendeu        : the SIM/NÃO gate (null = legacy self-fill submission).
 *   - observacoes    : the free-text "Observações" from step 1.
 *   - consultor_nome : the "Nome do consultor ou diretor de equipa" free text.
 *   - filled_by      : the DA who recorded the call (null = user self-filled).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('post_training_form_submissions', function (Blueprint $table) {
            if (!Schema::hasColumn('post_training_form_submissions', 'atendeu')) {
                $table->boolean('atendeu')->nullable()->after('status');
            }
            if (!Schema::hasColumn('post_training_form_submissions', 'observacoes')) {
                $table->text('observacoes')->nullable()->after('atendeu');
            }
            if (!Schema::hasColumn('post_training_form_submissions', 'consultor_nome')) {
                $table->string('consultor_nome')->nullable()->after('observacoes');
            }
            if (!Schema::hasColumn('post_training_form_submissions', 'filled_by')) {
                $table->foreignId('filled_by')->nullable()->after('sent_by')
                    ->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('post_training_form_submissions', function (Blueprint $table) {
            if (Schema::hasColumn('post_training_form_submissions', 'filled_by')) {
                $table->dropConstrainedForeignId('filled_by');
            }
            foreach (['atendeu', 'observacoes', 'consultor_nome'] as $col) {
                if (Schema::hasColumn('post_training_form_submissions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
