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
        if (! Schema::hasTable('email_notification_types')) {
            Schema::create('email_notification_types', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique(); // e.g., 'new_lead', 'proposal_status_change'
                $table->string('name'); // Display name, e.g., 'New Lead Created'
                $table->text('description')->nullable();
                $table->string('category')->default('general'); // 'leads', 'proposals', 'financing', 'policies', 'commissions', 'system'
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            
                $table->index('key');
                $table->index('category');
                $table->index('is_active');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_notification_types');
    }
};
