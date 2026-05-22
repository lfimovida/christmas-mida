<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            // Set when a holder's email is edited while the consent is still
            // pending. The old consent (with the old email) is invalidated
            // here so the cron / UI ignores it, and the consultant must
            // explicitly trigger a resend (which creates a new consent row).
            $table->timestamp('superseded_at')->nullable()->after('rejected_user_agent');
        });
    }

    public function down(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn('superseded_at');
        });
    }
};
