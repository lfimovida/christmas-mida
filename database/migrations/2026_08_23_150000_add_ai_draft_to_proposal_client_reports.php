<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100091 — Mida writes the FINE report.
 *
 * A NEW column beside proposal_client_reports.body, NEVER over it. The Gestora
 * de Crédito's human text lives in `body` and stays the single source of truth
 * that gets emailed; `ai_draft` only holds the Mida-generated suggestion built
 * from the GC-APPROVED simulation map. The GC compares the two and decides what
 * (if anything) to copy into `body` — so a worse AI draft can never destroy her
 * work, and the existing draft/"Enviar" pair remains the sole human gate (F2).
 *
 * `ai_draft_generated_at` records when the suggestion was produced so the UI can
 * tell a fresh draft from a stale one after the map changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_client_reports', function (Blueprint $table) {
            if (! Schema::hasColumn('proposal_client_reports', 'ai_draft')) {
                $table->text('ai_draft')->nullable()->after('body');
            }
            if (! Schema::hasColumn('proposal_client_reports', 'ai_draft_generated_at')) {
                $table->timestamp('ai_draft_generated_at')->nullable()->after('ai_draft');
            }
            // Audit — this is a client-facing crédito-habitação artifact. Record
            // which model produced the draft and the deterministic recommendation
            // (bank + computed monthly total + rule) that PHP bound to it.
            if (! Schema::hasColumn('proposal_client_reports', 'ai_draft_model')) {
                $table->string('ai_draft_model')->nullable()->after('ai_draft_generated_at');
            }
            if (! Schema::hasColumn('proposal_client_reports', 'ai_draft_recommendation')) {
                $table->json('ai_draft_recommendation')->nullable()->after('ai_draft_model');
            }
        });
    }

    public function down(): void
    {
        Schema::table('proposal_client_reports', function (Blueprint $table) {
            foreach (['ai_draft', 'ai_draft_generated_at', 'ai_draft_model', 'ai_draft_recommendation'] as $column) {
                if (Schema::hasColumn('proposal_client_reports', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
