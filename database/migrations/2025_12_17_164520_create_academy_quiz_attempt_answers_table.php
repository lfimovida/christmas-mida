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
        if (! Schema::hasTable('academy_quiz_attempt_answers')) {
            Schema::create('academy_quiz_attempt_answers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('attempt_id')->constrained('academy_quiz_attempts')->onDelete('cascade');
                $table->foreignId('question_id')->constrained('academy_quiz_questions')->onDelete('cascade');
                $table->foreignId('selected_option_id')->nullable()->constrained('academy_quiz_question_options')->onDelete('set null');
                $table->text('text_answer')->nullable();
                $table->boolean('is_correct')->nullable();
                $table->decimal('pontuacao_obtida', 5, 2)->default(0);
                $table->timestamps();
            
                $table->unique(['attempt_id', 'question_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_quiz_attempt_answers');
    }
};
