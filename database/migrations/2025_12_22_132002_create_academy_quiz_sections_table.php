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
        if (! Schema::hasTable('academy_quiz_sections')) {
            Schema::create('academy_quiz_sections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('quiz_id')->constrained('academy_quizzes')->onDelete('cascade');
                $table->string('titulo')->nullable(); // Section title (optional, can be blank for "page break")
                $table->text('descricao')->nullable(); // Optional description
                $table->integer('ordem')->default(0); // Order of sections within the quiz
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
        Schema::dropIfExists('academy_quiz_sections');
    }
};
