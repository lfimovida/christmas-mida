<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-notification-type channel choice (LF-152). Lets an admin route a type
     * through email, WhatsApp, or both from /admin/definicoes-email. Defaults to
     * 'email' so existing behaviour is unchanged until explicitly opted in.
     */
    public function up(): void
    {
        Schema::table('email_notification_settings', function (Blueprint $table) {
            $table->enum('channel', ['email', 'whatsapp', 'both'])
                ->default('email')
                ->after('is_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('email_notification_settings', function (Blueprint $table) {
            $table->dropColumn('channel');
        });
    }
};
