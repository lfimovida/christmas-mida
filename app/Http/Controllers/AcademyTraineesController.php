<?php

namespace App\Http\Controllers;

use App\Models\AcademyTrainee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        ]);
    }

    public function show($id)
    {
        $trainee = AcademyTrainee::with([
            'candidate',
            'user',
            'enrollments.class.module',
            'enrollments.evaluations.module',
            'quizAttempts.quiz'
        ])->findOrFail($id);

        return Inertia::render('Academy/Trainees/Show', [
            'trainee' => $trainee,
        ]);
    }

    public function myProgress()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)
            ->with([
                'enrollments.class.module',
                'enrollments.evaluations.module',
                'quizAttempts.quiz.module'
            ])
            ->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        return Inertia::render('Academy/Trainee/Progress', [
            'trainee' => $trainee,
        ]);
    }
}
