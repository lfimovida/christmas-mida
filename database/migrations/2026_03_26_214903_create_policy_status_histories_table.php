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
        if (! Schema::hasTable('policy_status_histories')) {
            Schema::create('policy_status_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('policy_id')->constrained('policies')->onDelete('cascade');
                $table->enum('status', ['active', 'cancelled', 'reactivated']);
                $table->date('effective_date');
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['policy_id', 'effective_date']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('policy_status_histories');
    }
};
