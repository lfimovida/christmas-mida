<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1773 (UX round U1) — exactly which CC copies a contest of the emission
 * reading must remove: whether there were any, and the document ids and
 * storage paths still to delete (no personal data). The daily retry deletes
 * only these paths, so a copy the team uploads afterwards is never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->json('contested_cc_copies')->nullable()->after('emission_cc_read_contested_at');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn('contested_cc_copies');
        });
    }
};
