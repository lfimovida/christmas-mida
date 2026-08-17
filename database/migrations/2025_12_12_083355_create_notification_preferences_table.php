<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('notification_preferences')) {
            Schema::create('notification_preferences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->foreignId('email_notification_type_id')->constrained('email_notification_types')->onDelete('cascade');
                $table->boolean('email_enabled')->default(true);
                $table->boolean('in_app_enabled')->default(true);
                $table->timestamps();
            
                $table->unique(['user_id', 'email_notification_type_id'], 'notif_prefs_user_type_unique');
                $table->index('user_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
    }
};
