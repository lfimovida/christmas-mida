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
        if (! Schema::hasTable('simulations')) {
            Schema::create('simulations', function (Blueprint $table) {
                $table->id();
                $table->string('simulation_type'); // 'vp', 'vh', 'health', 'personal-accidents'
                $table->boolean('is_public')->default(false);
            
                // Contact information (for public simulations)
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
            
                // User information (for authenticated simulations)
                $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');
            
                // Form data (stored as JSON)
                $table->json('form_data');
            
                // API response (stored as JSON)
                $table->json('api_response')->nullable();
            
                // Simulation result summary
                $table->decimal('premium_total', 10, 2)->nullable();
                $table->decimal('premium_fractioned', 10, 2)->nullable();
                $table->string('capital')->nullable();
                $table->string('deadline')->nullable();
            
                // Unique identifier for public access
                $table->string('public_token')->unique()->nullable();
            
                $table->timestamps();
            
                // Indexes
                $table->index('simulation_type');
                $table->index('is_public');
                $table->index('public_token');
                $table->index('user_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('simulations');
    }
};
