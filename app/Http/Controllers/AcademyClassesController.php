<?php

namespace App\Http\Controllers;

use App\Models\AcademyClass;
use App\Models\AcademyModule;
use App\Models\AcademyTrainer;
use App\Models\AcademyTrainee;
use App\Models\AcademyClassEnrollment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AcademyClassesController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        
        // LF-100409 — a lista só mostra o nome do formador: o registo inteiro
        // levava IBAN, NIF e morada a todos os papéis da Academia.
        $query = AcademyClass::with(['trainer.user:id,name']);

        // Filter by status
        // - If status is explicitly provided (even if empty string), use it
        // - If status is not in request at all (null), default to empty string (show all)
        $statusFilter = '';
        if ($request->has('status')) {
            $statusFilter = $request->input('status');
            // Empty string means "show all", so don't filter
            if ($statusFilter !== '') {
                $query->where('status', $statusFilter);
            }
        }
        // No status parameter at all - default to empty string (show all)

        // Filter by tipo if provided
        if ($request->has('tipo') && $request->tipo !== '') {
            $query->where('tipo', $request->tipo);
        }
        
        $classes = $query->orderBy('start_date', 'desc')
            ->get()
            ->map(function ($class) use ($user, $isAcademyDirector) {
                // Add flag to indicate if class was created by Academy Director
                $class->is_academy_director_class = is_null($class->formador_id);
                // Check if current user created this class (Academy Director with null formador_id)
                $class->is_created_by_current_user = $isAcademyDirector && is_null($class->formador_id);
                return $class;
            });

        return Inertia::render('Academy/Classes/Index', [
            'classes' => $classes,
            'isAcademyDirector' => $isAcademyDirector,
            'filters' => [
                'tipo' => $request->tipo ?? '',
                'status' => $statusFilter ?? '',
            ],
        ]);
    }

    /**
     * Trainer index - shows classes where this trainer is assigned AND global classes (formador_id is null)
     */
    public function trainerIndex(Request $request)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        // Turmas em que dá formação (principal ou adicional) e as turmas globais
        // (formador_id null): as mesmas que abre (show), em que inscreve e que o
        // painel conta (LF-100824; antes a lista deixava as globais de fora).
        $query = AcademyClass::forTrainer($trainer->id, includeGlobal: true);

        // Filter by status
        // - If status is explicitly provided (even if empty string), use it
        // - If status is not in request at all (null), default to empty string (show all)
        $statusFilter = '';
        if ($request->has('status')) {
            $statusFilter = $request->input('status');
            // Empty string means "show all", so don't filter
            if ($statusFilter !== '') {
                $query->where('status', $statusFilter);
            }
        }
        // No status parameter at all - default to empty string (show all)

        // Filter by tipo if provided
        if ($request->has('tipo') && $request->tipo !== '') {
            $query->where('tipo', $request->tipo);
        }
        
        // LF-100409 — só o nome do formador (ver index()).
        $classes = $query->with(['trainer.user:id,name'])
            ->orderBy('start_date', 'desc')
            ->get()
            ->map(function ($class) use ($user, $isAcademyDirector) {
                // Add flag to indicate if class was created by Academy Director
                $class->is_academy_director_class = is_null($class->formador_id);
                // Check if current user created this class (Academy Director with null formador_id)
                $class->is_created_by_current_user = $isAcademyDirector && is_null($class->formador_id);
                return $class;
            });

        return Inertia::render('Academy/Classes/Index', [
            'classes' => $classes,
            'isTrainer' => true,
            'filters' => [
                'tipo' => $request->tipo ?? '',
                'status' => $statusFilter ?? '',
            ],
        ]);
    }

    public function create()
    {
        $trainers = AcademyTrainer::selectableInstructors();

        return Inertia::render('Academy/Classes/Create', [
            'trainers' => $trainers,
            'isTrainer' => false,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'additional_trainer_ids' => 'nullable|array',
            'additional_trainer_ids.*' => 'exists:academy_trainers,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
        ]);

        $additionalTrainerIds = $validated['additional_trainer_ids'] ?? [];
        unset($validated['additional_trainer_ids']);

        $class = AcademyClass::create($validated);
        $this->syncAdditionalTrainers($class, $additionalTrainerIds);

        return redirect()->route('academy.classes.index')->with('success', 'Turma criada com sucesso.');
    }

    /**
     * Trainer create - forces the formador to the logged-in trainer.
     */
    public function trainerCreate()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::with('user:id,name')->where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        return Inertia::render('Academy/Classes/Create', [
            'trainers' => [$trainer],
            'isTrainer' => true,
            'trainer' => $trainer,
        ]);
    }

    /**
     * Trainer store - creates a class tied to the logged-in trainer.
     */
    public function trainerStore(Request $request)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
        ]);

        AcademyClass::create(array_merge($validated, [
            'formador_id' => $trainer->id,
        ]));

        return redirect()->route('academy.trainer.classes.index')->with('success', 'Turma criada com sucesso.');
    }

    public function show(Request $request, $id)
    {
        $user = Auth::user();
        // LF-100398 — o ecrã só mostra nome e email das pessoas: carregar os
        // registos inteiros mandava para o browser NIF, CC, morada e IBAN.
        $class = AcademyClass::with([
            'trainer.user:id,name',
            'additionalTrainers.user:id,name',
            // LF-100440 — quem desistiu não aparece na lista da turma.
            'enrollments' => fn ($q) => $q->active(),
            'enrollments.trainee.user:id,name,email',
            'enrollments.trainee.candidate:id,nome_completo,email',
        ])->findOrFail($id);

        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        // LF-100398 — na rota do Formador, um formador só abre as turmas em que
        // dá formação (principal ou adicional) e as turmas globais, as mesmas em
        // que pode inscrever (trainerEnroll) e que o painel lhe lista.
        if ($request->routeIs('academy.trainer.classes.*') && !$isAcademyDirector) {
            $trainer = AcademyTrainer::where('user_id', $user->id)->first();
            $allowed = $trainer && AcademyClass::whereKey($class->id)
                ->forTrainer($trainer->id, includeGlobal: true)
                ->exists();
            if (!$allowed) {
                return redirect()->route('academy.trainer.classes.index')
                    ->with('error', 'Não tem acesso a esta turma.');
            }
        }

        // Add flag to indicate if class was created by Academy Director
        $class->is_academy_director_class = is_null($class->formador_id);
        // Check if current user created this class (Academy Director with null formador_id)
        $class->is_created_by_current_user = $isAcademyDirector && is_null($class->formador_id);

        // Trainer status is role-based, not "has an AcademyTrainer record": academy
        // directors now own a trainer record (so they can be assigned as instructors),
        // which must not make them look like trainers here.
        $isTrainer = $user->hasRole('Trainer');

        // A trainer may edit a turma they belong to (main or additional); a director may edit any.
        $canEdit = $isAcademyDirector;
        if (!$canEdit && $isTrainer) {
            $trainer = AcademyTrainer::where('user_id', $user->id)->first();
            $canEdit = $trainer && in_array($trainer->id, $class->allTrainerIds());
        }

        // Get trainees not enrolled in this class
        // (show() já só carrega as inscrições ativas: quem desistiu pode voltar a ser inscrito.)
        $enrolledTraineeIds = $class->enrollments->pluck('trainee_id')->toArray();
        // LF-100398 — só o que o seletor usa (id, nome, email).
        $availableTrainees = AcademyTrainee::with(['user:id,name,email', 'candidate:id,nome_completo,email'])
            ->whereNotIn('id', $enrolledTraineeIds)
            ->get(['id', 'user_id', 'candidate_id'])
            ->map(fn (AcademyTrainee $trainee) => [
                'id' => $trainee->id,
                'user' => $trainee->user?->only(['name', 'email']),
                'candidate' => $trainee->candidate?->only(['nome_completo', 'email']),
            ]);

        return Inertia::render('Academy/Classes/Show', [
            'class' => $class,
            'availableTrainees' => $availableTrainees,
            'isTrainer' => $isTrainer,
            'isAcademyDirector' => $isAcademyDirector,
            'canEdit' => $canEdit,
        ]);
    }

    public function enroll(Request $request, $id)
    {
        $class = AcademyClass::findOrFail($id);

        $validated = $request->validate([
            'trainee_ids' => 'required|array|min:1',
            'trainee_ids.*' => 'exists:academy_trainees,id',
        ]);

        foreach ($validated['trainee_ids'] as $traineeId) {
            if ($this->enrollOrReactivate((int) $id, (int) $traineeId)) {

                // Update trainee's current class and status
                $trainee = AcademyTrainee::with(['candidate', 'user'])->find($traineeId);
                if ($trainee) {
                    $updates = ['class_id' => $id, 'status' => 'in_training'];
                    if (!$trainee->training_start_date) {
                        $updates['training_start_date'] = now()->format('Y-m-d');
                    }
                    $trainee->update($updates);
                    if ($trainee->candidate && $trainee->candidate->status !== 'completed') {
                        $trainee->candidate->update(['status' => 'in_training']);
                    }

                    // LF-9 — avisa o formando, por email, da formação marcada.
                    $this->notifyTraineeEnrolled($class, $trainee);
                }
            }
        }

        return redirect()->back()->with('success', 'Formandos inscritos com sucesso.');
    }

    /**
     * LF-100440 — inscreve o formando na turma. Se já tem uma inscrição que
     * desistiu («dropped»), reativa-a (a chave única class_id+trainee_id não
     * admite outra linha e as tentativas de teste continuam ligadas a ela).
     * Devolve false quando já estava inscrito (nada a fazer).
     */
    private function enrollOrReactivate(int $classId, int $traineeId): bool
    {
        $existing = AcademyClassEnrollment::where('class_id', $classId)
            ->where('trainee_id', $traineeId)
            ->first();

        if (!$existing) {
            AcademyClassEnrollment::create([
                'class_id' => $classId,
                'trainee_id' => $traineeId,
                'enrollment_date' => now(),
                'attendance_count' => 0,
                'absences_count' => 0,
                'status' => 'enrolled',
            ]);

            return true;
        }

        if ($existing->status !== AcademyClassEnrollment::STATUS_DROPPED) {
            return false;
        }

        $existing->update([
            'status' => 'enrolled',
            'enrollment_date' => now(),
        ]);

        return true;
    }

    /**
     * LF-9 — avisa o formando, por email, de que foi inscrito numa turma e que a
     * formação está marcada / prestes a começar. Vai para o email do próprio
     * formando (form_email) e é gated pelas Definições de Email. Best effort:
     * uma falha no email nunca parte a inscrição.
     */
    private function notifyTraineeEnrolled(AcademyClass $class, AcademyTrainee $trainee): void
    {
        // LF-100253 — «tens formação marcada» só faz sentido numa turma que ainda
        // vai acontecer ou está a decorrer: inscrever alguém numa turma cancelada
        // ou já concluída (acerto de registos) não avisa o formando.
        if (in_array($class->status, ['cancelled', 'completed'], true)) {
            return;
        }

        $email = $trainee->user?->email ?? $trainee->candidate?->email;
        if (!$email) {
            return;
        }

        try {
            \App\Services\EmailNotificationService::send('trainee_enrolled_in_class', [
                'trainee_name' => $trainee->user?->name ?? $trainee->candidate?->nome_completo ?? 'Formando',
                'class_name' => $class->nome,
                'start_date' => $class->start_date?->format('d/m/Y'),
                'end_date' => $class->end_date?->format('d/m/Y'),
                // Numa turma que já arrancou o email diz «começou em», não «vai começar em».
                'already_started' => $class->start_date !== null
                    && $class->start_date->toDateString() <= now(AcademyClass::CALENDAR_TIMEZONE)->toDateString(),
                'trainer_name' => $class->trainer?->user?->name,
                'url' => route('academy.trainee.formacao'),
            ], $class, $email);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('LF-9: falha ao enviar email de inscrição na turma ao formando: '.$e->getMessage(), [
                'class_id' => $class->id,
                'trainee_id' => $trainee->id,
            ]);
        }
    }

    public function unenroll($id, $enrollmentId)
    {
        $enrollment = AcademyClassEnrollment::where('id', $enrollmentId)
            ->where('class_id', $id)
            ->firstOrFail();

        $traineeId = $enrollment->trainee_id;

        // Reset trainee's current class
        AcademyTrainee::where('id', $traineeId)
            ->where('class_id', $id)
            ->update(['class_id' => null]);

        // LF-100440 — «desistiu»: a inscrição fica (com as tentativas de teste e
        // as notas); só deixa de contar como estando na turma.
        $enrollment->update(['status' => AcademyClassEnrollment::STATUS_DROPPED]);

        // Revert status to 'registered' if no active enrollments remain
        $remaining = AcademyClassEnrollment::where('trainee_id', $traineeId)
            ->where('status', 'enrolled')
            ->count();

        if ($remaining === 0) {
            $trainee = AcademyTrainee::with('candidate')->find($traineeId);
            if ($trainee) {
                $trainee->update(['status' => 'registered']);
                if ($trainee->candidate && $trainee->candidate->status !== 'completed') {
                    $trainee->candidate->update(['status' => 'registered']);
                }
            }
        }

        return redirect()->back()->with('success', 'Formando removido da turma.');
    }

    /**
     * Trainer enroll - for their own classes AND global classes (formador_id is null).
     */
    public function trainerEnroll(Request $request, $id)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        // Allow enrollment in trainer's own classes (main or additional) OR global classes
        $class = AcademyClass::where('id', $id)
            ->forTrainer($trainer->id, includeGlobal: true)
            ->firstOrFail();

        $validated = $request->validate([
            'trainee_ids' => 'required|array|min:1',
            'trainee_ids.*' => 'exists:academy_trainees,id',
        ]);

        foreach ($validated['trainee_ids'] as $traineeId) {
            if ($this->enrollOrReactivate($class->id, (int) $traineeId)) {

                // Update trainee's current class and status
                $trainee = AcademyTrainee::with(['candidate', 'user'])->find($traineeId);
                if ($trainee) {
                    $updates = ['class_id' => $class->id, 'status' => 'in_training'];
                    if (!$trainee->training_start_date) {
                        $updates['training_start_date'] = now()->format('Y-m-d');
                    }
                    $trainee->update($updates);
                    if ($trainee->candidate && $trainee->candidate->status !== 'completed') {
                        $trainee->candidate->update(['status' => 'in_training']);
                    }

                    // LF-9 — avisa o formando, por email, da formação marcada.
                    $this->notifyTraineeEnrolled($class, $trainee);
                }
            }
        }

        return redirect()->back()->with('success', 'Formandos inscritos com sucesso.');
    }

    /**
     * Trainer unenroll - for their own classes AND global classes (formador_id is null).
     */
    public function trainerUnenroll($id, $enrollmentId)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        // Allow unenrollment from trainer's own classes (main or additional) OR global classes
        $class = AcademyClass::where('id', $id)
            ->forTrainer($trainer->id, includeGlobal: true)
            ->firstOrFail();

        $enrollment = AcademyClassEnrollment::where('id', $enrollmentId)
            ->where('class_id', $class->id)
            ->firstOrFail();

        $traineeId = $enrollment->trainee_id;

        AcademyTrainee::where('id', $traineeId)
            ->where('class_id', $class->id)
            ->update(['class_id' => null]);

        // LF-100440 — «desistiu»: a inscrição fica (com as tentativas de teste e
        // as notas); só deixa de contar como estando na turma.
        $enrollment->update(['status' => AcademyClassEnrollment::STATUS_DROPPED]);

        // Revert status to 'registered' if no active enrollments remain
        $remaining = AcademyClassEnrollment::where('trainee_id', $traineeId)
            ->where('status', 'enrolled')
            ->count();

        if ($remaining === 0) {
            $trainee = AcademyTrainee::with('candidate')->find($traineeId);
            if ($trainee) {
                $trainee->update(['status' => 'registered']);
                if ($trainee->candidate && $trainee->candidate->status !== 'completed') {
                    $trainee->candidate->update(['status' => 'registered']);
                }
            }
        }

        return redirect()->back()->with('success', 'Formando removido da turma.');
    }

    public function edit(Request $request, $id)
    {
        $class = AcademyClass::with('additionalTrainers')->findOrFail($id);
        $isTrainerContext = $request->routeIs('academy.trainer.classes.*');

        // Trainers may only edit turmas they belong to (main or additional).
        if ($isTrainerContext && !$this->trainerOwnsClass($class)) {
            return redirect()->route('academy.trainer.classes.index')
                ->with('error', 'Não tem acesso a esta turma.');
        }

        // Trainers don't manage the instructor roster from the edit form, so only
        // directors need the selectable-instructors list.
        $trainers = $isTrainerContext ? [] : AcademyTrainer::selectableInstructors();

        return Inertia::render('Academy/Classes/Edit', [
            'class' => $class,
            'trainers' => $trainers,
            'additional_trainer_ids' => $class->additionalTrainers->pluck('id'),
            'isTrainer' => $isTrainerContext,
        ]);
    }

    public function update(Request $request, $id)
    {
        $class = AcademyClass::findOrFail($id);
        $isTrainerContext = $request->routeIs('academy.trainer.classes.*');

        if ($isTrainerContext && !$this->trainerOwnsClass($class)) {
            return redirect()->route('academy.trainer.classes.index')
                ->with('error', 'Não tem acesso a esta turma.');
        }

        $rules = [
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
        ];

        // Only directors can reassign the instructor roster.
        if (!$isTrainerContext) {
            $rules['formador_id'] = 'nullable|exists:academy_trainers,id';
            $rules['additional_trainer_ids'] = 'nullable|array';
            $rules['additional_trainer_ids.*'] = 'exists:academy_trainers,id';
        }

        $validated = $request->validate($rules);

        $additionalTrainerIds = $validated['additional_trainer_ids'] ?? null;
        unset($validated['additional_trainer_ids']);

        $class->update($validated);

        if (!$isTrainerContext) {
            $this->syncAdditionalTrainers($class, $additionalTrainerIds ?? []);
        }

        $showRoute = $isTrainerContext ? 'academy.trainer.classes.show' : 'academy.classes.show';

        return redirect()->route($showRoute, $id)->with('success', 'Turma atualizada com sucesso.');
    }

    /**
     * Whether the logged-in trainer belongs to the given turma (main or additional).
     */
    protected function trainerOwnsClass(AcademyClass $class): bool
    {
        $trainer = AcademyTrainer::where('user_id', Auth::id())->first();

        return $trainer && in_array($trainer->id, $class->allTrainerIds());
    }

    /**
     * Sync a turma's additional trainers, never duplicating the main formador_id.
     */
    protected function syncAdditionalTrainers(AcademyClass $class, array $trainerIds): void
    {
        $ids = collect($trainerIds)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->reject(fn ($id) => (int) $id === (int) $class->formador_id)
            ->unique()
            ->values()
            ->all();

        $class->additionalTrainers()->sync($ids);
    }
}
