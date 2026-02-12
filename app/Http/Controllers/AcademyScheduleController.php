<?php

namespace App\Http\Controllers;

use App\Models\AcademySchedule;
use App\Models\AcademyClass;
use App\Models\AcademyModule;
use App\Models\AcademyTrainer;
use App\Models\AcademyTrainee;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyScheduleAttendance;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class AcademyScheduleController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        $schedules = AcademySchedule::with(['academyClass', 'module', 'trainer.user', 'trainee.user', 'trainee.candidate'])
            ->orderBy('start_time')
            ->get();

        $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::with('user')->where('is_active', true)->get();
        $trainees = AcademyTrainee::with(['user', 'candidate'])->get();

        return Inertia::render('Academy/Schedule/Index', [
            'schedules' => $schedules,
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => $trainers,
            'trainees' => $trainees,
            'isAcademyDirector' => $isAcademyDirector,
        ]);
    }

    public function create()
    {
        $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::with('user')->where('is_active', true)->get();
        $trainees = AcademyTrainee::with(['user', 'candidate'])->get();

        return Inertia::render('Academy/Schedule/Create', [
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => $trainers,
            'trainees' => $trainees,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'schedule_type' => 'required|in:aula,other',
            'class_id' => 'required_if:schedule_type,aula|nullable|exists:academy_classes,id',
            'module_id' => 'required_if:schedule_type,aula|nullable|exists:academy_modules,id',
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'trainee_id' => 'nullable|exists:academy_trainees,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_time' => 'required|date',
            'end_time' => 'nullable|date|after:start_time',
            'location' => 'nullable|string|max:255',
        ]);

        // For 'aula' type, clear trainer and trainee
        if ($validated['schedule_type'] === 'aula') {
            $validated['formador_id'] = null;
            $validated['trainee_id'] = null;
        } else {
            // For 'other' type, clear class and module
            $validated['class_id'] = null;
            $validated['module_id'] = null;
        }

        $schedule = AcademySchedule::create($validated);

        // Send notifications
        $this->sendScheduleNotifications($schedule);

        return redirect()->route('academy.schedule.index')->with('success', 'Agendamento criado com sucesso.');
    }

    public function show($id)
    {
        $user = Auth::user();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        $schedule = AcademySchedule::with(['academyClass', 'module', 'trainer.user', 'trainee.user', 'trainee.candidate', 'attendances'])
            ->findOrFail($id);

        $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::with('user')->where('is_active', true)->get();
        $trainees = AcademyTrainee::with(['user', 'candidate'])->get();

        // Load enrolled trainees for attendance (only for 'aula' type with a class)
        $enrollments = [];
        if ($schedule->schedule_type === 'aula' && $schedule->class_id) {
            $enrollments = AcademyClassEnrollment::where('class_id', $schedule->class_id)
                ->where('status', 'enrolled')
                ->with('trainee.user', 'trainee.candidate')
                ->get();
        }

        $isTrainer = $user->hasRole('Trainer');

        return Inertia::render('Academy/Schedule/Show', [
            'schedule' => $schedule,
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => $trainers,
            'trainees' => $trainees,
            'enrollments' => $enrollments,
            'isAcademyDirector' => $isAcademyDirector,
            'isTrainer' => $isTrainer,
        ]);
    }

    /**
     * Send notifications about new schedule to relevant trainers and trainees
     */
    protected function sendScheduleNotifications(AcademySchedule $schedule)
    {
        $recipients = collect();

        // If schedule is for a specific trainee
        if ($schedule->trainee_id) {
            $trainee = $schedule->trainee()->with('user')->first();
            if ($trainee && $trainee->user) {
                $recipients->push([
                    'email' => $trainee->user->email,
                    'name' => $trainee->user->name,
                    'type' => 'trainee',
                ]);
            }
        }

        // If schedule is for a class, notify all enrolled trainees
        if ($schedule->class_id) {
            $enrollments = AcademyClassEnrollment::where('class_id', $schedule->class_id)
                ->with('trainee.user')
                ->get();

            foreach ($enrollments as $enrollment) {
                if ($enrollment->trainee && $enrollment->trainee->user) {
                    $recipients->push([
                        'email' => $enrollment->trainee->user->email,
                        'name' => $enrollment->trainee->user->name,
                        'type' => 'trainee',
                    ]);
                }
            }

            // Also notify the class trainer
            $class = AcademyClass::with('trainer.user')->find($schedule->class_id);
            if ($class && $class->trainer && $class->trainer->user) {
                $recipients->push([
                    'email' => $class->trainer->user->email,
                    'name' => $class->trainer->user->name,
                    'type' => 'trainer',
                ]);
            }
        }

        // If specific trainer assigned
        if ($schedule->formador_id) {
            $trainer = $schedule->trainer()->with('user')->first();
            if ($trainer && $trainer->user) {
                $recipients->push([
                    'email' => $trainer->user->email,
                    'name' => $trainer->user->name,
                    'type' => 'trainer',
                ]);
            }
        }

        // Remove duplicates
        $recipients = $recipients->unique('email');

        // Send notifications
        foreach ($recipients as $recipient) {
            try {
                $data = [
                    'recipient_name' => $recipient['name'],
                    'schedule_title' => $schedule->title,
                    'schedule_description' => $schedule->description,
                    'schedule_type' => $schedule->schedule_type === 'aula' ? 'Aula' : 'Outro',
                    'start_time' => $schedule->start_time->format('d/m/Y H:i'),
                    'end_time' => $schedule->end_time?->format('d/m/Y H:i') ?? '-',
                    'location' => $schedule->location ?? 'Não especificado',
                    'module_name' => $schedule->module?->nome ?? '-',
                    'class_name' => $schedule->academyClass?->nome ?? '-',
                ];

                EmailNotificationService::send('schedule_created', $data, null, $recipient['email']);

                Log::info('Schedule notification sent', [
                    'schedule_id' => $schedule->id,
                    'recipient' => $recipient['email'],
                ]);
            } catch (\Exception $e) {
                Log::warning('Failed to send schedule notification: ' . $e->getMessage(), [
                    'schedule_id' => $schedule->id,
                    'recipient' => $recipient['email'],
                ]);
            }
        }
    }

    public function update(Request $request, $id)
    {
        $schedule = AcademySchedule::findOrFail($id);

        $validated = $request->validate([
            'schedule_type' => 'required|in:aula,other',
            'class_id' => 'required_if:schedule_type,aula|nullable|exists:academy_classes,id',
            'module_id' => 'required_if:schedule_type,aula|nullable|exists:academy_modules,id',
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'trainee_id' => 'nullable|exists:academy_trainees,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_time' => 'required|date',
            'end_time' => 'nullable|date|after:start_time',
            'location' => 'nullable|string|max:255',
        ]);

        // For 'aula' type, clear trainer and trainee
        if ($validated['schedule_type'] === 'aula') {
            $validated['formador_id'] = null;
            $validated['trainee_id'] = null;
        } else {
            // For 'other' type, clear class and module
            $validated['class_id'] = null;
            $validated['module_id'] = null;
        }

        $schedule->update($validated);

        return redirect()->back()->with('success', 'Agendamento atualizado com sucesso.');
    }

    public function destroy($id)
    {
        $schedule = AcademySchedule::findOrFail($id);
        $schedule->delete();

        return redirect()->back()->with('success', 'Agendamento eliminado com sucesso.');
    }

    public function traineeSchedule()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        // Get schedules for the trainee or their enrolled classes
        $enrolledClassIds = $trainee->enrollments()->pluck('class_id')->toArray();

        $schedules = AcademySchedule::where(function ($query) use ($trainee, $enrolledClassIds) {
            $query->where('trainee_id', $trainee->id)
                ->orWhereIn('class_id', $enrolledClassIds);
        })
            ->with(['academyClass', 'module', 'trainer.user'])
            ->orderBy('start_time')
            ->get();

        return Inertia::render('Academy/Trainee/Schedule', [
            'schedules' => $schedules,
        ]);
    }

    /**
     * Trainer index - only shows schedules for their classes
     */
    public function trainerIndex()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        // Get classes where this trainer is assigned OR global classes (without formador_id)
        $trainerClassIds = AcademyClass::where(function ($query) use ($trainer) {
            $query->where('formador_id', $trainer->id)
                ->orWhereNull('formador_id');
        })->pluck('id')->toArray();

        $schedules = AcademySchedule::where(function ($query) use ($trainer, $trainerClassIds) {
            $query->where('formador_id', $trainer->id);

            // Only add class_id filter if there are classes
            if (!empty($trainerClassIds)) {
                $query->orWhereIn('class_id', $trainerClassIds);
            }
        })
            ->with(['academyClass', 'module', 'trainer.user', 'trainee.user', 'trainee.candidate'])
            ->orderBy('start_time')
            ->get();

        // Include global classes (without formador_id) in the classes list
        $classes = AcademyClass::where(function ($query) use ($trainer) {
            $query->where('formador_id', $trainer->id)
                ->orWhereNull('formador_id');
        })->get();

        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainees = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->whereIn('class_id', $trainerClassIds);
        })->with(['user', 'candidate'])->get();

        return Inertia::render('Academy/Schedule/Index', [
            'schedules' => $schedules,
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => collect([$trainer->load('user')]), // Only themselves
            'trainees' => $trainees,
            'isTrainer' => true,
        ]);
    }

    /**
     * Trainer create - pre-populate with their info
     */
    public function trainerCreate()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        // Get only classes where this trainer is assigned (not global classes)
        $trainerClassIds = AcademyClass::where('formador_id', $trainer->id)->pluck('id')->toArray();

        // Only show classes assigned to this trainer (exclude global classes)
        $classes = AcademyClass::where('formador_id', $trainer->id)->get();

        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainees = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->whereIn('class_id', $trainerClassIds);
        })->with(['user', 'candidate'])->get();

        return Inertia::render('Academy/Schedule/Create', [
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => collect([$trainer->load('user')]),
            'trainees' => $trainees,
            'isTrainer' => true,
            'defaultTrainerId' => $trainer->id,
        ]);
    }

    /**
     * Update schedule status
     */
    public function updateStatus(Request $request, $id)
    {
        $schedule = AcademySchedule::findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
        ]);

        $oldStatus = $schedule->status;
        $schedule->update(['status' => $validated['status']]);

        // If marking a class session (aula) as completed, auto-assign quizzes
        if ($validated['status'] === 'completed' && $oldStatus !== 'completed') {
            if ($schedule->schedule_type === 'aula' && $schedule->class_id && $schedule->module_id) {
                $this->autoAssignQuizzesForModule($schedule);
            }
        }

        return redirect()->back()->with('success', 'Estado do agendamento atualizado com sucesso.');
    }

    /**
     * Mark schedule as complete (shortcut method)
     */
    public function markAsComplete($id)
    {
        $schedule = AcademySchedule::findOrFail($id);

        if ($schedule->status === 'completed') {
            return redirect()->back()->with('error', 'Este agendamento já está marcado como concluído.');
        }

        $schedule->update(['status' => 'completed']);

        // Auto-assign quizzes if this is a class session
        $quizzesAssigned = 0;
        if ($schedule->schedule_type === 'aula' && $schedule->class_id && $schedule->module_id) {
            $quizzesAssigned = $this->autoAssignQuizzesForModule($schedule);
        }

        $message = 'Aula marcada como concluída.';
        if ($quizzesAssigned > 0) {
            $message .= " {$quizzesAssigned} teste(s) de avaliação enviado(s) aos formandos.";
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Record attendance for a class session
     */
    public function recordAttendance(Request $request, $id)
    {
        $schedule = AcademySchedule::findOrFail($id);

        if ($schedule->schedule_type !== 'aula' || !$schedule->class_id) {
            return redirect()->back()->with('error', 'Presenças só podem ser registadas para aulas.');
        }

        $validated = $request->validate([
            'attendances' => 'required|array',
            'attendances.*.trainee_id' => 'required|exists:academy_trainees,id',
            'attendances.*.status' => 'required|in:present,absent',
        ]);

        // Get enrolled trainee IDs for this class
        $enrolledTraineeIds = AcademyClassEnrollment::where('class_id', $schedule->class_id)
            ->where('status', 'enrolled')
            ->pluck('trainee_id')
            ->toArray();

        foreach ($validated['attendances'] as $record) {
            // Only allow attendance for enrolled trainees
            if (!in_array($record['trainee_id'], $enrolledTraineeIds)) {
                continue;
            }

            AcademyScheduleAttendance::updateOrCreate(
                [
                    'schedule_id' => $schedule->id,
                    'trainee_id' => $record['trainee_id'],
                ],
                [
                    'status' => $record['status'],
                ]
            );
        }

        // Recalculate attendance_count and absences_count for each enrolled trainee
        foreach ($enrolledTraineeIds as $traineeId) {
            $enrollment = AcademyClassEnrollment::where('class_id', $schedule->class_id)
                ->where('trainee_id', $traineeId)
                ->first();

            if ($enrollment) {
                // Count all attendance records for this trainee across all schedules of this class
                $presences = AcademyScheduleAttendance::where('trainee_id', $traineeId)
                    ->where('status', 'present')
                    ->whereHas('schedule', function ($q) use ($schedule) {
                        $q->where('class_id', $schedule->class_id)
                          ->where('schedule_type', 'aula');
                    })
                    ->count();

                $absences = AcademyScheduleAttendance::where('trainee_id', $traineeId)
                    ->where('status', 'absent')
                    ->whereHas('schedule', function ($q) use ($schedule) {
                        $q->where('class_id', $schedule->class_id)
                          ->where('schedule_type', 'aula');
                    })
                    ->count();

                $enrollment->update([
                    'attendance_count' => $presences,
                    'absences_count' => $absences,
                ]);
            }
        }

        return redirect()->back()->with('success', 'Presenças registadas com sucesso.');
    }

    /**
     * Auto-assign all quizzes for a module to trainees in a class
     */
    protected function autoAssignQuizzesForModule(AcademySchedule $schedule)
    {
        $user = Auth::user();

        // Find all active quizzes for this module
        $quizzes = AcademyQuiz::where('module_id', $schedule->module_id)
            ->where('is_active', true)
            ->get();

        if ($quizzes->isEmpty()) {
            Log::info('No quizzes found for module', ['module_id' => $schedule->module_id]);
            return 0;
        }

        // Get all trainees enrolled in this class
        $enrollments = AcademyClassEnrollment::where('class_id', $schedule->class_id)
            ->where('status', 'enrolled')
            ->with('trainee.user')
            ->get();

        $assignmentsCreated = 0;

        foreach ($quizzes as $quiz) {
            // Check if quiz is already assigned to this class
            $existingClassAssignment = AcademyQuizAssignment::where('quiz_id', $quiz->id)
                ->where('class_id', $schedule->class_id)
                ->exists();

            if (!$existingClassAssignment) {
                // Create assignment for the class
                AcademyQuizAssignment::create([
                    'quiz_id' => $quiz->id,
                    'class_id' => $schedule->class_id,
                    'trainee_id' => null,
                    'assigned_by' => $user->id,
                    'available_from' => now(),
                    'available_until' => null,
                ]);
                $assignmentsCreated++;

                // Send notifications to trainees
                foreach ($enrollments as $enrollment) {
                    if ($enrollment->trainee && $enrollment->trainee->user) {
                        try {
                            $data = [
                                'trainee_name' => $enrollment->trainee->user->name,
                                'quiz_title' => $quiz->titulo,
                                'quiz_description' => $quiz->descricao,
                                'module_name' => $schedule->module?->nome ?? 'N/A',
                                'available_from' => now()->format('d/m/Y'),
                                'available_until' => 'Sem prazo',
                                'quiz_url' => route('academy.trainee.quizzes'),
                            ];

                            EmailNotificationService::send('quiz_available', $data, null, $enrollment->trainee->user->email);

                            Log::info('Quiz auto-assigned notification sent', [
                                'trainee_id' => $enrollment->trainee->id,
                                'quiz_id' => $quiz->id,
                                'schedule_id' => $schedule->id,
                            ]);
                        } catch (\Exception $e) {
                            Log::warning('Failed to send quiz notification: ' . $e->getMessage());
                        }
                    }
                }
            }
        }

        return $assignmentsCreated;
    }
}
