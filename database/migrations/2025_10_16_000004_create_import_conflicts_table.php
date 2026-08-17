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
        if (! Schema::hasTable('import_conflicts')) {
            Schema::create('import_conflicts', function (Blueprint $table) {
                $table->id();
                $table->string('policy_number', 50)->nullable();
                $table->string('receipt_number', 50)->nullable();
                $table->string('conflict_type', 100);
                $table->json('existing_data')->nullable();
                $table->json('new_data')->nullable();
                $table->string('source_file', 255)->nullable();
                $table->boolean('resolved')->default(false);
                $table->timestamp('created_at')->useCurrent();
            
                $table->index('resolved', 'idx_conflicts_resolved');
                $table->index('policy_number', 'idx_conflicts_policy');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_conflicts');
    }
};

