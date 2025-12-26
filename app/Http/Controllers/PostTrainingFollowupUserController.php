<?php

namespace App\Http\Controllers;

use App\Models\PostTrainingFormSubmission;
use App\Models\PostTrainingFormAnswer;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PostTrainingFollowupUserController extends Controller
{
    /**
     * Display user's forms list
     */
    public function index()
    {
        $user = Auth::user();
        
        $submissions = PostTrainingFormSubmission::where('user_id', $user->id)
            ->with(['version.questionSet', 'version.questions', 'answers.question'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($submission) {
                return [
                    'id' => $submission->id,
                    'status' => $submission->status,
                    'sent_at' => $submission->sent_at?->toISOString(),
                    'submitted_at' => $submission->submitted_at?->toISOString(),
                    'question_set' => [
                        'id' => $submission->version->questionSet->id,
                        'name' => $submission->version->questionSet->name,
                        'type' => $submission->version->questionSet->type,
                    ],
                    'version' => [
                        'id' => $submission->version->id,
                        'version_number' => $submission->version->version_number,
                    ],
                    'questions_count' => $submission->version->questions->count(),
                    'answers_count' => $submission->answers->count(),
                ];
            })
            ->toArray();

        return Inertia::render('MyPostTrainingFollowup/Index', [
            'submissions' => $submissions,
        ]);
    }

    /**
     * Show form to fill
     */
    public function show($id)
    {
        $user = Auth::user();
        
        $submission = PostTrainingFormSubmission::where('user_id', $user->id)
            ->with(['version.questionSet', 'version.questions', 'answers.question'])
            ->findOrFail($id);

        // Prepare questions with answers
        $questions = $submission->version->questions->map(function ($question) use ($submission) {
            $answer = $submission->answers->firstWhere('question_id', $question->id);
            return [
                'id' => $question->id,
                'question_text' => $question->question_text,
                'order' => $question->order,
                'answer' => $answer ? [
                    'id' => $answer->id,
                    'answer_text' => $answer->answer_text,
                ] : null,
            ];
        })->sortBy('order')->values()->toArray();

        return Inertia::render('MyPostTrainingFollowup/Form', [
            'submission' => [
                'id' => $submission->id,
                'status' => $submission->status,
                'question_set' => [
                    'id' => $submission->version->questionSet->id,
                    'name' => $submission->version->questionSet->name,
                    'type' => $submission->version->questionSet->type,
                ],
                'version' => [
                    'id' => $submission->version->id,
                    'version_number' => $submission->version->version_number,
                ],
            ],
            'questions' => $questions,
        ]);
    }

    /**
     * Submit form answers
     */
    public function submit(Request $request, $id)
    {
        $user = Auth::user();
        
        $submission = PostTrainingFormSubmission::where('user_id', $user->id)
            ->with(['version.questions'])
            ->findOrFail($id);

        // Check if already reviewed
        if ($submission->status === 'reviewed') {
            return redirect()->back()
                ->withErrors(['error' => 'Este formulário já foi revisado e não pode ser editado.']);
        }

        $validated = $request->validate([
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|exists:post_training_questions,id',
            'answers.*.answer_text' => 'required|string',
        ]);

        DB::beginTransaction();
        try {
            // Delete existing answers
            PostTrainingFormAnswer::where('submission_id', $submission->id)->delete();

            // Create new answers
            foreach ($validated['answers'] as $answerData) {
                PostTrainingFormAnswer::create([
                    'submission_id' => $submission->id,
                    'question_id' => $answerData['question_id'],
                    'answer_text' => $answerData['answer_text'],
                ]);
            }

            // Update submission status
            $submission->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

            DB::commit();

            // Send notification to director via service (respects email settings)
            $submission->load('version.questionSet', 'sentBy');
            EmailNotificationService::send('post_training_followup_form_submitted', [
                'submission_id' => $submission->id,
                'user_name' => $user->name,
                'question_set_type' => $submission->version->questionSet->type,
            ], $submission);

            return redirect()->route('my-post-training-followup.index')
                ->with('success', 'Formulário submetido com sucesso.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                ->withErrors(['error' => 'Erro ao submeter formulário: ' . $e->getMessage()]);
        }
    }

    /**
     * Update answers (save as draft)
     */
    public function update(Request $request, $id)
    {
        $user = Auth::user();
        
        $submission = PostTrainingFormSubmission::where('user_id', $user->id)
            ->findOrFail($id);

        // Check if already reviewed
        if ($submission->status === 'reviewed') {
            return redirect()->back()
                ->withErrors(['error' => 'Este formulário já foi revisado e não pode ser editado.']);
        }

        $validated = $request->validate([
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|exists:post_training_questions,id',
            'answers.*.answer_text' => 'required|string',
        ]);

        DB::beginTransaction();
        try {
            // Delete existing answers
            PostTrainingFormAnswer::where('submission_id', $submission->id)->delete();

            // Create new answers
            foreach ($validated['answers'] as $answerData) {
                PostTrainingFormAnswer::create([
                    'submission_id' => $submission->id,
                    'question_id' => $answerData['question_id'],
                    'answer_text' => $answerData['answer_text'],
                ]);
            }

            // Update submission status to in_progress if it was sent
            if ($submission->status === 'sent') {
                $submission->update([
                    'status' => 'in_progress',
                ]);
            }

            DB::commit();

            return redirect()->back()
                ->with('success', 'Rascunho guardado com sucesso.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                ->withErrors(['error' => 'Erro ao guardar rascunho: ' . $e->getMessage()]);
        }
    }
}
