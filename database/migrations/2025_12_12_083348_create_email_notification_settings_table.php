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
        if (! Schema::hasTable('email_notification_settings')) {
            Schema::create('email_notification_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('email_notification_type_id')->constrained('email_notification_types')->onDelete('cascade');
                $table->boolean('is_enabled')->default(true);
                $table->enum('recipient_type', ['roles', 'emails', 'user_related', 'mixed'])->default('roles');
                $table->json('recipient_roles')->nullable(); // Array of role names
                $table->json('recipient_emails')->nullable(); // Array of email addresses
                $table->string('user_related_field')->nullable(); // e.g., 'creator_id', 'user_id', 'assigned_to_id'
                $table->timestamps();
            
                $table->unique('email_notification_type_id');
                $table->index('is_enabled');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_notification_settings');
    }
};
