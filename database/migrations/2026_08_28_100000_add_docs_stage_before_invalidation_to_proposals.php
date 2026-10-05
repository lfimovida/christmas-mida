<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1097 — where the process was when a validated document was invalidated.
 *
 * Invalidating a document reopens the documental cycle: it clears
 * docs_approved_at, restarts the 30-day window and pushes the stage back to
 * "Documentos requisitados". For a process that had already LEFT the
 * documentation phase (e.g. "Crédito Aprovado") that rollback silently threw
 * away the funnel position AND put a bank-approved process back on the
 * auto-cancellation track — docs:check-expired would cancel it on day 31.
 *
 * This column remembers the discarded stage. While it is set the process is
 * off the cancellation track (Proposal::docsWindowExpires), and the stage is
 * restored — instead of "Documentos Aprovados" — when the credit team approves
 * the corrected documentation. It is cleared at that point.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->string('docs_stage_before_invalidation')
                ->nullable()
                ->after('docs_last_rejection_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('docs_stage_before_invalidation');
        });
    }
};
