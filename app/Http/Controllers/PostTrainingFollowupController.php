<?php

namespace App\Http\Controllers;

use App\Models\PostTrainingQuestionSet;
use App\Models\PostTrainingQuestionSetVersion;
use App\Models\PostTrainingQuestion;
use App\Models\PostTrainingFormSubmission;
use App\Models\PostTrainingFormAnswer;
use App\Models\User;
use App\Support\PostTrainingFollowupAccess;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class PostTrainingFollowupController extends Controller
{
    // LF-1710: as listas vivem em PostTrainingFollowupAccess, partilhadas com
    // o fornecedor «chamada dos 30 dias» do motor «Precisa de ti».
    private const ADMIN_ROLES = PostTrainingFollowupAccess::ADMIN_ROLES;

    private const VIEWER_ROLES = PostTrainingFollowupAccess::VIEWER_ROLES;

    /**
     * LF-100921 — the people on a submission, as the pages read them
     * (Index.jsx: user.name/email; ShowSubmission: filled_by.name, note.user.name).
     */
    private const SUBMISSION_PEOPLE = ['user:id,name,email', 'filledBy:id,name', 'notes.user:id,name'];

    /**
     * Roles with full write access (create/send/review/notes).
     */
    private function checkAdminAccess(): void
    {
        $user = Auth::user();

        if (!$user->hasAnyRole(self::ADMIN_ROLES)) {
            abort(403, 'Acesso negado. Apenas CEO, SuperAdmin ou Diretor de Academia podem aceder.');
        }
    }

    /**
     * Admins + commercial superiors of the trainee (read-only).
     */
    private function checkViewerAccess(): void
    {
        $user = Auth::user();

        if (!$user->hasAnyRole(array_merge(self::ADMIN_ROLES, self::VIEWER_ROLES))) {
            abort(403, 'Acesso negado.');
        }
    }

    /**
     * True for users with read-only access (commercial superiors who are not admins).
     */
    private function isViewer(): bool
    {
        $user = Auth::user();

        return !$user->hasAnyRole(self::ADMIN_ROLES)
            && $user->hasAnyRole(self::VIEWER_ROLES);
    }

    /**
     * Subordinate user IDs visible to a viewer. Admins get null (no scoping).
     */
    private function viewerSubordinateIds(): ?array
    {
        if (!$this->isViewer()) {
            return null;
        }

        return Auth::user()->getAllSubordinates()->pluck('id')->all();
    }


    /**
     * Display the main management page
     */
    public function index()
    {
        $this->checkViewerAccess();
        $isViewer = $this->isViewer();
        $subordinateIds = $this->viewerSubordinateIds();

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
        // LF-100921: only the columns the list reads. A whole User row carries IBAN,
        // NIF, CC and birth date (User::$hidden leaves them out on purpose), and
        // viewers would get them for subordinates, form fillers and note authors.
        $submissions = PostTrainingFormSubmission::with([...self::SUBMISSION_PEOPLE, 'version.questionSet', 'answers.question'])
            ->when($filterQuestionSetId, function ($query) use ($filterQuestionSetId) {
                $query->whereHas('version', function ($q) use ($filterQuestionSetId) {
                    $q->where('question_set_id', $filterQuestionSetId);
                });
            })
            ->when($isViewer, function ($query) use ($subordinateIds) {
                $query->whereIn('user_id', $subordinateIds);
            })
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        // Viewers don't get the Users tab — only the (filtered) Submissions tab.
        if ($isViewer) {
            return Inertia::render('PostTrainingFollowup/Index', [
                'questionSet' => $questionSetData,
                'submissions' => $submissions,
                'users' => [],
                'allQuestionSets' => $allQuestionSets,
                'selectedQuestionSetId' => $filterQuestionSetId ? (int) $filterQuestionSetId : null,
                'activeSetUserStatuses' => collect(),
                'initialTab' => 'submissions',
                'isViewer' => true,
            ]);
        }

        // Users tab: always scoped to the active set regardless of the submissions filter
        $activeSetUserStatuses = $questionSet
            ? PostTrainingFormSubmission::whereHas('version', function ($q) use ($questionSet) {
                    $q->where('question_set_id', $questionSet->id);
                })
                ->get(['user_id', 'status'])
                ->mapWithKeys(fn($s) => [$s->user_id => $s->status])
            : collect();

        // Only list users who are within the 30-day post-training window — the
        // form is pointless for anyone outside it, and listing them invites
        // accidental sends.
        $today = now()->startOfDay();
        $windowStart = $today->copy()->subDays(30);
        $users = User::role(PostTrainingFollowupAccess::FOLLOWED_ROLES)
            ->whereHas('academyTrainee', function ($q) use ($today, $windowStart) {
                $q->whereNotNull('training_end_date')
                  ->where('training_end_date', '<=', $today)
                  ->where('training_end_date', '>=', $windowStart);
            })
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
            'isViewer' => false,
        ]);
    }

    /**
     * Show the form to create/edit a question set
     */
    public function create()
    {
        $this->checkAdminAccess();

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
        $this->checkAdminAccess();
        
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
        $this->checkAdminAccess();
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
        $this->checkAdminAccess();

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
        $this->checkAdminAccess();
        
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
     * LF-262 — Show the "Registar Acompanhamento" form the Diretor(a) de Academia
     * fills in during a call to a consultor/DE (Adobe XD screens 08/05/09).
     *
     * Optional ?user_id preselects the person (used when launched from the
     * formando detail page).
     */
    public function recordCreate(Request $request)
    {
        $this->checkAdminAccess();

        $questionSet = PostTrainingQuestionSet::where('is_active', true)
            ->with(['activeVersion.questions' => fn ($q) => $q->orderBy('order')])
            ->first();

        if (!$questionSet || !$questionSet->activeVersion) {
            return redirect()->route('post-training-followup.create')
                ->with('error', 'Crie primeiro o conjunto de perguntas do formulário de acompanhamento.');
        }

        $users = User::role(PostTrainingFollowupAccess::FOLLOWED_ROLES)
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email]);

        return Inertia::render('PostTrainingFollowup/RecordForm', [
            'questionSet' => [
                'id' => $questionSet->id,
                'name' => $questionSet->name,
                'active_version' => [
                    'id' => $questionSet->activeVersion->id,
                    'version_number' => $questionSet->activeVersion->version_number,
                    'questions' => $questionSet->activeVersion->questions->map(fn ($q) => [
                        'id' => $q->id,
                        'question_text' => $q->question_text,
                        'order' => $q->order,
                    ])->values(),
                ],
            ],
            'users' => $users,
            'preselectedUserId' => $request->integer('user_id') ?: null,
        ]);
    }

    /**
     * LF-262 — Persist a DA-recorded acompanhamento.
     *
     * Mirrors the XD gate: "Atendeu?" SIM requires the full questionnaire, NÃO
     * short-circuits to a closed record with just the observações. The record is
     * stored as a normal submission (so it surfaces in the existing management,
     * formando detail and dashboard views) but marked filled_by the DA and
     * reviewed straight away.
     */
    public function recordStore(Request $request)
    {
        $this->checkAdminAccess();

        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'question_set_version_id' => 'required|exists:post_training_question_set_versions,id',
            'atendeu' => 'required|boolean',
            'consultor_nome' => 'nullable|string|max:255',
            'observacoes' => 'required|string',
            'answers' => 'nullable|array',
            'answers.*.question_id' => 'required_with:answers|exists:post_training_questions,id',
            'answers.*.answer_text' => 'nullable|string',
        ]);

        $atendeu = (bool) $validated['atendeu'];

        // When the person answered the call, the questionnaire must come through.
        if ($atendeu && empty(array_filter($validated['answers'] ?? [], fn ($a) => trim((string) ($a['answer_text'] ?? '')) !== ''))) {
            return redirect()->back()
                ->withErrors(['answers' => 'Preencha o questionário de acompanhamento.'])
                ->withInput();
        }

        $targetUser = User::findOrFail($validated['user_id']);
        if (!$targetUser->hasAnyRole(['Consultant', 'TeamDirector', 'JuniorDistrictDirector'])) {
            return redirect()->back()
                ->withErrors(['user_id' => 'O acompanhamento só pode ser registado para consultores ou diretores de equipa.'])
                ->withInput();
        }

        DB::beginTransaction();
        try {
            $submission = PostTrainingFormSubmission::create([
                'question_set_version_id' => $validated['question_set_version_id'],
                'user_id' => $validated['user_id'],
                'sent_by' => Auth::id(),
                'filled_by' => Auth::id(),
                'sent_at' => now(),
                'status' => 'reviewed',
                'atendeu' => $atendeu,
                'observacoes' => $validated['observacoes'],
                'consultor_nome' => $validated['consultor_nome'] ?? null,
                'submitted_at' => now(),
                'reviewed_at' => now(),
            ]);

            if ($atendeu) {
                foreach ($validated['answers'] ?? [] as $answer) {
                    if (trim((string) ($answer['answer_text'] ?? '')) === '') {
                        continue;
                    }
                    PostTrainingFormAnswer::create([
                        'submission_id' => $submission->id,
                        'question_id' => $answer['question_id'],
                        'answer_text' => $answer['answer_text'],
                    ]);
                }
            }

            DB::commit();

            return redirect()->route('post-training-followup.index', ['tab' => 'submissions'])
                ->with('success', 'Acompanhamento registado com sucesso.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()
                ->withErrors(['error' => 'Erro ao registar acompanhamento: ' . $e->getMessage()])
                ->withInput();
        }
    }

    /**
     * Get list of users (formandos + consultores + diretores de equipa + diretores de distrito júnior)
     */
    public function getUsers()
    {
        $this->checkAdminAccess();
        $users = User::role(PostTrainingFollowupAccess::FOLLOWED_ROLES)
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
        $this->checkAdminAccess();

        $query = PostTrainingFormSubmission::with([...self::SUBMISSION_PEOPLE, 'version.questionSet', 'answers.question']); // LF-100921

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
        $this->checkViewerAccess();

        $submission = PostTrainingFormSubmission::with([
            'user',
            'filledBy',
            'version.questionSet',
            'version.questions',
            'answers.question',
            'notes.user.roles'
        ])->findOrFail($id);

        $isViewer = $this->isViewer();
        if ($isViewer) {
            $subordinateIds = $this->viewerSubordinateIds();
            if (!in_array($submission->user_id, $subordinateIds, true)) {
                abort(403, 'Não tem permissão para aceder a esta submissão.');
            }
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
                'atendeu' => $submission->atendeu,
                'observacoes' => $submission->observacoes,
                'consultor_nome' => $submission->consultor_nome,
                'filled_by' => $submission->filledBy ? [
                    'id' => $submission->filledBy->id,
                    'name' => $submission->filledBy->name,
                ] : null,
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
            'isViewer' => $isViewer,
        ]);
    }

    /**
     * Close (deactivate) a question set so a new one can be created
     */
    public function closeQuestionSet($id)
    {
        $this->checkAdminAccess();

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
        $this->checkAdminAccess();

        $submission = PostTrainingFormSubmission::findOrFail($id);

        $submission->update([
            'status' => 'reviewed',
            'reviewed_at' => now(),
        ]);

        return redirect()->back()
            ->with('success', 'Submissão marcada como revisada.');
    }
}
