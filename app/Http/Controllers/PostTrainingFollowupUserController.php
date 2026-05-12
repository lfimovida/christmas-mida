<?php

namespace App\Http\Controllers;

use App\Models\PostTrainingFormSubmission;
use App\Models\PostTrainingFormAnswer;
use App\Models\PostTrainingNote;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PostTrainingFollowupUserController extends Controller
{
    /**
     * Check if user has access.
     *
     * Personal post-training follow-up is only available for the 30 days
     * following the user's training_end_date — same window the homepage card
     * uses, kept here as a hard server-side gate so the URL itself 403s after
     * the window even if a stale tab is left open. Applies uniformly to
     * Consultant, TeamDirector and JuniorDistrictDirector — Trainees never
     * receive a form so they are not in the whitelist at all.
     */
    private function checkAccess()
    {
        $user = Auth::user();

        if (!$user->hasAnyRole(['Consultant', 'TeamDirector', 'JuniorDistrictDirector'])) {
            abort(403, 'Não tem permissão para aceder a esta página.');
        }

        if (!$user->withinPostTrainingWindow()) {
            abort(403, 'O acompanhamento pós-formação só está disponível durante 30 dias após a formação.');
        }
    }

    /**
     * Display user's forms list
     */
    public function index()
    {
        $this->checkAccess();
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
        $this->checkAccess();
        $user = Auth::user();
        
        $submission = PostTrainingFormSubmission::where('user_id', $user->id)
            ->with(['version.questionSet', 'version.questions', 'answers.question', 'notes.user.roles'])
            ->findOrFail($id);

        // Check if director has added notes (if any note is from CEO, SuperAdmin, or AcademyDirector)
        $hasDirectorNotes = $submission->notes->some(function ($note) {
            return $note->user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);
        });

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

        // Prepare notes with indication of who wrote them
        $notes = $submission->notes->map(function ($note) {
            return [
                'id' => $note->id,
                'note' => $note->note,
                'user' => [
                    'id' => $note->user->id,
                    'name' => $note->user->name,
                ],
                'is_director' => $note->user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']),
                'created_at' => $note->created_at->toISOString(),
            ];
        })->sortByDesc('created_at')->values()->toArray();

        return Inertia::render('MyPostTrainingFollowup/Form', [
            'submission' => [
                'id' => $submission->id,
                'status' => $submission->status,
                'has_director_notes' => $hasDirectorNotes,
                'question_set' => [
                    'id' => $submission->version->questionSet->id,
                    'name' => $submission->version->questionSet->name,
                ],
                'version' => [
                    'id' => $submission->version->id,
                    'version_number' => $submission->version->version_number,
                ],
            ],
            'questions' => $questions,
            'notes' => $notes,
        ]);
    }

    /**
     * Submit form answers
     */
    public function submit(Request $request, $id)
    {
        $this->checkAccess();
        $user = Auth::user();
        
        $submission = PostTrainingFormSubmission::where('user_id', $user->id)
            ->with(['version.questions', 'notes.user.roles'])
            ->findOrFail($id);

        // Check if already reviewed
        if ($submission->status === 'reviewed') {
            return redirect()->back()
                ->withErrors(['error' => 'Este formulário já foi revisado e não pode ser editado.']);
        }

        // Check if director has added notes
        $hasDirectorNotes = $submission->notes->some(function ($note) {
            return $note->user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);
        });

        if ($hasDirectorNotes) {
            return redirect()->back()
                ->withErrors(['error' => 'Não pode editar este formulário porque o diretor adicionou notas.']);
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
            try {
                $submission->load('version.questionSet');
                EmailNotificationService::send('post_training_followup_form_submitted', [
                    'submission_id' => $submission->id,
                    'user_name' => $user->name,
                ], $submission);
            } catch (\Exception $e) {
                // Log but don't throw - email notifications are best effort
                \Illuminate\Support\Facades\Log::warning('Failed to send post training followup form submitted notification: ' . $e->getMessage());
            }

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
        $this->checkAccess();
        $user = Auth::user();
        
        $submission = PostTrainingFormSubmission::where('user_id', $user->id)
            ->with(['notes.user.roles'])
            ->findOrFail($id);

        // Check if already reviewed
        if ($submission->status === 'reviewed') {
            return redirect()->back()
                ->withErrors(['error' => 'Este formulário já foi revisado e não pode ser editado.']);
        }

        // Check if director has added notes
        $hasDirectorNotes = $submission->notes->some(function ($note) {
            return $note->user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);
        });

        if ($hasDirectorNotes) {
            return redirect()->back()
                ->withErrors(['error' => 'Não pode editar este formulário porque o diretor adicionou notas.']);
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

    /**
     * Add a note to submission (user can add notes)
     */
    public function addNote(Request $request, $id)
    {
        $this->checkAccess();
        $user = Auth::user();
        
        $submission = PostTrainingFormSubmission::where('user_id', $user->id)
            ->findOrFail($id);

        $validated = $request->validate([
            'note' => 'required|string|max:5000',
        ]);

        $note = PostTrainingNote::create([
            'submission_id' => $submission->id,
            'user_id' => $user->id,
            'note' => $validated['note'],
        ]);

        return redirect()->back()
            ->with('success', 'Nota adicionada com sucesso.');
    }
}
