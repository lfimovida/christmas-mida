<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Get all existing draft quizzes
        $draftQuizzes = DB::table('academy_quizzes')
            ->where('is_draft', true)
            ->get();

        foreach ($draftQuizzes as $quiz) {
            // Insert into academy_quiz_drafts
            $draftId = DB::table('academy_quiz_drafts')->insertGetId([
                'formador_id' => $quiz->formador_id,
                'module_id' => $quiz->module_id,
                'titulo' => $quiz->titulo,
                'descricao' => $quiz->descricao,
                'pontuacao_maxima' => $quiz->pontuacao_maxima,
                'last_edited_at' => $quiz->updated_at,
                'created_at' => $quiz->created_at,
                'updated_at' => $quiz->updated_at,
            ]);

            // Map old quiz_id to new draft_id
            $sectionMap = [];

            // Migrate sections
            $sections = DB::table('academy_quiz_sections')
                ->where('quiz_id', $quiz->id)
                ->get();

            foreach ($sections as $section) {
                $draftSectionId = DB::table('academy_quiz_draft_sections')->insertGetId([
                    'draft_id' => $draftId,
                    'titulo' => $section->titulo,
                    'descricao' => $section->descricao,
                    'ordem' => $section->ordem,
                    'created_at' => $section->created_at,
                    'updated_at' => $section->updated_at,
                ]);

                // Map old section_id to new draft_section_id
                $sectionMap[$section->id] = $draftSectionId;
            }

            // Migrate questions
            $questions = DB::table('academy_quiz_questions')
                ->where('quiz_id', $quiz->id)
                ->get();

            foreach ($questions as $question) {
                $draftQuestionId = DB::table('academy_quiz_draft_questions')->insertGetId([
                    'draft_id' => $draftId,
                    'draft_section_id' => isset($sectionMap[$question->section_id]) ? $sectionMap[$question->section_id] : null,
                    'pergunta' => $question->pergunta,
                    'tipo' => $question->tipo,
                    'pontuacao' => $question->pontuacao,
                    'ordem' => $question->ordem,
                    'created_at' => $question->created_at,
                    'updated_at' => $question->updated_at,
                ]);

                // Migrate options for this question
                $options = DB::table('academy_quiz_question_options')
                    ->where('question_id', $question->id)
                    ->get();

                foreach ($options as $option) {
                    DB::table('academy_quiz_draft_question_options')->insert([
                        'draft_question_id' => $draftQuestionId,
                        'opcao' => $option->opcao,
                        'is_correct' => $option->is_correct,
                        'is_other_option' => $option->is_other_option ?? false,
                        'ordem' => $option->ordem,
                        'created_at' => $option->created_at,
                        'updated_at' => $option->updated_at,
                    ]);
                }
            }

            // Delete the old draft quiz (cascade will delete sections, questions, options)
            DB::table('academy_quizzes')->where('id', $quiz->id)->delete();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Get all drafts
        $drafts = DB::table('academy_quiz_drafts')->get();

        foreach ($drafts as $draft) {
            // Insert back into academy_quizzes
            $quizId = DB::table('academy_quizzes')->insertGetId([
                'formador_id' => $draft->formador_id,
                'module_id' => $draft->module_id,
                'titulo' => $draft->titulo,
                'descricao' => $draft->descricao,
                'pontuacao_maxima' => $draft->pontuacao_maxima,
                'is_active' => false,
                'is_draft' => true,
                'created_at' => $draft->created_at,
                'updated_at' => $draft->updated_at,
            ]);

            $sectionMap = [];

            // Migrate sections back
            $sections = DB::table('academy_quiz_draft_sections')
                ->where('draft_id', $draft->id)
                ->get();

            foreach ($sections as $section) {
                $sectionId = DB::table('academy_quiz_sections')->insertGetId([
                    'quiz_id' => $quizId,
                    'titulo' => $section->titulo,
                    'descricao' => $section->descricao,
                    'ordem' => $section->ordem,
                    'created_at' => $section->created_at,
                    'updated_at' => $section->updated_at,
                ]);

                $sectionMap[$section->id] = $sectionId;
            }

            // Migrate questions back
            $questions = DB::table('academy_quiz_draft_questions')
                ->where('draft_id', $draft->id)
                ->get();

            foreach ($questions as $question) {
                $questionId = DB::table('academy_quiz_questions')->insertGetId([
                    'quiz_id' => $quizId,
                    'section_id' => isset($sectionMap[$question->draft_section_id]) ? $sectionMap[$question->draft_section_id] : null,
                    'pergunta' => $question->pergunta,
                    'tipo' => $question->tipo,
                    'pontuacao' => $question->pontuacao,
                    'ordem' => $question->ordem,
                    'created_at' => $question->created_at,
                    'updated_at' => $question->updated_at,
                ]);

                // Migrate options back
                $options = DB::table('academy_quiz_draft_question_options')
                    ->where('draft_question_id', $question->id)
                    ->get();

                foreach ($options as $option) {
                    DB::table('academy_quiz_question_options')->insert([
                        'question_id' => $questionId,
                        'opcao' => $option->opcao,
                        'is_correct' => $option->is_correct,
                        'is_other_option' => $option->is_other_option,
                        'ordem' => $option->ordem,
                        'created_at' => $option->created_at,
                        'updated_at' => $option->updated_at,
                    ]);
                }
            }
        }

        // Don't delete from draft tables - the down() of the previous migration will handle that
    }
};
