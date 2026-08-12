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
        if (! Schema::hasTable('academy_quiz_attempts')) {
            Schema::create('academy_quiz_attempts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('quiz_id')->constrained('academy_quizzes')->onDelete('cascade');
                $table->foreignId('trainee_id')->constrained('academy_trainees')->onDelete('cascade');
                $table->foreignId('enrollment_id')->constrained('academy_class_enrollments')->onDelete('cascade');
                $table->timestamp('started_at');
                $table->timestamp('completed_at')->nullable();
                $table->decimal('score', 5, 2)->nullable();
                $table->enum('status', ['in_progress', 'completed', 'graded'])->default('in_progress');
                $table->foreignId('evaluated_by')->nullable()->constrained('users')->onDelete('set null');
                $table->timestamp('evaluated_at')->nullable();
                $table->timestamps();
            
                $table->index(['quiz_id', 'trainee_id']);
                $table->index('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_quiz_attempts');
    }
};
