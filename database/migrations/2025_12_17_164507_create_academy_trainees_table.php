<?php

use App\Models\User;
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
        if (! Schema::hasTable('academy_trainees')) {
            Schema::create('academy_trainees', function (Blueprint $table) {
                $table->id();
                $table->foreignId('candidate_id')->constrained('academy_candidates')->onDelete('cascade');
                $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');
                $table->date('registration_date');
                $table->date('training_start_date')->nullable();
                $table->date('training_end_date')->nullable();
                $table->enum('status', ['registered', 'in_training', 'completed', 'failed'])->default('registered');
                $table->timestamps();
            
                $table->index('user_id');
                $table->index('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_trainees');
    }
};
