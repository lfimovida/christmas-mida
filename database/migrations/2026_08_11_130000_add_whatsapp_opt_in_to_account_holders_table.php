<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * RGPD opt-in for the WhatsApp channel (LF-152). Nullable, default false —
     * a client is NEVER messaged via WhatsApp without an explicit opt-in, so
     * the flag defaults off and the WhatsAppService refuses to send otherwise.
     */
    public function up(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            $table->boolean('whatsapp_opt_in')->nullable()->default(false)->after('phone_number');
        });
    }

    public function down(): void
    {
        Schema::table('account_holders', function (Blueprint $table) {
            $table->dropColumn('whatsapp_opt_in');
        });
    }
};
