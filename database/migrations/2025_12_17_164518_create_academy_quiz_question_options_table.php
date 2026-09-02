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
        if (! Schema::hasTable('academy_quiz_question_options')) {
            Schema::create('academy_quiz_question_options', function (Blueprint $table) {
                $table->id();
                $table->foreignId('question_id')->constrained('academy_quiz_questions')->onDelete('cascade');
                $table->string('opcao');
                $table->boolean('is_correct')->default(false);
                $table->integer('ordem')->default(0);
                $table->timestamps();
            
                $table->index(['question_id', 'ordem']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_quiz_question_options');
    }
};
