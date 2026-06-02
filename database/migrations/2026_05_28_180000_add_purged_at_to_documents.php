<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marker set by RgpdConsentWithdrawalService when the client retires their
     * RGPD consent: the underlying file is removed from disk and the document
     * row is anonymised but kept in place to preserve referential integrity in
     * audit trails (proposal_status_histories, etc.). Distinct from deleted_at
     * (we don't use SoftDeletes here) so a future hard-delete still has a
     * useful "this was actively purged for RGPD" signal.
     */
    public function up(): void
    {
        // Idempotent: some environments were provisioned from a DB dump that
        // already contained this column without the matching migration record,
        // which made `migrate` fail with "Duplicate column name 'purged_at'".
        if (Schema::hasColumn('documents', 'purged_at')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table) {
            $table->timestamp('purged_at')->nullable()->after('encrypted');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('documents', 'purged_at')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('purged_at');
        });
    }
};
