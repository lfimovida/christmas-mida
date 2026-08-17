<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('role_history')) {
            Schema::create('role_history', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->onDelete('cascade');
                $table->string('role_name');
                $table->date('start_date');
                $table->date('end_date')->nullable();
                $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->onDelete('set null');
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'start_date', 'end_date'], 'idx_role_history_user_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('role_history');
    }
};
