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
        
        $query = AcademyClass::with(['trainer.user']);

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

        // Get classes where this trainer is assigned
        $query = AcademyClass::where('formador_id', $trainer->id);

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
        
        $classes = $query->with(['trainer.user'])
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
        $trainers = AcademyTrainer::where('is_active', true)->with('user')->get();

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
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
        ]);

        AcademyClass::create($validated);

        return redirect()->route('academy.classes.index')->with('success', 'Turma criada com sucesso.');
    }

    /**
     * Trainer create - forces the formador to the logged-in trainer.
     */
    public function trainerCreate()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::with('user')->where('user_id', $user->id)->first();

        // Auto-create record if needed for a Trainer role
        $userRole = $user->roles->first()?->name;
        if (!$trainer && $userRole === 'Trainer') {
            $trainer = AcademyTrainer::create([
                'user_id' => $user->id,
                'is_active' => true,
            ])->load('user');
        }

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

    public function show($id)
    {
        $user = Auth::user();
        $class = AcademyClass::with([
            'trainer.user',
            'enrollments.trainee.user',
            'enrollments.trainee.candidate',
        ])->findOrFail($id);

        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        
        // Add flag to indicate if class was created by Academy Director
        $class->is_academy_director_class = is_null($class->formador_id);
        // Check if current user created this class (Academy Director with null formador_id)
        $class->is_created_by_current_user = $isAcademyDirector && is_null($class->formador_id);

        $isTrainer = AcademyTrainer::where('user_id', $user->id)->exists();

        // Get trainees not enrolled in this class
        $enrolledTraineeIds = $class->enrollments->pluck('trainee_id')->toArray();
        $availableTrainees = AcademyTrainee::with(['user', 'candidate'])
            ->whereNotIn('id', $enrolledTraineeIds)
            ->get();

        return Inertia::render('Academy/Classes/Show', [
            'class' => $class,
            'availableTrainees' => $availableTrainees,
            'isTrainer' => $isTrainer,
            'isAcademyDirector' => $isAcademyDirector,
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
            // Check if already enrolled
            $existing = AcademyClassEnrollment::where('class_id', $id)
                ->where('trainee_id', $traineeId)
                ->first();

            if (!$existing) {
                AcademyClassEnrollment::create([
                    'class_id' => $id,
                    'trainee_id' => $traineeId,
                    'enrollment_date' => now(),
                    'attendance_count' => 0,
                    'absences_count' => 0,
                    'status' => 'enrolled',
                ]);

                // Update trainee's current class and status
                $trainee = AcademyTrainee::with('candidate')->find($traineeId);
                if ($trainee) {
                    $updates = ['class_id' => $id, 'status' => 'in_training'];
                    if (!$trainee->training_start_date) {
                        $updates['training_start_date'] = now()->format('Y-m-d');
                    }
                    $trainee->update($updates);
                    if ($trainee->candidate && $trainee->candidate->status !== 'completed') {
                        $trainee->candidate->update(['status' => 'in_training']);
                    }
                }
            }
        }

        return redirect()->back()->with('success', 'Formandos inscritos com sucesso.');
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

        $enrollment->delete();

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

        // Allow enrollment in trainer's own classes OR global classes (formador_id is null)
        $class = AcademyClass::where('id', $id)
            ->where(function ($query) use ($trainer) {
                $query->where('formador_id', $trainer->id)
                      ->orWhereNull('formador_id'); // Global classes
            })
            ->firstOrFail();

        $validated = $request->validate([
            'trainee_ids' => 'required|array|min:1',
            'trainee_ids.*' => 'exists:academy_trainees,id',
        ]);

        foreach ($validated['trainee_ids'] as $traineeId) {
            $existing = AcademyClassEnrollment::where('class_id', $class->id)
                ->where('trainee_id', $traineeId)
                ->first();

            if (!$existing) {
                AcademyClassEnrollment::create([
                    'class_id' => $class->id,
                    'trainee_id' => $traineeId,
                    'enrollment_date' => now(),
                    'attendance_count' => 0,
                    'absences_count' => 0,
                    'status' => 'enrolled',
                ]);

                // Update trainee's current class and status
                $trainee = AcademyTrainee::with('candidate')->find($traineeId);
                if ($trainee) {
                    $updates = ['class_id' => $class->id, 'status' => 'in_training'];
                    if (!$trainee->training_start_date) {
                        $updates['training_start_date'] = now()->format('Y-m-d');
                    }
                    $trainee->update($updates);
                    if ($trainee->candidate && $trainee->candidate->status !== 'completed') {
                        $trainee->candidate->update(['status' => 'in_training']);
                    }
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

        // Allow unenrollment from trainer's own classes OR global classes (formador_id is null)
        $class = AcademyClass::where('id', $id)
            ->where(function ($query) use ($trainer) {
                $query->where('formador_id', $trainer->id)
                      ->orWhereNull('formador_id'); // Global classes
            })
            ->firstOrFail();

        $enrollment = AcademyClassEnrollment::where('id', $enrollmentId)
            ->where('class_id', $class->id)
            ->firstOrFail();

        $traineeId = $enrollment->trainee_id;

        AcademyTrainee::where('id', $traineeId)
            ->where('class_id', $class->id)
            ->update(['class_id' => null]);

        $enrollment->delete();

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

    public function edit($id)
    {
        $class = AcademyClass::findOrFail($id);
        $trainers = AcademyTrainer::where('is_active', true)->with('user')->get();

        return Inertia::render('Academy/Classes/Edit', [
            'class' => $class,
            'trainers' => $trainers,
        ]);
    }

    public function update(Request $request, $id)
    {
        $class = AcademyClass::findOrFail($id);

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
        ]);

        $class->update($validated);

        return redirect()->route('academy.classes.show', $id)->with('success', 'Turma atualizada com sucesso.');
    }
}
