<?php

namespace App\Http\Controllers;

use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\RoleHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AcademyTraineesController extends Controller
{
    public function index(Request $request)
    {
        $query = AcademyTrainee::with(['candidate', 'user']);

        // Filter by status
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        // Filter by class (turma)
        if ($request->has('class_id') && $request->class_id) {
            $query->whereHas('enrollments', function ($q) use ($request) {
                $q->where('class_id', $request->class_id);
            });
        }

        // Search by name or email
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('candidate', function ($c) use ($search) {
                    $c->where('nome_completo', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                })
                ->orWhereHas('user', function ($u) use ($search) {
                    $u->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            });
        }

        $trainees = $query->orderBy('registration_date', 'desc')->get();

        $classes = AcademyClass::orderBy('start_date', 'desc')
            ->get(['id', 'nome', 'start_date']);

        return Inertia::render('Academy/Trainees/Index', [
            'trainees' => $trainees,
            'classes' => $classes,
            'filters' => $request->only(['status', 'search', 'class_id']),
        ]);
    }

    /**
     * Trainer index - only shows trainees enrolled in classes where this trainer is assigned
     */
    public function trainerIndex(Request $request)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Auto-create AcademyTrainer record if user has Trainer role but no record exists
        $userRole = $user->roles->first()?->name;
        if (!$trainer && $userRole === 'Trainer') {
            $trainer = AcademyTrainer::create([
                'user_id' => $user->id,
                'is_active' => true,
            ]);
        }

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        // Get classes where this trainer is assigned
        $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id')->toArray();

        // Get trainees enrolled in trainer's classes
        $query = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->whereIn('class_id', $trainerClassIds);
        })->with(['candidate', 'user']);

        // Filter by status
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        // Search by name or email
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('candidate', function ($c) use ($search) {
                    $c->where('nome_completo', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                })
                ->orWhereHas('user', function ($u) use ($search) {
                    $u->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            });
        }

        $trainees = $query->orderBy('registration_date', 'desc')->get();

        return Inertia::render('Academy/Trainees/Index', [
            'trainees' => $trainees,
            'filters' => $request->only(['status', 'search']),
            'isTrainer' => true,
        ]);
    }

    public function show($id)
    {
        $user = Auth::user();
        $userRole = $user->roles->first()?->name;

        // Check if user is a trainer (not AcademyDirector or other admin roles)
        $isTrainer = $userRole === 'Trainer';

        if ($isTrainer) {
            // For trainers, verify they can view this trainee
            $trainer = AcademyTrainer::where('user_id', $user->id)->first();

            if (!$trainer) {
                return redirect()->route('homepage')->with('error', 'Não é formador.');
            }

            // Get classes where this trainer is assigned
            $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id')->toArray();

            // Check if trainee is enrolled in any of the trainer's classes
            $trainee = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
                $q->whereIn('class_id', $trainerClassIds);
            })
            ->with([
                'candidate',
                'user',
                'enrollments.academyClass',
                'enrollments.evaluations.module',
                'quizAttempts.quiz.module',
                'quizAttempts.quiz.sections' => function($query) {
                    $query->orderBy('ordem');
                },
                'quizAttempts.quiz.questions.section' => function($query) {
                    $query->orderBy('ordem');
                }
            ])
            ->find($id);

            if (!$trainee) {
                return redirect()->route('academy.trainer.trainees.index')->with('error', 'Não tem permissão para ver este formando.');
            }
        } else {
            // For AcademyDirector and other admin roles, allow viewing any trainee
            $trainee = AcademyTrainee::with([
                'candidate',
                'user',
                'enrollments.academyClass',
                'enrollments.evaluations.module',
                'quizAttempts.quiz.module',
                'quizAttempts.quiz.sections' => function($query) {
                    $query->orderBy('ordem');
                },
                'quizAttempts.quiz.questions.section' => function($query) {
                    $query->orderBy('ordem');
                }
            ])->findOrFail($id);
        }

        $authUser = Auth::user();
        $canComplete = $authUser->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector'])
            && $trainee->status === 'in_training';

        // Compute the next agent_code suggestion (max existing + 1)
        $lastAgentCode = User::whereNotNull('agent_code')
            ->selectRaw('MAX(CAST(agent_code AS UNSIGNED)) as max_code')
            ->value('max_code');
        $nextAgentCode = $lastAgentCode ? (string) ((int) $lastAgentCode + 1) : '1';

        // LF-262 — surface the Formulário de Acompanhamento records on the
        // formando detail. DA-facing only; trainers don't see call records.
        $canSeeAcompanhamentos = $authUser->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);

        return Inertia::render('Academy/Trainees/Show', [
            'trainee' => $trainee,
            'canComplete' => $canComplete,
            'nextAgentCode' => $nextAgentCode,
            'videoProgress' => $this->buildVideoProgress($trainee),
            'canManageAcompanhamentos' => $canSeeAcompanhamentos,
            'acompanhamentos' => $canSeeAcompanhamentos
                ? $this->acompanhamentosFor($trainee)
                : [],
        ]);
    }

    /**
     * LF-262 — Formulário de Acompanhamento records for this trainee's user,
     * newest first. Returns [] when the trainee is not linked to a user yet.
     */
    private function acompanhamentosFor(AcademyTrainee $trainee): array
    {
        if (!$trainee->user_id) {
            return [];
        }

        return \App\Models\PostTrainingFormSubmission::where('user_id', $trainee->user_id)
            ->with(['filledBy', 'answers'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($s) => [
                'id' => $s->id,
                'status' => $s->status,
                'atendeu' => $s->atendeu,
                'observacoes' => $s->observacoes,
                'answers_count' => $s->answers->count(),
                'filled_by' => $s->filledBy?->name,
                'created_at' => $s->created_at?->toISOString(),
            ])
            ->all();
    }

    /**
     * Progresso de vídeos do formando por módulo (para o formador/admin ver se
     * completou). Usa os módulos do tipo correspondente ao perfil do formando.
     */
    private function buildVideoProgress(AcademyTrainee $trainee): array
    {
        $tipo = \App\Models\AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);

        $query = \App\Models\AcademyModule::where('is_active', true)->with('videos');
        if ($tipo) {
            $query->where('tipo', $tipo);
        }
        $modules = $query->orderBy('ordem')->get();

        $progress = \App\Models\AcademyVideoProgress::where('user_id', $trainee->user_id)
            ->get()
            ->keyBy('video_id');

        return $modules->map(function ($module) use ($progress) {
            $videos = $module->videos->map(function ($v) use ($progress) {
                $p = $progress->get($v->id);
                return [
                    'id' => $v->id,
                    'titulo' => $v->titulo ?: $v->original_name,
                    'completed' => $p?->completed_at !== null,
                    'completed_at' => $p?->completed_at?->toISOString(),
                ];
            });
            $total = $videos->count();
            $done = $videos->where('completed', true)->count();

            return [
                'id' => $module->id,
                'nome' => $module->nome,
                'total_videos' => $total,
                'completed_videos' => $done,
                'is_completed' => $total > 0 && $done === $total,
                'videos' => $videos->values(),
            ];
        })->values()->all();
    }

    public function myProgress()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)
            ->with([
                'candidate',
                'enrollments.academyClass',
                'enrollments.evaluations.module',
                'quizAttempts.quiz.module',
                'quizAttempts.quiz.sections' => function($query) {
                    $query->orderBy('ordem');
                },
                'quizAttempts.quiz.questions.section' => function($query) {
                    $query->orderBy('ordem');
                }
            ])
            ->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        return Inertia::render('Academy/Trainee/Progress', [
            'trainee' => $trainee,
        ]);
    }

    public function complete(Request $request, $id)
    {
        $authUser = Auth::user();

        if (!$authUser->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector'])) {
            abort(403);
        }

        $trainee = AcademyTrainee::with('candidate', 'user')->findOrFail($id);

        if (in_array($trainee->status, ['completed', 'failed'])) {
            return redirect()->back()->withErrors(['error' => 'Este formando já concluiu ou reprovou a formação.']);
        }

        $request->validate([
            'target_role' => 'required|in:Consultant,TeamDirector,JuniorDistrictDirector',
            'agent_code'  => ['required', 'string', 'max:50', Rule::unique('users', 'agent_code')->ignore($trainee->user_id)],
        ], [
            'agent_code.required' => 'O código de agente é obrigatório.',
            'agent_code.unique'   => 'Este código de agente já está atribuído a outro utilizador.',
            'agent_code.max'      => 'O código de agente não pode ter mais de 50 caracteres.',
        ]);

        $targetRole = $request->target_role;
        $today = Carbon::now()->format('Y-m-d');

        // 1. Update trainee status and end date
        $trainee->update(['status' => 'completed', 'training_end_date' => $today]);

        // 2. Update linked candidate status
        if ($trainee->candidate) {
            $trainee->candidate->update(['status' => 'completed']);
        }

        // 3. Close current RoleHistory entry (or backfill a missing Trainee entry)
        $currentRH = RoleHistory::where('user_id', $trainee->user_id)->whereNull('end_date')->first();
        if ($currentRH) {
            $currentRH->update(['end_date' => $today]);
        } else {
            // No open RoleHistory found — trainee was likely created before role_history table existed.
            // Backfill the Trainee entry using registration_date or training_start_date as start_date.
            $traineeStartDate = $trainee->training_start_date
                ?? $trainee->registration_date
                ?? $trainee->created_at?->format('Y-m-d')
                ?? $today;

            RoleHistory::create([
                'user_id'            => $trainee->user_id,
                'role_name'          => 'Trainee',
                'start_date'         => $traineeStartDate,
                'end_date'           => $today,
                'changed_by_user_id' => $authUser->id,
                'notes'              => 'Entrada retroativa como formando na Academia.',
            ]);
        }

        // 4. Create new RoleHistory entry for target role
        RoleHistory::create([
            'user_id'            => $trainee->user_id,
            'role_name'          => $targetRole,
            'start_date'         => $today,
            'end_date'           => null,
            'changed_by_user_id' => $authUser->id,
            'notes'              => 'Transição após conclusão da formação na Academia.',
        ]);

        // 5. Set the agent_code on the user
        $trainee->user->update(['agent_code' => $request->agent_code]);

        // 6. Sync Spatie role
        $trainee->user->syncRoles([$targetRole]);

        return redirect()->back()->with('success', 'Formação concluída com sucesso!');
    }
}
