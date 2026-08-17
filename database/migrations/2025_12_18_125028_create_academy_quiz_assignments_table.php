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
        if (! Schema::hasTable('academy_quiz_assignments')) {
            Schema::create('academy_quiz_assignments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('quiz_id')->constrained('academy_quizzes')->onDelete('cascade');
                // Can assign to a class (all trainees in that class) or specific trainee
                $table->foreignId('class_id')->nullable()->constrained('academy_classes')->onDelete('cascade');
                $table->foreignId('trainee_id')->nullable()->constrained('academy_trainees')->onDelete('cascade');
                $table->foreignId('assigned_by')->constrained('users')->onDelete('cascade');
                $table->date('available_from')->nullable(); // When the quiz becomes available
                $table->date('available_until')->nullable(); // Deadline
                $table->boolean('notification_sent')->default(false);
                $table->timestamps();
            
                $table->index(['quiz_id', 'class_id']);
                $table->index(['quiz_id', 'trainee_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_quiz_assignments');
    }
};
