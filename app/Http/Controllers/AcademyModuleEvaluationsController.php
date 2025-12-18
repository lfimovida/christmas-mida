<?php

namespace App\Http\Controllers;

use App\Models\AcademyModuleEvaluation;
use App\Models\AcademyClassEnrollment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AcademyModuleEvaluationsController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'enrollment_id' => 'required|exists:academy_class_enrollments,id',
            'module_id' => 'required|exists:academy_modules,id',
            'evaluation_type' => 'required|in:quiz,direct_grade',
            'quiz_attempt_id' => 'nullable|required_if:evaluation_type,quiz|exists:academy_quiz_attempts,id',
            'grade' => 'nullable|required_if:evaluation_type,direct_grade|numeric|min:0|max:100',
            'notes' => 'nullable|string',
        ]);

        $evaluation = AcademyModuleEvaluation::updateOrCreate(
            [
                'enrollment_id' => $validated['enrollment_id'],
                'module_id' => $validated['module_id'],
            ],
            [
                'evaluation_type' => $validated['evaluation_type'],
                'quiz_attempt_id' => $validated['quiz_attempt_id'] ?? null,
                'grade' => $validated['grade'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'evaluated_by' => Auth::id(),
                'evaluation_date' => now(),
            ]
        );

        return redirect()->back()->with('success', 'Avaliação criada com sucesso.');
    }

    public function createDirectGrade(Request $request)
    {
        $validated = $request->validate([
            'enrollment_id' => 'required|exists:academy_class_enrollments,id',
            'module_id' => 'required|exists:academy_modules,id',
            'grade' => 'required|numeric|min:0|max:100',
            'notes' => 'nullable|string',
        ]);

        $evaluation = AcademyModuleEvaluation::updateOrCreate(
            [
                'enrollment_id' => $validated['enrollment_id'],
                'module_id' => $validated['module_id'],
            ],
            [
                'evaluation_type' => 'direct_grade',
                'grade' => $validated['grade'],
                'notes' => $validated['notes'] ?? null,
                'evaluated_by' => Auth::id(),
                'evaluation_date' => now(),
            ]
        );

        return redirect()->back()->with('success', 'Nota direta atribuída com sucesso.');
    }

    public function update(Request $request, $id)
    {
        $evaluation = AcademyModuleEvaluation::findOrFail($id);

        $validated = $request->validate([
            'grade' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string',
        ]);

        $evaluation->update($validated);

        return redirect()->back()->with('success', 'Avaliação atualizada com sucesso.');
    }
}
