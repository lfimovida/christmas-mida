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
     * Check if user has access (has AcademyDirector or MarketingDirector role)
     */
    private function checkUserAccess(): void
    {
        $user = Auth::user();
        
        // Check if user has any of the required roles
        if (!$user->hasAnyRole(['AcademyDirector', 'MarketingDirector'])) {
            abort(403, 'Acesso negado. Apenas Diretores de Academia ou Marketing podem aceder.');
        }
    }

    /**
     * Get the allowed question set type based on user role
     */
    private function getAllowedType(): string
    {
        $user = Auth::user();
        if ($user->hasRole('AcademyDirector')) {
            return 'academy';
        } elseif ($user->hasRole('MarketingDirector')) {
            return 'marketing';
        }
        
        abort(403, 'Acesso negado. Apenas Diretores de Academia ou Marketing podem aceder.');
    }

    /**
     * Check if user has access to a question set
     */
    private function checkAccess(PostTrainingQuestionSet $questionSet): void
    {
        $allowedType = $this->getAllowedType();
        if ($questionSet->type !== $allowedType) {
            abort(403, 'Acesso negado a este conjunto de perguntas.');
        }
    }

    /**
     * Display the main management page
     */
    public function index()
    {
        $this->checkUserAccess();
        $allowedType = $this->getAllowedType();
        
        // Get the active question set for this type
        $questionSet = PostTrainingQuestionSet::forType($allowedType)
            ->where('is_active', true)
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

        // Get submissions filtered by type
        $submissions = PostTrainingFormSubmission::forQuestionSetType($allowedType)
            ->with(['user', 'version.questionSet', 'answers.question', 'notes.user'])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        // Get list of users (Consultants, Trainees, Team Directors, and Junior District Directors) for sending forms
        $users = User::role(['Consultant', 'Trainee', 'TeamDirector', 'JuniorDistrictDirector'])
            ->with(['roles', 'academyTrainee.currentClass'])
            ->orderBy('name')
            ->get()
            ->map(function ($user) {
                $role = $user->roles->first();
                $turmaStatus = null;
                
                // Get turma status for trainees
                if ($role && $role->name === 'Trainee' && $user->academyTrainee) {
                    $turmaStatus = $user->academyTrainee->currentClass?->status ?? null;
                }
                
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role->display_name ?? '',
                    'role_name' => $role->name ?? '',
                    'turma_status' => $turmaStatus,
                ];
            });

        return Inertia::render('PostTrainingFollowup/Index', [
            'questionSet' => $questionSetData,
            'submissions' => $submissions,
            'users' => $users,
            'type' => $allowedType,
        ]);
    }

    /**
     * Show the form to create/edit a question set
     */
    public function create()
    {
        $this->checkUserAccess();
        $allowedType = $this->getAllowedType();
        
        // Get existing active question set if any
        $questionSet = PostTrainingQuestionSet::forType($allowedType)
            ->where('is_active', true)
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
            'type' => $allowedType,
        ]);
    }

    /**
     * Store a new question set or version
     */
    public function store(Request $request)
    {
        $this->checkUserAccess();
        $allowedType = $this->getAllowedType();
        
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'questions' => 'required|array|min:1',
            'questions.*.question_text' => 'required|string',
            'questions.*.order' => 'required|integer|min:0',
        ]);

        DB::beginTransaction();
        try {
            // Get or create question set for this type
            $questionSet = PostTrainingQuestionSet::forType($allowedType)
                ->where('is_active', true)
                ->first();

            if (!$questionSet) {
                // Deactivate any existing question sets of this type
                PostTrainingQuestionSet::forType($allowedType)->update(['is_active' => false]);
                
                // Create new question set
                $questionSet = PostTrainingQuestionSet::create([
                    'type' => $allowedType,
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
        
        $this->checkAccess($questionSet);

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
            'type' => $questionSet->type,
        ]);
    }

    /**
     * Update a question set
     */
    public function update(Request $request, $id)
    {
        $this->checkUserAccess();
        $questionSet = PostTrainingQuestionSet::findOrFail($id);
        $this->checkAccess($questionSet);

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
        $allowedType = $this->getAllowedType();
        
        $validated = $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'required|exists:users,id',
            'question_set_version_id' => 'required|exists:post_training_question_set_versions,id',
        ]);

        // Verify the version belongs to the director's type
        $version = PostTrainingQuestionSetVersion::with('questionSet')
            ->findOrFail($validated['question_set_version_id']);
        
        if ($version->questionSet->type !== $allowedType) {
            abort(403, 'Acesso negado a esta versão de perguntas.');
        }

        DB::beginTransaction();
        try {
            $sentCount = 0;
            foreach ($validated['user_ids'] as $userId) {
                // Check if user has Consultant, Trainee, TeamDirector, or JuniorDistrictDirector role
                $user = User::findOrFail($userId);
                if (!$user->hasAnyRole(['Consultant', 'Trainee', 'TeamDirector', 'JuniorDistrictDirector'])) {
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
                        'question_set_type' => $allowedType,
                    ], $submission);
                } catch (\Exception $e) {
                    // Log but don't throw - email notifications are best effort
                    \Illuminate\Support\Facades\Log::warning('Failed to send post training followup form sent notification: ' . $e->getMessage());
                }

                $sentCount++;
            }

            DB::commit();

            return redirect()->back()
                ->with('success', "Formulários enviados com sucesso para {$sentCount} utilizador(es).");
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
        $users = User::role(['Consultant', 'Trainee', 'TeamDirector', 'JuniorDistrictDirector'])
            ->with(['roles', 'academyTrainee.currentClass'])
            ->orderBy('name')
            ->get()
            ->map(function ($user) {
                $role = $user->roles->first();
                $turmaStatus = null;
                
                // Get turma status for trainees
                if ($role && $role->name === 'Trainee' && $user->academyTrainee) {
                    $turmaStatus = $user->academyTrainee->currentClass?->status ?? null;
                }
                
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $role->display_name ?? '',
                    'role_name' => $role->name ?? '',
                    'turma_status' => $turmaStatus,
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
        $allowedType = $this->getAllowedType();
        
        $query = PostTrainingFormSubmission::forQuestionSetType($allowedType)
            ->with(['user', 'version.questionSet', 'answers.question', 'notes.user']);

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
        $allowedType = $this->getAllowedType();
        
        $submission = PostTrainingFormSubmission::with([
            'user',
            'version.questionSet',
            'version.questions',
            'answers.question',
            'notes.user.roles'
        ])->findOrFail($id);
        
        if ($submission->version->questionSet->type !== $allowedType) {
            abort(403, 'Acesso negado a esta submissão.');
        }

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
                    'type' => $submission->version->questionSet->type,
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
                    'is_director' => $note->user->hasAnyRole(['AcademyDirector', 'MarketingDirector']),
                    'created_at' => $note->created_at->toISOString(),
                ];
            }),
        ]);
    }

    /**
     * Mark submission as reviewed
     */
    public function markAsReviewed($id)
    {
        $this->checkUserAccess();
        $allowedType = $this->getAllowedType();
        
        $submission = PostTrainingFormSubmission::with('version.questionSet')
            ->findOrFail($id);
        
        if ($submission->version->questionSet->type !== $allowedType) {
            abort(403, 'Acesso negado a esta submissão.');
        }

        $submission->update([
            'status' => 'reviewed',
            'reviewed_at' => now(),
        ]);

        return redirect()->back()
            ->with('success', 'Submissão marcada como revisada.');
    }
}
