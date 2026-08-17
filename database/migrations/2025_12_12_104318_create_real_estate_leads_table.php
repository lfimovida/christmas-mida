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
        if (! Schema::hasTable('real_estate_leads')) {
            Schema::create('real_estate_leads', function (Blueprint $table) {
                $table->id();
                $table->foreignId('house_id')->constrained('houses')->onDelete('cascade');
                $table->foreignId('agent_id')->nullable()->constrained('users')->onDelete('set null');
                $table->string('source')->default('whatsapp_contact'); // whatsapp_contact, email, phone, etc.
                $table->string('ip_address')->nullable();
                $table->text('user_agent')->nullable();
                $table->timestamps();

                $table->index(['agent_id', 'created_at']);
                $table->index(['house_id', 'created_at']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('real_estate_leads');
    }
};
