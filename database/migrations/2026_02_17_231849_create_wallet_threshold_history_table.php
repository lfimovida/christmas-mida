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
        if (! Schema::hasTable('wallet_threshold_history')) {
            Schema::create('wallet_threshold_history', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->integer('old_value')->nullable();
                $table->integer('new_value')->nullable();
                $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->onDelete('set null');
                $table->timestamp('created_at')->useCurrent();
            
                $table->index(['user_id', 'created_at']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wallet_threshold_history');
    }
};
