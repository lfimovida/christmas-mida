<?php

namespace App\Http\Controllers;

use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyConsultantContract;
use App\Models\User;
use App\Services\Academy\AcademyConsultantContractService;
use App\Services\Academy\AcademyTraineeConversionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AcademyTraineesController extends Controller
{
    public function index(Request $request)
    {
        // LF-100410 — a lista mostra só nome e email (antes: registo inteiro).
        $query = AcademyTrainee::with(['candidate:id,nome_completo,email', 'user:id,name,email']);

        // Filter by status
        if ($request->has('status') && $request->status) {
            $query->where('status', $request->status);
        }

        // Filter by class (turma)
        if ($request->has('class_id') && $request->class_id) {
            $query->whereHas('enrollments', function ($q) use ($request) {
                $q->active()->where('class_id', $request->class_id);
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

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        // Get classes where this trainer is assigned
        $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id')->toArray();

        // Get trainees enrolled in trainer's classes
        $query = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->active()->whereIn('class_id', $trainerClassIds);
        })->with(['candidate:id,nome_completo,email', 'user:id,name,email']);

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

        // Check if user is a trainer (not AcademyDirector or other admin roles).
        // LF-100410 — pelo papel (hasRole), não pelo primeiro da lista: um
        // formador com outro papel à frente saltava a verificação da turma.
        $isTrainer = $user->hasRole('Trainer')
            && !$user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin']);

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
                $q->active()->whereIn('class_id', $trainerClassIds);
            })
            ->with([
                // LF-100410 — só o que a ficha mostra (antes: NIF, CC, morada, IBAN…).
                'candidate:id,nome_completo,email,cargo_pretendido',
                'user:id,name,email,agent_code',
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
                // LF-100410 — só o que a ficha mostra (antes: NIF, CC, morada, IBAN…).
                'candidate:id,nome_completo,email,cargo_pretendido',
                'user:id,name,email,agent_code',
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
        // LF-100652 — o que o revisor viu: o Validar devolve-o e o servidor recusa se mudou.
        $contract?->setAttribute('review_token', $contract->reviewToken());
        // LF-262 — surface the Formulário de Acompanhamento records on the
        // formando detail. DA-facing only; trainers don't see call records.
        $canSeeAcompanhamentos = $authUser->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);

        return Inertia::render('Academy/Trainees/Show', [
            'trainee' => $trainee,
            'canComplete' => $canComplete,
            'nextAgentCode' => $nextAgentCode,
            'videoProgress' => $this->buildVideoProgress($trainee),
            'contract' => $contract,
            'canReviewContract' => $canReviewContract,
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

    /**
     * "O Meu Progresso" (Área do Formando) — progresso por formação/módulo:
     * vídeos vistos (academy_video_progress) + resultados dos testes
     * (quiz attempts avaliados).
     *
     * Cálculo do progresso:
     * - vídeos: % = vídeos concluídos / total de vídeos do módulo;
     * - testes: por quiz do módulo, conta a melhor tentativa avaliada (score
     *   0-100); a componente do módulo é a média dessas melhores notas;
     * - % do módulo = média das componentes existentes (só vídeos, só testes,
     *   ou média das duas quando ambas existem);
     * - % global da formação = média dos módulos com conteúdo.
     */
    public function myProgress()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)
            ->with([
                'candidate',
                'enrollments.academyClass',
                'quizAttempts.quiz.module',
            ])
            ->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        $tipo = \App\Models\AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);

        $query = \App\Models\AcademyModule::where('is_active', true)->with(['videos', 'quizzes']);
        if ($tipo) {
            $query->where('tipo', $tipo);
        }
        $modules = $query->orderBy('ordem')->get();

        // LF-10 — o progresso só conta a partir do momento em que o formando está
        // inscrito numa turma E a formação arrancou. Sem este corte, vídeos vistos
        // ANTES da inscrição (como candidato ou numa turma anterior) faziam uma
        // turma nova aparecer 100% concluída antes de a formação começar. O corte
        // é a data mais tardia entre a inscrição e o início da turma ATIVA; sem
        // inscrição ativa mantém-se o histórico completo (não esconde progresso
        // legítimo de quem já concluiu uma formação).
        $activeEnrollment = $trainee->enrollments
            ->where('status', 'enrolled')
            ->sortByDesc('enrollment_date')
            ->first();
        $progressSince = null;
        if ($activeEnrollment) {
            $dates = array_filter([
                $activeEnrollment->enrollment_date ? \Carbon\Carbon::parse($activeEnrollment->enrollment_date) : null,
                $activeEnrollment->academyClass?->start_date ? \Carbon\Carbon::parse($activeEnrollment->academyClass->start_date) : null,
            ]);
            $progressSince = empty($dates) ? null : max($dates);
        }

        $progressQuery = \App\Models\AcademyVideoProgress::where('user_id', $user->id);
        if ($progressSince !== null) {
            // Só os vídeos concluídos a partir do arranque da formação.
            $progressQuery->where('completed_at', '>=', $progressSince);
        }
        $progress = $progressQuery->get()->keyBy('video_id');

        $attempts = $trainee->quizAttempts;

        $modulesPayload = $modules->map(function ($module) use ($progress, $attempts, $progressSince) {
            $totalVideos = $module->videos->count();
            $doneVideos = $module->videos
                ->filter(fn ($v) => $progress->get($v->id)?->completed_at !== null)
                ->count();
            $videoPct = $totalVideos > 0 ? round($doneVideos / $totalVideos * 100) : null;

            // Melhor tentativa avaliada por quiz deste módulo. LF-10 — testes
            // concluídos antes do arranque da formação não contam para o progresso.
            $moduleAttempts = $attempts->filter(function ($a) use ($module, $progressSince) {
                if ($a->quiz?->module_id !== $module->id) {
                    return false;
                }
                return $progressSince === null
                    || ($a->completed_at !== null && $a->completed_at->gte($progressSince));
            });
            $bestByQuiz = $moduleAttempts
                ->where('status', 'graded')
                ->filter(fn ($a) => $a->score !== null)
                ->groupBy('quiz_id')
                ->map(fn ($group) => $group->max(fn ($a) => (float) $a->score));
            $quizPct = $bestByQuiz->isNotEmpty() ? round($bestByQuiz->avg()) : null;

            $components = array_values(array_filter([$videoPct, $quizPct], fn ($v) => $v !== null));
            $modulePct = count($components) > 0 ? (int) round(array_sum($components) / count($components)) : null;

            return [
                'id' => $module->id,
                'nome' => $module->nome,
                'descricao' => $module->descricao,
                'total_videos' => $totalVideos,
                'completed_videos' => $doneVideos,
                'video_pct' => $videoPct,
                'quiz_pct' => $quizPct,
                'quizzes_avaliados' => $bestByQuiz->count(),
                'pct' => $modulePct,
                'is_completed' => $modulePct === 100,
            ];
        })->values();

        $withContent = $modulesPayload->filter(fn ($m) => $m['pct'] !== null);
        $overallPct = $withContent->isNotEmpty() ? (int) round($withContent->avg('pct')) : 0;

        $cargo = trim((string) $trainee->candidate?->cargo_pretendido);

        // Testes realizados (para a secção "Testes de Avaliação Realizados").
        $attemptsPayload = $attempts
            ->sortByDesc('started_at')
            ->map(fn ($a) => [
                'id' => $a->id,
                'quiz_titulo' => $a->quiz?->titulo,
                'module_nome' => $a->quiz?->module?->nome,
                'status' => $a->status,
                'score' => $a->score !== null ? (float) $a->score : null,
                'completed_at' => $a->completed_at?->toISOString(),
            ])->values();

        return Inertia::render('Academy/Trainee/Progress', [
            'formacao' => [
                'titulo' => $cargo !== '' ? "Formação de {$cargo}" : 'A Minha Formação',
                'perfil' => $cargo !== '' ? $cargo : null,
                'overall_pct' => $overallPct,
            ],
            'modules' => $modulesPayload,
            'attempts' => $attemptsPayload,
            'enrollments' => $trainee->enrollments->where('status', '!=', AcademyClassEnrollment::STATUS_DROPPED)->map(fn ($e) => [
                'id' => $e->id,
                'turma' => $e->academyClass?->nome,
                'attendance_count' => $e->attendance_count,
                'absences_count' => $e->absences_count,
            ])->values(),
            'traineeInfo' => [
                'nome' => $trainee->candidate?->nome_completo ?? $user->name,
                'registration_date' => $trainee->registration_date?->toDateString(),
                'status' => $trainee->status,
            ],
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

        // LF-100652 — com um contrato em curso a conversão é a validação (com os
        // ficheiros revistos); a via manual fica só para quem não tem contrato.
        $pending = AcademyConsultantContract::where('trainee_id', $trainee->id)
            ->whereNull('contract_purged_at')
            ->where('status', '!=', AcademyConsultantContract::STATUS_VALIDATED)
            ->exists();
        if ($pending) {
            return redirect()->back()->withErrors(['error' => 'Este formando tem um contrato de consultor em curso: conclua-o pela validação do contrato.']);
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

        // LF-100185 — esta via manual também é uma decisão: o formando passou a
        // consultor, a cópia do BI/CC perdeu a finalidade. O botão está escondido
        // quando já há contrato, mas o endpoint continua a existir (e uma página
        // aberta antes de o contrato ser gerado ainda o mostra) — sem isto a
        // cópia ficava legível para a Academia até a janela de retenção passar.
        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)
            ->whereNotNull('id_document_path')
            ->first();

        if ($contract) {
            app(AcademyConsultantContractService::class)
                ->purgeIdDocument($contract, AcademyConsultantContract::PURGE_CONVERTED);
        }

        return redirect()->back()->with('success', 'Formação concluída com sucesso!');
    }
}
