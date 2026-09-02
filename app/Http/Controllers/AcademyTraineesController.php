<?php

namespace App\Http\Controllers;

use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyConsultantContract;
use App\Models\User;
use App\Services\Academy\AcademyTraineeConversionService;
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

        // LF-100170 — contrato de consultor (minuta / entrega / decisão). Só a
        // Academia / CEO vê e decide; o formador não.
        $canReviewContract = $authUser->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);
        $contract = $canReviewContract
            ? AcademyConsultantContract::where('trainee_id', $trainee->id)
                ->with(['validator:id,name', 'rejecter:id,name'])
                ->first()
            : null;

        return Inertia::render('Academy/Trainees/Show', [
            'trainee' => $trainee,
            'canComplete' => $canComplete,
            'nextAgentCode' => $nextAgentCode,
            'videoProgress' => $this->buildVideoProgress($trainee),
            'contract' => $contract,
            'canReviewContract' => $canReviewContract,
        ]);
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

        // LF-100170: a conversão vive no serviço, partilhado com a validação da
        // assinatura do contrato (que é o caminho normal). Este endpoint fica
        // como via manual de recurso para formandos sem contrato no sistema.
        try {
            app(AcademyTraineeConversionService::class)->convert(
                $trainee,
                $request->target_role,
                $request->agent_code,
                $authUser
            );
        } catch (\RuntimeException $e) {
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Formação concluída com sucesso!');
    }
}
