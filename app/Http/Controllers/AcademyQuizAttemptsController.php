<?php

namespace App\Http\Controllers;

use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuiz;
use App\Models\AcademyTrainee;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModuleEvaluation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AcademyQuizAttemptsController extends Controller
{
    public function start($quizId)
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->firstOrFail();
        $quiz = AcademyQuiz::with(['questions.options'])->findOrFail($quizId);

        // Get active enrollment for this quiz's module
        $enrollment = AcademyClassEnrollment::where('trainee_id', $trainee->id)
            ->whereHas('class', function ($q) use ($quiz) {
                $q->where('module_id', $quiz->module_id);
            })
            ->where('status', 'enrolled')
            ->firstOrFail();

        // Create attempt
        $attempt = AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $trainee->id,
            'enrollment_id' => $enrollment->id,
            'started_at' => now(),
            'status' => 'in_progress',
        ]);

        return Inertia::render('Academy/Quizzes/Attempt', [
            'quiz' => $quiz,
            'attempt' => $attempt,
        ]);
    }

    public function submit(Request $request, $attemptId)
    {
        $attempt = AcademyQuizAttempt::with(['quiz.questions.options'])->findOrFail($attemptId);
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->firstOrFail();

        if ($attempt->trainee_id !== $trainee->id) {
            abort(403);
        }

        if ($attempt->status !== 'in_progress') {
            return redirect()->back()->withErrors(['error' => 'Este quiz já foi submetido.']);
        }

        $validated = $request->validate([
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|exists:academy_quiz_questions,id',
            'answers.*.selected_option_id' => 'nullable|exists:academy_quiz_question_options,id',
            'answers.*.text_answer' => 'nullable|string',
        ]);

        $totalScore = 0;
        $maxScore = 0;

        // Process each answer
        foreach ($validated['answers'] as $answerData) {
            $question = $attempt->quiz->questions->find($answerData['question_id']);
            if (!$question) continue;

            $maxScore += $question->pontuacao;

            $isCorrect = null;
            $pointsObtained = 0;

            // Auto-validate option-based questions
            if (in_array($question->tipo, ['multiple_choice', 'true_false']) && $answerData['selected_option_id']) {
                $selectedOption = $question->options->find($answerData['selected_option_id']);
                $isCorrect = $selectedOption ? $selectedOption->is_correct : false;
                $pointsObtained = $isCorrect ? $question->pontuacao : 0;
                $totalScore += $pointsObtained;
            }

            // Create answer record
            $attempt->answers()->create([
                'question_id' => $answerData['question_id'],
                'selected_option_id' => $answerData['selected_option_id'] ?? null,
                'text_answer' => $answerData['text_answer'] ?? null,
                'is_correct' => $isCorrect,
                'pontuacao_obtida' => $pointsObtained,
            ]);
        }

        // Update attempt
        $attempt->update([
            'completed_at' => now(),
            'score' => $totalScore,
            'status' => 'completed',
        ]);

        return redirect()->route('academy.quiz-attempts.show', $attempt->id)->with('success', 'Quiz submetido com sucesso.');
    }

    public function show($attemptId)
    {
        $attempt = AcademyQuizAttempt::with([
            'quiz.module',
            'quiz.questions.options',
            'answers.question',
            'answers.selectedOption',
            'trainee.user'
        ])->findOrFail($attemptId);

        $user = Auth::user();
        $isTrainee = $attempt->trainee->user_id === $user->id;
        $isFormador = AcademyTrainer::where('user_id', $user->id)->exists();

        return Inertia::render('Academy/Quizzes/Results', [
            'attempt' => $attempt,
            'isTrainee' => $isTrainee,
            'isFormador' => $isFormador,
        ]);
    }

    public function grade(Request $request, $attemptId)
    {
        $attempt = AcademyQuizAttempt::with(['quiz', 'enrollment'])->findOrFail($attemptId);
        $user = Auth::user();

        // Check if user is formador
        $trainer = AcademyTrainer::where('user_id', $user->id)->firstOrFail();

        $validated = $request->validate([
            'answers' => 'required|array',
            'answers.*.answer_id' => 'required|exists:academy_quiz_attempt_answers,id',
            'answers.*.pontuacao_obtida' => 'required|numeric|min:0',
            'final_score' => 'required|numeric|min:0',
        ]);

        // Update text question answers
        foreach ($validated['answers'] as $answerData) {
            $answer = $attempt->answers()->find($answerData['answer_id']);
            if ($answer && $answer->question->tipo === 'text') {
                $answer->update([
                    'pontuacao_obtida' => $answerData['pontuacao_obtida'],
                ]);
            }
        }

        // Update final score
        $attempt->update([
            'score' => $validated['final_score'],
            'status' => 'graded',
            'evaluated_by' => $user->id,
            'evaluated_at' => now(),
        ]);

        // Create module evaluation if not exists
        $evaluation = AcademyModuleEvaluation::firstOrCreate(
            [
                'enrollment_id' => $attempt->enrollment_id,
                'module_id' => $attempt->quiz->module_id,
            ],
            [
                'evaluation_type' => 'quiz',
                'quiz_attempt_id' => $attempt->id,
                'grade' => $validated['final_score'],
                'evaluated_by' => $user->id,
                'evaluation_date' => now(),
            ]
        );

        return redirect()->back()->with('success', 'Quiz avaliado com sucesso.');
    }
}
