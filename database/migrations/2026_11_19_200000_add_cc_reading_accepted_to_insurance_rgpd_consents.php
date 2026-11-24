<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1773 (B, 19/11) — the insurance RGPD consent splits in two: the required
 * purpose (analyse and issue the proposal) and the optional automatic CC
 * reading. This column is the person's answer to the optional one. NULL on
 * the rows signed before it existed, read as accepted (they accepted both
 * purposes in one tick); existing rows keep their values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->boolean('cc_reading_accepted')->nullable()->after('signed_at');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn('cc_reading_accepted');
        });
    }
};
