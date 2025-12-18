<?php

namespace App\Http\Controllers;

use App\Models\AcademyClass;
use App\Models\AcademyModule;
use App\Models\AcademyTrainer;
use App\Models\AcademyTrainee;
use App\Models\AcademyClassEnrollment;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AcademyClassesController extends Controller
{
    public function index()
    {
        $classes = AcademyClass::with(['trainer.user'])
            ->orderBy('start_date', 'desc')
            ->get();

        return Inertia::render('Academy/Classes/Index', [
            'classes' => $classes,
        ]);
    }

    public function create()
    {
        $trainers = AcademyTrainer::where('is_active', true)->with('user')->get();

        return Inertia::render('Academy/Classes/Create', [
            'trainers' => $trainers,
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

    public function show($id)
    {
        $class = AcademyClass::with([
            'trainer.user',
            'enrollments.trainee.user',
            'enrollments.trainee.candidate',
        ])->findOrFail($id);

        // Get trainees not enrolled in this class
        $enrolledTraineeIds = $class->enrollments->pluck('trainee_id')->toArray();
        $availableTrainees = AcademyTrainee::with(['user', 'candidate'])
            ->whereNotIn('id', $enrolledTraineeIds)
            ->get();

        return Inertia::render('Academy/Classes/Show', [
            'class' => $class,
            'availableTrainees' => $availableTrainees,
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

                // Update trainee's current class
                AcademyTrainee::where('id', $traineeId)->update(['class_id' => $id]);
            }
        }

        return redirect()->back()->with('success', 'Formandos inscritos com sucesso.');
    }

    public function unenroll($id, $enrollmentId)
    {
        $enrollment = AcademyClassEnrollment::where('id', $enrollmentId)
            ->where('class_id', $id)
            ->firstOrFail();

        // Reset trainee's current class
        AcademyTrainee::where('id', $enrollment->trainee_id)
            ->where('class_id', $id)
            ->update(['class_id' => null]);

        $enrollment->delete();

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
