<?php

namespace App\Http\Controllers;

use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use App\Models\AcademyCandidate;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademySchedule;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AcademyController extends Controller
{
    public function index()
    {
        return $this->dashboard();
    }

    public function dashboard()
    {
        // Main statistics
        $stats = [
            'trainees_count' => AcademyTrainee::count(),
            'trainees_active' => AcademyTrainee::whereIn('status', ['registered', 'in_training'])->count(),
            'trainees_completed' => AcademyTrainee::where('status', 'completed')->count(),
            'trainers_count' => AcademyTrainer::where('is_active', true)->count(),
            'classes_total' => AcademyClass::count(),
            'classes_active' => AcademyClass::where('status', 'in_progress')->count(),
            'classes_scheduled' => AcademyClass::where('status', 'scheduled')->count(),
            'classes_completed' => AcademyClass::where('status', 'completed')->count(),
            'pending_candidates' => AcademyCandidate::where('status', 'pending')->count(),
            'modules_count' => AcademyModule::where('is_active', true)->count(),
            'quizzes_count' => AcademyQuiz::where('is_active', true)->count(),
            'upcoming_schedules_count' => AcademySchedule::where('start_time', '>=', now())->count(),
        ];

        // Get recent candidates (pending review)
        // LF-100412 — o painel mostra nome, email e data; o registo inteiro
        // levava NIF, CC e morada a todos os papéis da Academia.
        $recentCandidates = AcademyCandidate::where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get(['id', 'nome_completo', 'email', 'created_at']);

        // Get last consultor formation
        $lastConsultorFormation = AcademyClass::where('tipo', 'consultor')
            ->where('status', 'completed')
            ->withCount('enrollments')
            ->orderBy('end_date', 'desc')
            ->first();

        // Get last director formation
        $lastDirectorFormation = AcademyClass::whereIn('tipo', ['diretor_equipa', 'diretor_distrito'])
            ->where('status', 'completed')
            ->withCount('enrollments')
            ->orderBy('end_date', 'desc')
            ->first();

        // Get active/scheduled formations
        $user = \Illuminate\Support\Facades\Auth::user();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        
        // LF-100412 — do formador só o nome (o painel não mostra mais nada).
        $activeFormations = AcademyClass::whereIn('status', ['scheduled', 'in_progress'])
            ->with(['trainer.user:id,name'])
            ->withCount('enrollments')
            ->orderBy('start_date')
            ->limit(5)
            ->get()
            ->map(function ($class) use ($user, $isAcademyDirector) {
                // Add flag to indicate if class was created by Academy Director
                $class->is_academy_director_class = is_null($class->formador_id);
                // Check if current user created this class (Academy Director with null formador_id)
                $class->is_created_by_current_user = $isAcademyDirector && is_null($class->formador_id);
                return $class;
            });

        // Get upcoming schedule (next 7 days)
        $upcomingSchedule = AcademySchedule::whereBetween('start_time', [now(), now()->addDays(7)])
            ->with(['academyClass', 'module', 'trainer.user:id,name', 'sessions'])
            ->orderBy('start_time')
            ->limit(5)
            ->get();

        // Get recent trainees
        $recentTrainees = AcademyTrainee::with(['user:id,name,email', 'candidate:id,nome_completo,email', 'currentClass'])
            ->orderBy('registration_date', 'desc')
            ->limit(5)
            ->get();

        // LF-262 — recent Formulário de Acompanhamento records on the dashboard.
        // These records are scoped away from commercial superiors on the
        // dedicated pages (PostTrainingFollowupController), so the dashboard
        // widget must only be populated for the admin roles that manage them —
        // otherwise the coordinators allowed onto this dashboard would see call
        // records they are denied elsewhere.
        $canManageAcompanhamentos = $user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);
        $recentAcompanhamentos = $canManageAcompanhamentos
            ? \App\Models\PostTrainingFormSubmission::with(['user', 'filledBy'])
                ->orderByDesc('created_at')
                ->limit(5)
                ->get()
                ->map(fn ($s) => [
                    'id' => $s->id,
                    'atendeu' => $s->atendeu,
                    'status' => $s->status,
                    'user_name' => $s->user?->name,
                    'filled_by' => $s->filledBy?->name,
                    'created_at' => $s->created_at?->toISOString(),
                ])
            : collect();

        return Inertia::render('Academy/Dashboard', [
            'stats' => $stats,
            'recentCandidates' => $recentCandidates,
            'lastConsultorFormation' => $lastConsultorFormation,
            'lastDirectorFormation' => $lastDirectorFormation,
            'activeFormations' => $activeFormations,
            'upcomingSchedule' => $upcomingSchedule,
            'recentTrainees' => $recentTrainees,
            'recentAcompanhamentos' => $recentAcompanhamentos,
            'canManageAcompanhamentos' => $canManageAcompanhamentos,
        ]);
    }

    /**
     * Trainer dashboard - shows their own classes AND global classes (formador_id is null)
     */
    public function trainerDashboard()
    {
        $user = \Illuminate\Support\Facades\Auth::user();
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

        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        // Get classes where this trainer is assigned (main or additional) OR global classes
        $trainerClassIds = AcademyClass::forTrainer($trainer->id, includeGlobal: true)
            ->pluck('id')->toArray();

        // Get all class IDs (trainer's + global) for trainee count
        $allClassIds = $trainerClassIds;

        $stats = [
            'my_classes_count' => count($trainerClassIds),
            'my_classes_active' => AcademyClass::forTrainer($trainer->id, includeGlobal: true)
                ->where('status', 'in_progress')->count(),
            'my_trainees_count' => \App\Models\AcademyClassEnrollment::whereIn('class_id', $allClassIds)->distinct('trainee_id')->count('trainee_id'),
            'my_quizzes_count' => \App\Models\AcademyQuiz::where(function ($query) use ($trainer) {
                $query->where('formador_id', $trainer->id)
                      ->orWhereNull('formador_id'); // Global quizzes
            })->count(),
        ];

        // Get trainer's active classes (main or additional) AND global classes
        $myClasses = AcademyClass::forTrainer($trainer->id, includeGlobal: true)
            ->whereIn('status', ['scheduled', 'in_progress'])
            ->with(['trainer.user:id,name'])
            ->withCount('enrollments')
            ->orderBy('start_date')
            ->limit(5)
            ->get()
            ->map(function ($class) use ($user, $isAcademyDirector) {
                // Add flag to indicate if class was created by Academy Director
                $class->is_academy_director_class = is_null($class->formador_id);
                // Check if current user created this class (Academy Director with null formador_id)
                $class->is_created_by_current_user = $isAcademyDirector && is_null($class->formador_id);
                return $class;
            });

        // Get upcoming schedule for trainer's classes AND global classes
        $upcomingSchedule = AcademySchedule::where(function ($query) use ($trainer, $trainerClassIds) {
            $query->where('formador_id', $trainer->id)
                ->orWhereIn('class_id', $trainerClassIds);
        })
            ->where('start_time', '>=', now())
            ->with(['academyClass', 'module', 'sessions'])
            ->orderBy('start_time')
            ->limit(5)
            ->get();

        return Inertia::render('Academy/TrainerDashboard', [
            'stats' => $stats,
            'trainer' => $trainer->load('user:id,name'),
            'myClasses' => $myClasses,
            'upcomingSchedule' => $upcomingSchedule,
        ]);
    }
}
