<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            // Captured when the client explicitly clicks "Recusar" on the
            // public RGPD page. Null when the rejection came from the daily
            // cron (timeout after N days), so the source can be inferred.
            $table->string('rejected_ip', 45)->nullable()->after('signed_user_agent');
            $table->string('rejected_user_agent', 255)->nullable()->after('rejected_ip');
        });
    }

    public function down(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn(['rejected_ip', 'rejected_user_agent']);
        });
    }
};
