<?php

namespace App\Http\Controllers;

use App\Models\PostTrainingQuestionSet;
use App\Models\PostTrainingQuestionSetVersion;
use App\Models\PostTrainingQuestion;
use App\Models\PostTrainingFormSubmission;
use App\Models\User;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PostTrainingFollowupController extends Controller
{
    /**
     * Check if user has access (CEO, SuperAdmin, AcademyDirector)
     */
    private function checkUserAccess(): void
    {
        $user = Auth::user();

        if (!$user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector'])) {
            abort(403, 'Acesso negado. Apenas CEO, SuperAdmin ou Diretor de Academia podem aceder.');
        }
    }


    /**
     * Display the main management page
     */
    public function index()
    {
        $this->checkUserAccess();

        $questionSet = PostTrainingQuestionSet::where('is_active', true)
            ->with(['activeVersion.questions'])
            ->first();

        // Format question set for frontend
        $questionSetData = null;
        if ($questionSet && $questionSet->activeVersion) {
            $questionSetData = [
                'id' => $questionSet->id,
                'name' => $questionSet->name,
                'description' => $questionSet->description,
                'active_version' => [
                    'id' => $questionSet->activeVersion->id,
                    'version_number' => $questionSet->activeVersion->version_number,
                    'questions' => $questionSet->activeVersion->questions->map(function ($q) {
                        return [
                            'id' => $q->id,
                            'question_text' => $q->question_text,
                            'order' => $q->order,
                        ];
                    }),
                ],
            ];
        }

        // All question sets for the filter dropdown
        $allQuestionSets = PostTrainingQuestionSet::orderBy('created_at', 'desc')
            ->get(['id', 'name', 'is_active']);

        // Submissions tab: filterable by any question set, defaults to the active one
        $filterQuestionSetId = request('question_set_id', $questionSet?->id);
        $submissions = PostTrainingFormSubmission::with(['user', 'version.questionSet', 'answers.question', 'notes.user'])
            ->when($filterQuestionSetId, function ($query) use ($filterQuestionSetId) {
                $query->whereHas('version', function ($q) use ($filterQuestionSetId) {
                    $q->where('question_set_id', $filterQuestionSetId);
                });
            })
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        // Users tab: always scoped to the active set regardless of the submissions filter
        $activeSetUserStatuses = $questionSet
            ? PostTrainingFormSubmission::whereHas('version', function ($q) use ($questionSet) {
                    $q->where('question_set_id', $questionSet->id);
                })
                ->get(['user_id', 'status'])
                ->mapWithKeys(fn($s) => [$s->user_id => $s->status])
            : collect();

        $users = User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector'])
            ->with(['roles'])
            ->orderBy('name')
            ->get()
            ->map(function ($user) {
                $role = $user->roles->first();
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role->display_name ?? '',
                    'role_name' => $role->name ?? '',
                ];
            });

        return Inertia::render('PostTrainingFollowup/Index', [
            'questionSet' => $questionSetData,
            'submissions' => $submissions,
            'users' => $users,
            'allQuestionSets' => $allQuestionSets,
            'selectedQuestionSetId' => $filterQuestionSetId ? (int) $filterQuestionSetId : null,
            'activeSetUserStatuses' => $activeSetUserStatuses,
            'initialTab' => request('tab', 'users'),
        ]);
    }

    /**
     * Show the form to create/edit a question set
     */
    public function create()
    {
        $this->checkUserAccess();

        $questionSet = PostTrainingQuestionSet::where('is_active', true)
            ->with(['activeVersion.questions'])
            ->first();

        // Format question set for frontend
        $questionSetData = null;
        if ($questionSet && $questionSet->activeVersion) {
            $questionSetData = [
                'id' => $questionSet->id,
                'name' => $questionSet->name,
                'description' => $questionSet->description,
                'active_version' => [
                    'id' => $questionSet->activeVersion->id,
                    'version_number' => $questionSet->activeVersion->version_number,
                    'questions' => $questionSet->activeVersion->questions->map(function ($q) {
                        return [
                            'id' => $q->id,
                            'question_text' => $q->question_text,
                            'order' => $q->order,
                        ];
                    }),
                ],
            ];
        }

        return Inertia::render('PostTrainingFollowup/QuestionSetForm', [
            'questionSet' => $questionSetData,
        ]);
    }

    /**
     * Store a new question set or version
     */
    public function store(Request $request)
    {
        $this->checkUserAccess();
        
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'questions' => 'required|array|min:1',
            'questions.*.question_text' => 'required|string',
            'questions.*.order' => 'required|integer|min:0',
        ]);

        DB::beginTransaction();
        try {
            $questionSet = PostTrainingQuestionSet::where('is_active', true)->first();

            if (!$questionSet) {
                // Deactivate any existing question sets
                PostTrainingQuestionSet::query()->update(['is_active' => false]);

                $questionSet = PostTrainingQuestionSet::create([
                    'name' => $validated['name'],
                    'description' => $validated['description'] ?? null,
                    'is_active' => true,
                    'created_by' => Auth::id(),
                ]);
            } else {
                // Update existing question set
                $questionSet->update([
                    'name' => $validated['name'],
                    'description' => $validated['description'] ?? null,
                ]);
            }

            // Deactivate old versions
            PostTrainingQuestionSetVersion::where('question_set_id', $questionSet->id)
                ->update(['is_active' => false]);

            // Get next version number
            $lastVersion = PostTrainingQuestionSetVersion::where('question_set_id', $questionSet->id)
                ->orderBy('version_number', 'desc')
                ->first();
            $versionNumber = $lastVersion ? $lastVersion->version_number + 1 : 1;

            // Create new version
            $version = PostTrainingQuestionSetVersion::create([
                'question_set_id' => $questionSet->id,
                'version_number' => $versionNumber,
                'is_active' => true,
                'created_by' => Auth::id(),
            ]);

            // Create questions
            foreach ($validated['questions'] as $questionData) {
                PostTrainingQuestion::create([
                    'question_set_version_id' => $version->id,
                    'question_text' => $questionData['question_text'],
                    'order' => $questionData['order'],
                ]);
            }

            DB::commit();

            return redirect()->route('post-training-followup.index')
                ->with('success', 'Conjunto de perguntas criado/atualizado com sucesso.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                ->withErrors(['error' => 'Erro ao criar conjunto de perguntas: ' . $e->getMessage()]);
        }
    }

    /**
     * Show a specific question set
     */
    public function show($id)
    {
        $this->checkUserAccess();
        $questionSet = PostTrainingQuestionSet::with(['activeVersion.questions'])
            ->findOrFail($id);

        // Format question set for frontend
        $questionSetData = null;
        if ($questionSet && $questionSet->activeVersion) {
            $questionSetData = [
                'id' => $questionSet->id,
                'name' => $questionSet->name,
                'description' => $questionSet->description,
                'active_version' => [
                    'id' => $questionSet->activeVersion->id,
                    'version_number' => $questionSet->activeVersion->version_number,
                    'questions' => $questionSet->activeVersion->questions->map(function ($q) {
                        return [
                            'id' => $q->id,
                            'question_text' => $q->question_text,
                            'order' => $q->order,
                        ];
                    }),
                ],
            ];
        }

        return Inertia::render('PostTrainingFollowup/QuestionSetForm', [
            'questionSet' => $questionSetData,
        ]);
    }

    /**
     * Update a question set
     */
    public function update(Request $request, $id)
    {
        $this->checkUserAccess();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'questions' => 'required|array|min:1',
            'questions.*.question_text' => 'required|string',
            'questions.*.order' => 'required|integer|min:0',
        ]);

        // This will create a new version (same as store)
        return $this->store($request);
    }

    /**
     * Send forms to users
     */
    public function sendForm(Request $request)
    {
        $this->checkUserAccess();
        
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'required|exists:users,id',
            'question_set_version_id' => 'required|exists:post_training_question_set_versions,id',
        ]);

        $version = PostTrainingQuestionSetVersion::with('questionSet')
            ->findOrFail($validated['question_set_version_id']);

        DB::beginTransaction();
        try {
            $sentCount = 0;
            $skippedCount = 0;
            foreach ($validated['user_ids'] as $userId) {
                // Check if user has Consultant, Trainee, TeamDirector, or JuniorDistrictDirector role
                $user = User::findOrFail($userId);
                if (!$user->hasAnyRole(['Consultant', 'TeamDirector', 'JuniorDistrictDirector'])) {
                    continue;
                }

                // Skip users who already have a submission for this question set version
                $existingSubmission = PostTrainingFormSubmission::where('user_id', $userId)
                    ->where('question_set_version_id', $validated['question_set_version_id'])
                    ->exists();

                if ($existingSubmission) {
                    $skippedCount++;
                    continue;
                }

                // Create submission
                $submission = PostTrainingFormSubmission::create([
                    'question_set_version_id' => $validated['question_set_version_id'],
                    'user_id' => $userId,
                    'sent_by' => Auth::id(),
                    'sent_at' => now(),
                    'status' => 'sent',
                ]);

                // Send notification via service (respects email settings)
                try {
                    EmailNotificationService::send('post_training_followup_form_sent', [
                        'submission_id' => $submission->id,
                    ], $submission);
                } catch (\Exception $e) {
                    // Log but don't throw - email notifications are best effort
                    \Illuminate\Support\Facades\Log::warning('Failed to send post training followup form sent notification: ' . $e->getMessage());
                }

                $sentCount++;
            }

            DB::commit();

            $message = "Formulários enviados com sucesso para {$sentCount} utilizador(es).";
            if ($skippedCount > 0) {
                $message .= " {$skippedCount} utilizador(es) ignorado(s) por já terem recebido o formulário.";
            }

            return redirect()->back()->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                ->with('error', 'Erro ao enviar formulários: ' . $e->getMessage());
        }
    }

    /**
     * Get list of users (formandos + consultores + diretores de equipa + diretores de distrito júnior)
     */
    public function getUsers()
    {
        $this->checkUserAccess();
        $users = User::role(['Consultant', 'TeamDirector', 'JuniorDistrictDirector'])
            ->with(['roles'])
            ->orderBy('name')
            ->get()
            ->map(function ($user) {
                $role = $user->roles->first();
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role->display_name ?? '',
                    'role_name' => $role->name ?? '',
                ];
            });

        return response()->json($users);
    }

    /**
     * Get submissions with filters
     */
    public function getSubmissions(Request $request)
    {
        $this->checkUserAccess();

        $query = PostTrainingFormSubmission::with(['user', 'version.questionSet', 'answers.question', 'notes.user']);

        // Apply filters
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        if ($request->has('user_id') && $request->user_id) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->has('date_from') && $request->date_from) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->has('date_to') && $request->date_to) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $submissions = $query->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json($submissions);
    }

    /**
     * Show submission details with answers
     */
    public function showSubmission($id)
    {
        $this->checkUserAccess();

        $submission = PostTrainingFormSubmission::with([
            'user',
            'version.questionSet',
            'version.questions',
            'answers.question',
            'notes.user.roles'
        ])->findOrFail($id);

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
        })->sortBy('order')->values();

        return Inertia::render('PostTrainingFollowup/ShowSubmission', [
            'submission' => [
                'id' => $submission->id,
                'status' => $submission->status,
                'sent_at' => $submission->sent_at?->toISOString(),
                'submitted_at' => $submission->submitted_at?->toISOString(),
                'user' => [
                    'id' => $submission->user->id,
                    'name' => $submission->user->name,
                    'email' => $submission->user->email,
                ],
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
            'notes' => $submission->notes->map(function ($note) {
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
            }),
        ]);
    }

    /**
     * Close (deactivate) a question set so a new one can be created
     */
    public function closeQuestionSet($id)
    {
        $this->checkUserAccess();

        $questionSet = PostTrainingQuestionSet::findOrFail($id);
        $questionSet->update(['is_active' => false]);

        return redirect()->route('post-training-followup.index')
            ->with('success', 'Conjunto de perguntas fechado. Pode agora criar um novo conjunto.');
    }

    /**
     * Mark submission as reviewed
     */
    public function markAsReviewed($id)
    {
        $this->checkUserAccess();

        $submission = PostTrainingFormSubmission::findOrFail($id);

        $submission->update([
            'status' => 'reviewed',
            'reviewed_at' => now(),
        ]);

        return redirect()->back()
            ->with('success', 'Submissão marcada como revisada.');
    }
}
