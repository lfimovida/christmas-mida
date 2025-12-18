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
        ];

        // Get recent candidates (pending review)
        $recentCandidates = AcademyCandidate::where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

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
        $activeFormations = AcademyClass::whereIn('status', ['scheduled', 'in_progress'])
            ->with(['trainer.user'])
            ->withCount('enrollments')
            ->orderBy('start_date')
            ->limit(5)
            ->get();

        // Get upcoming schedule (next 7 days)
        $upcomingSchedule = AcademySchedule::whereBetween('start_time', [now(), now()->addDays(7)])
            ->with(['academyClass', 'module', 'trainer.user'])
            ->orderBy('start_time')
            ->limit(5)
            ->get();

        // Get recent trainees
        $recentTrainees = AcademyTrainee::with(['user', 'candidate', 'currentClass'])
            ->orderBy('registration_date', 'desc')
            ->limit(5)
            ->get();

        return Inertia::render('Academy/Dashboard', [
            'stats' => $stats,
            'recentCandidates' => $recentCandidates,
            'lastConsultorFormation' => $lastConsultorFormation,
            'lastDirectorFormation' => $lastDirectorFormation,
            'activeFormations' => $activeFormations,
            'upcomingSchedule' => $upcomingSchedule,
            'recentTrainees' => $recentTrainees,
        ]);
    }

    /**
     * Trainer dashboard - shows only their own classes and trainees
     */
    public function trainerDashboard()
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        // Get classes where this trainer is assigned
        $trainerClassIds = AcademyClass::where('formador_id', $trainer->id)->pluck('id')->toArray();

        $stats = [
            'my_classes_count' => count($trainerClassIds),
            'my_classes_active' => AcademyClass::where('formador_id', $trainer->id)->where('status', 'in_progress')->count(),
            'my_trainees_count' => \App\Models\AcademyClassEnrollment::whereIn('class_id', $trainerClassIds)->distinct('trainee_id')->count('trainee_id'),
            'my_quizzes_count' => \App\Models\AcademyQuiz::where('formador_id', $trainer->id)->count(),
        ];

        // Get trainer's active classes
        $myClasses = AcademyClass::where('formador_id', $trainer->id)
            ->whereIn('status', ['scheduled', 'in_progress'])
            ->withCount('enrollments')
            ->orderBy('start_date')
            ->limit(5)
            ->get();

        // Get upcoming schedule for trainer's classes
        $upcomingSchedule = AcademySchedule::where(function ($query) use ($trainer, $trainerClassIds) {
            $query->where('formador_id', $trainer->id)
                ->orWhereIn('class_id', $trainerClassIds);
        })
            ->where('start_time', '>=', now())
            ->with(['academyClass', 'module'])
            ->orderBy('start_time')
            ->limit(5)
            ->get();

        return Inertia::render('Academy/TrainerDashboard', [
            'stats' => $stats,
            'trainer' => $trainer->load('user'),
            'myClasses' => $myClasses,
            'upcomingSchedule' => $upcomingSchedule,
        ]);
    }
}
