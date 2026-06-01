<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds an `include_supervisor` flag to each email notification setting.
     *
     * When enabled, EmailNotificationService also notifies the direct supervisor
     * (responsável hierárquico) of the process consultant — resolved from the
     * related model's creator_id (proposals/financing) or user_id (policies).
     */
    public function up(): void
    {
        Schema::table('email_notification_settings', function (Blueprint $table) {
            $table->boolean('include_supervisor')->default(false)->after('user_related_field');
        });
    }

    public function down(): void
    {
        Schema::table('email_notification_settings', function (Blueprint $table) {
            $table->dropColumn('include_supervisor');
        });
    }
};
