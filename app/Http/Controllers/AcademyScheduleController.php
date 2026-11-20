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
use App\Models\AcademyScheduleSession;
use App\Models\Document;
use App\Services\Academy\AcademyAbsenceService;
use App\Services\Academy\AcademyTestAutomationService;
use App\Services\EmailNotificationService;
use App\Support\AcademyRecordScope;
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

        $schedules = AcademySchedule::with(['academyClass', 'module', 'trainer.user:id,name', 'trainee.user:id,name', 'trainee.candidate:id,nome_completo', 'sessions.responsibleTrainer.user:id,name'])
            ->orderBy('start_time')
            ->get();

        $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::selectableInstructors();
        $trainees = AcademyTrainee::with(['user:id,name', 'candidate:id,nome_completo'])->get();

        return Inertia::render('Academy/Schedule/Index', [
            'schedules' => $schedules,
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => $trainers,
            'trainees' => $trainees,
            'isAcademyDirector' => $isAcademyDirector,
        ]);
    }

    /**
     * Academy "library" documents selectable as a day's document (LF-258).
     * academy-specific and not tied to a specific candidate.
     */
    protected function academyDocumentOptions()
    {
        return Document::where('academy_specific', true)
            ->whereNull('candidate_id')
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * LF-101009 — the day's document must be one of academyDocumentOptions().
     * `documents` also holds the clients' process files (bank statements,
     * payslips, IRS), and issueDayDocument() hands this document to every
     * trainee who finishes the module's test (assignedUsers, which
     * DocumentsController honours). A bare exists:documents,id let a crafted
     * request from any Trainer pick one of those.
     */
    protected function dayDocumentRule(): \Illuminate\Validation\Rules\Exists
    {
        return \Illuminate\Validation\Rule::exists('documents', 'id')
            ->where('academy_specific', true)
            ->whereNull('candidate_id');
    }

    public function create()
    {
        $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::selectableInstructors();
        $trainees = AcademyTrainee::with(['user:id,name', 'candidate:id,nome_completo'])->get();

        return Inertia::render('Academy/Schedule/Create', [
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => $trainers,
            'trainees' => $trainees,
            'documents' => $this->academyDocumentOptions(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'schedule_type' => 'required|in:aula,other',
            'class_id' => 'required_if:schedule_type,aula|nullable|exists:academy_classes,id',
            'module_id' => 'required_if:schedule_type,aula|nullable|exists:academy_modules,id',
            'document_id' => ['nullable', 'integer', $this->dayDocumentRule()],
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'trainee_id' => 'nullable|exists:academy_trainees,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'location' => 'nullable|string|max:255',
            'sessions' => 'required|array|min:1',
            'sessions.*.id' => 'nullable|integer',
            'sessions.*.start_time' => 'required|date',
            'sessions.*.end_time' => 'nullable|date|after:sessions.*.start_time',
        ]);

        $this->assertTrainerMayUseClass($request, $validated);

        // For 'aula' type, clear trainer and trainee
        $responsibleTrainerId = null;
        if ($validated['schedule_type'] === 'aula') {
            $validated['formador_id'] = null;
            $validated['trainee_id'] = null;
            // Default the day's responsible formador to the turma's main formador.
            $responsibleTrainerId = AcademyClass::find($validated['class_id'])?->formador_id;
        } else {
            // For 'other' type, clear class, module and the day's document
            $validated['class_id'] = null;
            $validated['module_id'] = null;
            $validated['document_id'] = null;
        }

        $this->validateSameDaySessions($validated['sessions']);

        // Denormalized summary: earliest start, latest end.
        // Kept in sync with sessions so existing sort/filter queries remain fast.
        [$summaryStart, $summaryEnd] = $this->summarizeSessions($validated['sessions']);

        $schedule = AcademySchedule::create([
            'schedule_type' => $validated['schedule_type'],
            'class_id' => $validated['class_id'] ?? null,
            'module_id' => $validated['module_id'] ?? null,
            'document_id' => $validated['document_id'] ?? null,
            'formador_id' => $validated['formador_id'] ?? null,
            'trainee_id' => $validated['trainee_id'] ?? null,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'location' => $validated['location'] ?? null,
            'start_time' => $summaryStart,
            'end_time' => $summaryEnd,
        ]);

        // Each new session defaults its responsible formador to the turma's main formador.
        $this->syncSessions($schedule, $validated['sessions'], $responsibleTrainerId);

        // Send notifications
        $this->sendScheduleNotifications($schedule);

        // Keep trainers on their own routes (the director index is not accessible to them).
        $indexRoute = $request->routeIs('academy.trainer.schedule.*')
            ? 'academy.trainer.schedule.index'
            : 'academy.schedule.index';

        return redirect()->route($indexRoute)->with('success', 'Agendamento criado com sucesso.');
    }

    /**
     * Compute the earliest start and latest end across the submitted sessions.
     * Used to maintain the denormalized start_time/end_time on the parent schedule.
     */
    protected function summarizeSessions(array $sessions): array
    {
        $starts = array_map(fn ($s) => $s['start_time'], $sessions);
        $ends = array_filter(array_map(fn ($s) => $s['end_time'] ?? null, $sessions));
        $summaryStart = min($starts);
        $summaryEnd = !empty($ends) ? max($ends) : null;
        return [$summaryStart, $summaryEnd];
    }

    /**
     * A session must start and end on the same calendar day. For multi-day
     * trainings the user adds one session per day (the editor auto-seeds them).
     * This avoids the trap where a single cross-day session looks like "class
     * at 09:00 every day" but is actually one 72-hour continuous event.
     */
    protected function validateSameDaySessions(array $sessions): void
    {
        $errors = [];
        foreach ($sessions as $i => $session) {
            if (empty($session['end_time'])) {
                continue;
            }
            $startDay = \Carbon\Carbon::parse($session['start_time'])->toDateString();
            $endDay = \Carbon\Carbon::parse($session['end_time'])->toDateString();
            if ($startDay !== $endDay) {
                $errors["sessions.{$i}.end_time"] = "Sessão " . ($i + 1) . ": cada sessão tem de começar e acabar no mesmo dia. Para formações em vários dias, adicione uma sessão por dia.";
            }
        }
        if (!empty($errors)) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    /**
     * Sync the sessions for a given schedule: update existing (match by id),
     * create new, delete ones not present in the submitted array.
     */
    protected function syncSessions(AcademySchedule $schedule, array $sessions, $defaultResponsibleTrainerId = null): void
    {
        $existingIds = $schedule->sessions()->pluck('id')->toArray();
        $keptIds = [];

        foreach (array_values($sessions) as $index => $sessionData) {
            $payload = [
                'start_time' => $sessionData['start_time'],
                'end_time' => $sessionData['end_time'] ?? null,
                'ordem' => $index,
            ];

            if (!empty($sessionData['id']) && in_array($sessionData['id'], $existingIds)) {
                // Preserve an existing session's responsible formador on edit.
                $session = $schedule->sessions()->find($sessionData['id']);
                $session->update($payload);
                $keptIds[] = $session->id;
            } else {
                // New session: seed the responsible formador with the supplied default.
                $created = $schedule->sessions()->create(array_merge($payload, [
                    'responsible_trainer_id' => $defaultResponsibleTrainerId,
                ]));
                $keptIds[] = $created->id;
            }
        }

        // Remove sessions no longer present, clearing their attendance first
        // (the DB cascade isn't reliably enforced here).
        $removedSessionIds = $schedule->sessions()->whereNotIn('id', $keptIds)->pluck('id');
        if ($removedSessionIds->isNotEmpty()) {
            AcademyScheduleAttendance::whereIn('session_id', $removedSessionIds)->delete();
            $schedule->sessions()->whereIn('id', $removedSessionIds)->delete();
        }
    }

    public function show(Request $request, $id)
    {
        $user = Auth::user();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        $schedule = AcademySchedule::with([
            'academyClass', 'module', 'trainer.user:id,name', 'trainee.user:id,name', 'trainee.candidate:id,nome_completo',
            'sessions.responsibleTrainer.user:id,name', 'sessions.attendances',
        ])->findOrFail($id);
        $this->authorizeTrainerSchedule($request, $schedule);

        $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::selectableInstructors();
        $trainees = AcademyTrainee::with(['user:id,name', 'candidate:id,nome_completo'])->get();

        // Load enrolled trainees for attendance (only for 'aula' type with a class)
        $enrollments = [];
        if ($schedule->schedule_type === 'aula' && $schedule->class_id) {
            $enrollments = AcademyClassEnrollment::where('class_id', $schedule->class_id)
                ->where('status', 'enrolled')
                ->with('trainee.user:id,name', 'trainee.candidate:id,nome_completo')
                ->get();
        }

        $isTrainer = $user->hasRole('Trainer');

        return Inertia::render('Academy/Schedule/Show', [
            'schedule' => $schedule,
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => $trainers,
            'trainees' => $trainees,
            'documents' => $this->academyDocumentOptions(),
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
            $enrollments = AcademyClassEnrollment::active()->where('class_id', $schedule->class_id)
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

            // Also notify all the turma's trainers (main formador + additional trainers)
            $class = AcademyClass::with('trainer.user', 'additionalTrainers.user')->find($schedule->class_id);
            if ($class) {
                $classTrainers = collect([$class->trainer])->merge($class->additionalTrainers)->filter();
                foreach ($classTrainers as $classTrainer) {
                    if ($classTrainer->user) {
                        $recipients->push([
                            'email' => $classTrainer->user->email,
                            'name' => $classTrainer->user->name,
                            'type' => 'trainer',
                        ]);
                    }
                }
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

        // Build session lines for the email (one per session).
        $schedule->loadMissing('sessions');
        $sessionLines = $schedule->sessions->map(fn ($s) => [
            'start_time' => $s->start_time->format('d/m/Y H:i'),
            'end_time' => $s->end_time?->format('d/m/Y H:i') ?? '-',
        ])->all();

        // Send notifications
        foreach ($recipients as $recipient) {
            try {
                $data = [
                    'recipient_name' => $recipient['name'],
                    'schedule_title' => $schedule->title,
                    'schedule_description' => $schedule->description,
                    'schedule_type' => $schedule->schedule_type === 'aula' ? 'Aula' : 'Outro',
                    'sessions' => $sessionLines,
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
        $this->authorizeTrainerSchedule($request, $schedule);

        $validated = $request->validate([
            'schedule_type' => 'required|in:aula,other',
            'class_id' => 'required_if:schedule_type,aula|nullable|exists:academy_classes,id',
            'module_id' => 'required_if:schedule_type,aula|nullable|exists:academy_modules,id',
            'document_id' => ['nullable', 'integer', $this->dayDocumentRule()],
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'trainee_id' => 'nullable|exists:academy_trainees,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'location' => 'nullable|string|max:255',
            'sessions' => 'required|array|min:1',
            'sessions.*.id' => 'nullable|integer',
            'sessions.*.start_time' => 'required|date',
            'sessions.*.end_time' => 'nullable|date|after:sessions.*.start_time',
        ]);

        $this->assertTrainerMayUseClass($request, $validated);

        // For 'aula' type, clear trainer and trainee
        if ($validated['schedule_type'] === 'aula') {
            $validated['formador_id'] = null;
            $validated['trainee_id'] = null;
        } else {
            // For 'other' type, clear class, module and the day's document
            $validated['class_id'] = null;
            $validated['module_id'] = null;
            $validated['document_id'] = null;
        }

        $this->validateSameDaySessions($validated['sessions']);

        [$summaryStart, $summaryEnd] = $this->summarizeSessions($validated['sessions']);

        $updatePayload = [
            'schedule_type' => $validated['schedule_type'],
            'class_id' => $validated['class_id'] ?? null,
            'module_id' => $validated['module_id'] ?? null,
            'formador_id' => $validated['formador_id'] ?? null,
            'trainee_id' => $validated['trainee_id'] ?? null,
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'location' => $validated['location'] ?? null,
            'start_time' => $summaryStart,
            'end_time' => $summaryEnd,
        ];

        // document_id (LF-258): only overwrite when the field is actually present
        // in the request. An edit form that doesn't send document_id must NOT
        // silently null an existing "documento referente ao dia" (data loss).
        // An 'other'-type schedule always clears it.
        if ($validated['schedule_type'] !== 'aula') {
            $updatePayload['document_id'] = null;
        } elseif ($request->has('document_id')) {
            $updatePayload['document_id'] = $validated['document_id'] ?? null;
        }

        $schedule->update($updatePayload);

        $this->syncSessions($schedule, $validated['sessions']);

        // Redirect explicitly to the schedule's own page (trainer-aware) instead of
        // ->back(), which can fall back to the app root and bounce trainers to the
        // homepage (the director routes are not accessible to them).
        $showRoute = $request->routeIs('academy.trainer.schedule.*')
            ? 'academy.trainer.schedule.show'
            : 'academy.schedule.show';

        return redirect()->route($showRoute, $schedule->id)->with('success', 'Agendamento atualizado com sucesso.');
    }

    public function destroy(Request $request, $id)
    {
        $schedule = AcademySchedule::findOrFail($id);
        $this->authorizeTrainerSchedule($request, $schedule);

        // Explicitly remove children (attendances + sessions) — the DB-level cascade
        // isn't reliably enforced here, which would otherwise orphan session/attendance rows.
        AcademyScheduleAttendance::where('schedule_id', $schedule->id)->delete();
        $schedule->sessions()->delete();
        $schedule->delete();

        // Redirect to the list instead of ->back(): if the user triggered the
        // delete from the show page, "back" would point at the now-missing
        // schedule and 404.
        $isTrainerContext = $request->routeIs('academy.trainer.schedule.*');
        $indexRoute = $isTrainerContext ? 'academy.trainer.schedule.index' : 'academy.schedule.index';

        return redirect()->route($indexRoute)->with('success', 'Agendamento eliminado com sucesso.');
    }

    public function traineeSchedule()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        // Get schedules for the trainee or their enrolled classes
        $enrolledClassIds = $trainee->activeEnrollments()->pluck('class_id')->toArray();

        $schedules = AcademySchedule::where(function ($query) use ($trainee, $enrolledClassIds) {
            $query->where('trainee_id', $trainee->id)
                ->orWhereIn('class_id', $enrolledClassIds);
        })
            ->with(['academyClass', 'module', 'trainer.user:id,name', 'sessions.responsibleTrainer.user:id,name'])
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

        // Get classes where this trainer is assigned (main or additional) OR global classes
        $trainerClassIds = AcademyClass::forTrainer($trainer->id, includeGlobal: true)
            ->pluck('id')->toArray();

        $schedules = AcademySchedule::where(function ($query) use ($trainer, $trainerClassIds) {
            $query->where('formador_id', $trainer->id);

            // Only add class_id filter if there are classes
            if (!empty($trainerClassIds)) {
                $query->orWhereIn('class_id', $trainerClassIds);
            }
        })
            ->with(['academyClass', 'module', 'trainer.user:id,name', 'trainee.user:id,name', 'trainee.candidate:id,nome_completo', 'sessions.responsibleTrainer.user:id,name'])
            ->orderBy('start_time')
            ->get();

        // Include global classes (without formador_id) in the classes list
        $classes = AcademyClass::forTrainer($trainer->id, includeGlobal: true)->get();

        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainees = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->active()->whereIn('class_id', $trainerClassIds);
        })->with(['user:id,name', 'candidate:id,nome_completo'])->get();

        return Inertia::render('Academy/Schedule/Index', [
            'schedules' => $schedules,
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => collect([$trainer->load('user:id,name')]), // Only themselves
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

        // Get only classes where this trainer is assigned (main or additional, not global)
        $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id')->toArray();

        // Only show classes assigned to this trainer (exclude global classes)
        $classes = AcademyClass::forTrainer($trainer->id)->get();

        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainees = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->active()->whereIn('class_id', $trainerClassIds);
        })->with(['user:id,name', 'candidate:id,nome_completo'])->get();

        return Inertia::render('Academy/Schedule/Create', [
            'classes' => $classes,
            'modules' => $modules,
            'trainers' => collect([$trainer->load('user:id,name')]),
            'trainees' => $trainees,
            'documents' => $this->academyDocumentOptions(),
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
        $this->authorizeTrainerSchedule($request, $schedule);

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
    public function markAsComplete(Request $request, $id)
    {
        $schedule = AcademySchedule::findOrFail($id);
        $this->authorizeTrainerSchedule($request, $schedule);

        if ($schedule->status === 'completed') {
            return redirect()->back()->with('error', 'Este agendamento já está marcado como concluído.');
        }

        $schedule->update(['status' => 'completed']);

        // Auto-assign quizzes if this is a class session
        $quizzesAssigned = 0;
        if ($schedule->schedule_type === 'aula' && $schedule->class_id && $schedule->module_id) {
            $quizzesAssigned = $this->autoAssignQuizzesForModule($schedule);
        }

        $message = $schedule->sessions()->count() > 1
            ? 'Formação marcada como concluída.'
            : 'Aula marcada como concluída.';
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
        $this->authorizeTrainerSchedule($request, $schedule);

        if ($schedule->schedule_type !== 'aula' || !$schedule->class_id) {
            return redirect()->back()->with('error', 'Presenças só podem ser registadas para aulas.');
        }

        $validated = $request->validate([
            'session_id' => 'required|exists:academy_schedule_sessions,id',
            'attendances' => 'nullable|array',
            'attendances.*.trainee_id' => 'required_with:attendances|exists:academy_trainees,id',
            'attendances.*.status' => 'required_with:attendances|in:present,absent',
            // LF-261 — a justified absence auto-moves the trainee to the next training.
            'attendances.*.justified' => 'nullable|boolean',
            'attendances.*.justification' => 'nullable|string|max:1000',
            'responsible_trainer_id' => 'nullable|exists:academy_trainers,id',
        ]);

        // Responsible formador and attendance are recorded per session (per day).
        // The session must belong to this schedule.
        $session = $schedule->sessions()->findOrFail($validated['session_id']);

        // Get enrolled trainee IDs for this class
        $enrolledTraineeIds = AcademyClassEnrollment::where('class_id', $schedule->class_id)
            ->where('status', 'enrolled')
            ->pluck('trainee_id')
            ->toArray();

        // The trainer (formador) responsible for the day may only be set by the academy
        // director — never by a trainer. We also only touch it when the field is actually
        // submitted, so an attendance-only save never clears it.
        $isTrainerContext = $request->routeIs('academy.trainer.schedule.*');
        if (!$isTrainerContext && $request->has('responsible_trainer_id')) {
            $responsibleTrainerId = $request->input('responsible_trainer_id');
            $responsibleTrainerId = ($responsibleTrainerId !== null && $responsibleTrainerId !== '')
                ? (int) $responsibleTrainerId
                : null;
            $session->responsible_trainer_id = $responsibleTrainerId;
            $session->save();

            // Auto-add the responsible trainer to the turma's trainer list when they aren't
            // already one of its trainers (main formador or an additional trainer).
            if ($responsibleTrainerId && $schedule->academyClass) {
                $class = $schedule->academyClass;
                if (!in_array($responsibleTrainerId, $class->allTrainerIds(), true)
                    && (int) $class->formador_id !== $responsibleTrainerId) {
                    $class->additionalTrainers()->syncWithoutDetaching([$responsibleTrainerId]);
                }
            }
        }

        // Attendance rows that ended up as a justified absence — advanced after the
        // rollup below (LF-261). Rows that were previously advanced but are no
        // longer a justified absence are reversed (LF-261/M2 correction path).
        $justifiedAbsences = [];
        $reversals = [];

        foreach ($validated['attendances'] ?? [] as $record) {
            // Only allow attendance for enrolled trainees
            if (!in_array($record['trainee_id'], $enrolledTraineeIds)) {
                continue;
            }

            // "justified" only applies to an absence; a present trainee is never justified.
            $isAbsent = $record['status'] === 'absent';
            $justified = $isAbsent && !empty($record['justified']);

            $attendance = AcademyScheduleAttendance::updateOrCreate(
                [
                    'session_id' => $session->id,
                    'trainee_id' => $record['trainee_id'],
                ],
                [
                    'schedule_id' => $schedule->id,
                    'status' => $record['status'],
                    'justified' => $justified,
                    'justification' => $justified ? ($record['justification'] ?? null) : null,
                ]
            );

            if ($justified) {
                $justifiedAbsences[] = $attendance;
            } elseif ($attendance->advanced_at) {
                // A previously-advanced absence has been corrected to present/unjustified.
                $reversals[] = $attendance;
            }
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

        // LF-261 — move each justified-absent trainee to the next training. Runs
        // after the rollup so counts are settled; the service is idempotent
        // (advanced_at marker) so re-saving the same attendance never re-enrolls.
        if (!empty($justifiedAbsences) || !empty($reversals)) {
            $absenceService = app(AcademyAbsenceService::class);
            foreach ($justifiedAbsences as $attendance) {
                try {
                    $absenceService->advanceJustifiedAbsentee($attendance->fresh());
                } catch (\Throwable $e) {
                    Log::warning('Falha ao mover formando para a próxima formação: ' . $e->getMessage(), [
                        'attendance_id' => $attendance->id,
                    ]);
                }
            }
            foreach ($reversals as $attendance) {
                try {
                    $absenceService->reverseAdvance($attendance->fresh());
                } catch (\Throwable $e) {
                    Log::warning('Falha ao reverter movimento do formando: ' . $e->getMessage(), [
                        'attendance_id' => $attendance->id,
                    ]);
                }
            }
        }

        // Message reflects what was actually saved (the responsible formador and the
        // attendance are saved through this same endpoint, but from separate buttons).
        $savedAttendances = !empty($validated['attendances']);
        $savedResponsible = !$isTrainerContext && $request->has('responsible_trainer_id');
        $message = $savedAttendances
            ? 'Presenças registadas com sucesso.'
            : ($savedResponsible ? 'Formador responsável guardado com sucesso.' : 'Guardado com sucesso.');

        return redirect()->back()->with('success', $message);
    }

    /**
     * LF-100495 (auditoria #13): nas rotas do formador, um formador só mexe nas
     * sessões que são dele — as mesmas que o trainerIndex lhe lista. Quem gere
     * a Academia passa por cima. As rotas de gestão já têm a sua guarda de papel.
     */
    protected function authorizeTrainerSchedule(Request $request, AcademySchedule $schedule): void
    {
        if (!$request->routeIs('academy.trainer.schedule.*') || AcademyRecordScope::manages($request->user())) {
            return;
        }

        if (!$this->trainerOwnsSchedule($request->user(), $schedule)) {
            abort(403, 'Não tem acesso a este agendamento.');
        }
    }

    /**
     * LF-100495: sessão do formador = formador_id é a ficha dele, ou a turma é
     * uma das dele (principal ou adicional) ou global — como no trainerIndex.
     */
    protected function trainerOwnsSchedule($user, AcademySchedule $schedule): bool
    {
        $trainerId = AcademyRecordScope::trainerId($user);
        if ($trainerId === null) {
            return false;
        }

        if ($schedule->formador_id !== null && (int) $schedule->formador_id === $trainerId) {
            return true;
        }

        return $schedule->class_id !== null
            && AcademyClass::forTrainer($trainerId, includeGlobal: true)->whereKey($schedule->class_id)->exists();
    }

    /**
     * LF-100495: ao criar ou editar uma aula pela rota do formador, a turma tem
     * de ser uma das dele (ou global); o formulário só oferece essas.
     */
    protected function assertTrainerMayUseClass(Request $request, array $validated): void
    {
        if (!$request->routeIs('academy.trainer.schedule.*') || AcademyRecordScope::manages($request->user())) {
            return;
        }

        if ($validated['schedule_type'] !== 'aula' || empty($validated['class_id'])) {
            return;
        }

        $trainerId = AcademyRecordScope::trainerId($request->user());
        $allowed = $trainerId !== null
            && AcademyClass::forTrainer($trainerId, includeGlobal: true)->whereKey($validated['class_id'])->exists();

        if (!$allowed) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'class_id' => 'Só pode agendar aulas para as suas turmas.',
            ]);
        }
    }

    /**
     * Auto-assign all quizzes for a module to trainees in a class.
     *
     * Delegates to AcademyTestAutomationService so the exact same logic (and the
     * quiz-available notifications) is shared with the scheduled auto-send command
     * that fires when a training session ends (LF-258).
     */
    protected function autoAssignQuizzesForModule(AcademySchedule $schedule)
    {
        return app(AcademyTestAutomationService::class)
            ->assignModuleQuizzes($schedule, Auth::id());
    }
}
