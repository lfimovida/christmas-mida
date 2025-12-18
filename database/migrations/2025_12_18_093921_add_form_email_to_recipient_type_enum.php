<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE email_notification_settings MODIFY COLUMN recipient_type ENUM('roles', 'emails', 'user_related', 'mixed', 'form_email') DEFAULT 'roles'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE email_notification_settings MODIFY COLUMN recipient_type ENUM('roles', 'emails', 'user_related', 'mixed') DEFAULT 'roles'");
    }
};
