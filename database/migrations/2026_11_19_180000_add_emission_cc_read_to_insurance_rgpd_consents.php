<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1773 (addendum 19/11) — the emission wizard read this person's Citizen
 * Card (LF-1556) on the consultant's declaration, before the RGPD consent:
 * when, and which consultant declared it. Never what was read. No FK (MyISAM
 * on dev/prod).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->timestamp('emission_cc_read_at')->nullable()->after('sent_at');
            $table->unsignedBigInteger('emission_cc_read_by')->nullable()->after('emission_cc_read_at');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn(['emission_cc_read_at', 'emission_cc_read_by']);
        });
    }
};
