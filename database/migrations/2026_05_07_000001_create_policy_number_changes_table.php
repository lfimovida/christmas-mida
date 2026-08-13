<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('policy_number_changes')) {
            Schema::create('policy_number_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('policy_id')->constrained('policies')->cascadeOnDelete();
                $table->string('old_number', 100);
                $table->string('new_number', 100);
                $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('reason', 500)->nullable();
                $table->timestamps();

                $table->index('policy_id');
                $table->index(['old_number', 'new_number']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_number_changes');
    }
};
