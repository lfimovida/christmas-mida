<?php

namespace App\Http\Controllers;

use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\RoleHistory;
use Carbon\Carbon;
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

    /**
     * Trainer index - only shows trainees enrolled in classes where this trainer is assigned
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

        // Get classes where this trainer is assigned
        $trainerClassIds = AcademyClass::where('formador_id', $trainer->id)->pluck('id')->toArray();

        // Get trainees enrolled in trainer's classes
        $query = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->whereIn('class_id', $trainerClassIds);
        })->with(['candidate', 'user']);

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
        $userRole = $user->roles->first()?->name;

        // Check if user is a trainer (not AcademyDirector or other admin roles)
        $isTrainer = $userRole === 'Trainer';

        if ($isTrainer) {
            // For trainers, verify they can view this trainee
            $trainer = AcademyTrainer::where('user_id', $user->id)->first();

            if (!$trainer) {
                return redirect()->route('homepage')->with('error', 'Não é formador.');
            }

            // Get classes where this trainer is assigned
            $trainerClassIds = AcademyClass::where('formador_id', $trainer->id)->pluck('id')->toArray();

            // Check if trainee is enrolled in any of the trainer's classes
            $trainee = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
                $q->whereIn('class_id', $trainerClassIds);
            })
            ->with([
                'candidate',
                'user',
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
                'candidate',
                'user',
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

        return Inertia::render('Academy/Trainees/Show', [
            'trainee' => $trainee,
            'canComplete' => $canComplete,
        ]);
    }

    public function myProgress()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)
            ->with([
                'candidate',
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
            ->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        return Inertia::render('Academy/Trainee/Progress', [
            'trainee' => $trainee,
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

        $request->validate([
            'target_role' => 'required|in:Consultant,TeamDirector,JuniorDistrictDirector',
        ]);

        $targetRole = $request->target_role;
        $today = Carbon::now()->format('Y-m-d');

        // 1. Update trainee status and end date
        $trainee->update(['status' => 'completed', 'training_end_date' => $today]);

        // 2. Update linked candidate status
        if ($trainee->candidate) {
            $trainee->candidate->update(['status' => 'completed']);
        }

        // 3. Close current RoleHistory entry
        $currentRH = RoleHistory::where('user_id', $trainee->user_id)->whereNull('end_date')->first();
        if ($currentRH) {
            $currentRH->update(['end_date' => $today]);
        }

        // 4. Create new RoleHistory entry for target role
        RoleHistory::create([
            'user_id'            => $trainee->user_id,
            'role_name'          => $targetRole,
            'start_date'         => $today,
            'end_date'           => null,
            'changed_by_user_id' => $authUser->id,
            'notes'              => 'Transição após conclusão da formação na Academia.',
        ]);

        // 5. Sync Spatie role
        $trainee->user->syncRoles([$targetRole]);

        return redirect()->back()->with('success', 'Formação concluída com sucesso!');
    }
}
