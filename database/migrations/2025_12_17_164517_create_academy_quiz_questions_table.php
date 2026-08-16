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
        if (! Schema::hasTable('academy_quiz_questions')) {
            Schema::create('academy_quiz_questions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('quiz_id')->constrained('academy_quizzes')->onDelete('cascade');
                $table->text('pergunta');
                $table->enum('tipo', ['multiple_choice', 'true_false', 'text'])->default('multiple_choice');
                $table->integer('ordem')->default(0);
                $table->decimal('pontuacao', 5, 2)->default(1);
                $table->timestamps();
            
                $table->index(['quiz_id', 'ordem']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_quiz_questions');
    }
};
