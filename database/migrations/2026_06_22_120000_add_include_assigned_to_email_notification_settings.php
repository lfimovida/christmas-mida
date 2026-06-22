<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds an `include_assigned` flag to each email notification setting.
     *
     * When enabled, EmailNotificationService also notifies the user the process
     * is assigned to (responsável atribuído), resolved from the related model's
     * assigned_id. Mirrors `include_supervisor`.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('email_notification_settings', 'include_assigned')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->boolean('include_assigned')->default(false)->after('include_supervisor');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('email_notification_settings', 'include_assigned')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->dropColumn('include_assigned');
            });
        }
    }
};
