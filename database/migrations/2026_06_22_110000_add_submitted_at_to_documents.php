<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Staging for funding document uploads: a slot upload is only visible to
     * the credit team once it has been "submitted" by the client. Uploads made
     * after a submission stay pending (submitted_at NULL) until the client
     * clicks "Submeter" again, which publishes them and re-notifies the GC.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('documents', 'submitted_at')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->timestamp('submitted_at')->nullable()->after('funding_required_document_id');
            });
        }

        // Backfill: existing slot uploads on proposals that already went through
        // a submission are considered submitted (preserves current visibility).
        // Uploads on never-submitted proposals stay NULL so the client can still
        // make their first submission.
        DB::statement("
            UPDATE documents d
            INNER JOIN proposals p ON p.id = d.proposal_id
            SET d.submitted_at = d.created_at
            WHERE d.funding_required_document_id IS NOT NULL
              AND d.submitted_at IS NULL
              AND p.docs_submitted_at IS NOT NULL
        ");
    }

    public function down(): void
    {
        if (Schema::hasColumn('documents', 'submitted_at')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropColumn('submitted_at');
            });
        }
    }
};
