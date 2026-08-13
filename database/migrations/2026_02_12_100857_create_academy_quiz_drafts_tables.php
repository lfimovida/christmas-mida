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
        // Create academy_quiz_drafts table
        if (! Schema::hasTable('academy_quiz_drafts')) {
            Schema::create('academy_quiz_drafts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('formador_id')->nullable();
                $table->unsignedBigInteger('module_id')->nullable(); // Optional for drafts
                $table->string('titulo');
                $table->text('descricao')->nullable();
                $table->decimal('pontuacao_maxima', 8, 2)->default(100);
                $table->timestamp('last_edited_at')->nullable(); // For tracking when draft was last modified
                $table->timestamps();

                $table->foreign('formador_id')->references('id')->on('academy_trainers')->onDelete('cascade');
                $table->foreign('module_id')->references('id')->on('academy_modules')->onDelete('set null');
            });
        }

        // Create academy_quiz_draft_sections table
        if (! Schema::hasTable('academy_quiz_draft_sections')) {
            Schema::create('academy_quiz_draft_sections', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('draft_id');
                $table->string('titulo')->nullable();
                $table->text('descricao')->nullable();
                $table->integer('ordem')->default(0);
                $table->timestamps();

                $table->foreign('draft_id')->references('id')->on('academy_quiz_drafts')->onDelete('cascade');
            });
        }

        // Create academy_quiz_draft_questions table
        if (! Schema::hasTable('academy_quiz_draft_questions')) {
            Schema::create('academy_quiz_draft_questions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('draft_id');
                $table->unsignedBigInteger('draft_section_id')->nullable();
                $table->text('pergunta');
                $table->enum('tipo', ['multiple_choice', 'true_false', 'text']);
                $table->decimal('pontuacao', 8, 2)->default(10);
                $table->integer('ordem')->default(0);
                $table->timestamps();

                $table->foreign('draft_id')->references('id')->on('academy_quiz_drafts')->onDelete('cascade');
                $table->foreign('draft_section_id')->references('id')->on('academy_quiz_draft_sections')->onDelete('cascade');
            });
        }

        // Create academy_quiz_draft_question_options table
        if (! Schema::hasTable('academy_quiz_draft_question_options')) {
            Schema::create('academy_quiz_draft_question_options', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('draft_question_id');
                $table->text('opcao');
                $table->boolean('is_correct')->default(false);
                $table->boolean('is_other_option')->default(false);
                $table->integer('ordem')->default(0);
                $table->timestamps();

                $table->foreign('draft_question_id')->references('id')->on('academy_quiz_draft_questions')->onDelete('cascade');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_quiz_draft_question_options');
        Schema::dropIfExists('academy_quiz_draft_questions');
        Schema::dropIfExists('academy_quiz_draft_sections');
        Schema::dropIfExists('academy_quiz_drafts');
    }
};
