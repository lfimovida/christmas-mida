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
        if (! Schema::hasTable('academy_quizzes')) {
            Schema::create('academy_quizzes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('module_id')->constrained('academy_modules')->onDelete('cascade');
                $table->foreignId('formador_id')->constrained('academy_trainers')->onDelete('cascade');
                $table->string('titulo');
                $table->text('descricao')->nullable();
                $table->integer('tempo_limite')->nullable(); // in minutes
                $table->decimal('pontuacao_maxima', 5, 2)->default(100);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            
                $table->index('module_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_quizzes');
    }
};
