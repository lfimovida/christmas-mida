<?php

namespace App\Http\Controllers;

use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyModule;
use App\Models\AcademyTrainer;
use App\Models\AcademyTrainee;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class AcademyQuizzesController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if ($trainer) {
            $quizzes = AcademyQuiz::where('formador_id', $trainer->id)
                ->with(['module', 'trainer.user'])
                ->orderBy('created_at', 'desc')
                ->get();
        } else {
            // AcademyDirector sees all
            $quizzes = AcademyQuiz::with(['module', 'trainer.user'])
                ->orderBy('created_at', 'desc')
                ->get();
        }

        return Inertia::render('Academy/Quizzes/Index', [
            'quizzes' => $quizzes,
        ]);
    }

    public function create()
    {
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::where('is_active', true)->with('user')->get();
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        return Inertia::render('Academy/Quizzes/Create', [
            'modules' => $modules,
            'trainer' => $trainer,
            'trainers' => $trainers,
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();
        
        // Determine formador_id: trainer uses their own ID, AcademyDirector can optionally specify one
        $formadorId = null;
        if ($trainer) {
            $formadorId = $trainer->id;
        } elseif ($user->hasRole('AcademyDirector')) {
            // AcademyDirector can specify a trainer or leave it null
            $formadorId = $request->formador_id ?: null;
        } else {
            return redirect()->back()->withErrors(['error' => 'Apenas formadores ou diretores da academia podem criar quizzes.']);
        }

        $validated = $request->validate([
            'module_id' => 'required|exists:academy_modules,id',
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'pontuacao_maxima' => 'required|numeric|min:1',
            'questions' => 'required|array|min:1',
            'questions.*.pergunta' => 'required|string',
            'questions.*.tipo' => 'required|in:multiple_choice,true_false,text',
            'questions.*.pontuacao' => 'required|numeric|min:0',
            'questions.*.ordem' => 'required|integer|min:0',
            'questions.*.options' => 'required_if:questions.*.tipo,multiple_choice,true_false|array',
            'questions.*.options.*.opcao' => 'required|string',
            'questions.*.options.*.is_correct' => 'required|boolean',
            'questions.*.options.*.ordem' => 'required|integer',
        ]);

        $quiz = AcademyQuiz::create([
            'module_id' => $validated['module_id'],
            'formador_id' => $formadorId,
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'] ?? null,
            'pontuacao_maxima' => $validated['pontuacao_maxima'],
            'is_active' => true,
        ]);

        // Create questions and options
        foreach ($validated['questions'] as $questionData) {
            $question = $quiz->questions()->create([
                'pergunta' => $questionData['pergunta'],
                'tipo' => $questionData['tipo'],
                'ordem' => $questionData['ordem'],
                'pontuacao' => $questionData['pontuacao'],
            ]);

            if (in_array($questionData['tipo'], ['multiple_choice', 'true_false']) && isset($questionData['options'])) {
                foreach ($questionData['options'] as $optionData) {
                    $question->options()->create([
                        'opcao' => $optionData['opcao'],
                        'is_correct' => $optionData['is_correct'],
                        'ordem' => $optionData['ordem'],
                    ]);
                }
            }
        }

        return redirect()->route('academy.quizzes.show', $quiz->id)->with('success', 'Quiz criado com sucesso.');
    }

    public function show($id)
    {
        $quiz = AcademyQuiz::with(['module', 'trainer.user', 'questions.options'])
            ->findOrFail($id);

        return Inertia::render('Academy/Quizzes/Show', [
            'quiz' => $quiz,
        ]);
    }

    public function edit($id)
    {
        $quiz = AcademyQuiz::with(['module', 'questions.options'])->findOrFail($id);
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();

        return Inertia::render('Academy/Quizzes/Edit', [
            'quiz' => $quiz,
            'modules' => $modules,
        ]);
    }

    public function update(Request $request, $id)
    {
        $quiz = AcademyQuiz::findOrFail($id);
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Only allow edit if user is AcademyDirector or the trainer who created the quiz
        if (!$user->hasRole('AcademyDirector') && (!$trainer || $quiz->formador_id !== $trainer->id)) {
            return redirect()->back()->withErrors(['error' => 'Não tem permissão para editar este quiz.']);
        }

        $validated = $request->validate([
            'module_id' => 'required|exists:academy_modules,id',
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'pontuacao_maxima' => 'required|numeric|min:1',
            'questions' => 'nullable|array',
            'questions.*.id' => 'nullable|integer',
            'questions.*.pergunta' => 'required|string',
            'questions.*.tipo' => 'required|in:multiple_choice,true_false,text',
            'questions.*.pontuacao' => 'required|numeric|min:0',
            'questions.*.ordem' => 'required|integer|min:0',
            'questions.*.options' => 'nullable|array',
            'questions.*.options.*.id' => 'nullable|integer',
            'questions.*.options.*.opcao' => 'required|string',
            'questions.*.options.*.is_correct' => 'required|boolean',
            'questions.*.options.*.ordem' => 'required|integer',
        ]);

        $quiz->update([
            'module_id' => $validated['module_id'],
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'] ?? null,
            'pontuacao_maxima' => $validated['pontuacao_maxima'],
        ]);

        // Update questions if provided
        if (isset($validated['questions'])) {
            $existingQuestionIds = $quiz->questions->pluck('id')->toArray();
            $updatedQuestionIds = [];

            foreach ($validated['questions'] as $questionData) {
                if (isset($questionData['id']) && in_array($questionData['id'], $existingQuestionIds)) {
                    // Update existing question
                    $question = $quiz->questions()->find($questionData['id']);
                    $question->update([
                        'pergunta' => $questionData['pergunta'],
                        'tipo' => $questionData['tipo'],
                        'ordem' => $questionData['ordem'],
                        'pontuacao' => $questionData['pontuacao'],
                    ]);
                    $updatedQuestionIds[] = $question->id;

                    // Update options
                    if (in_array($questionData['tipo'], ['multiple_choice', 'true_false']) && isset($questionData['options'])) {
                        $existingOptionIds = $question->options->pluck('id')->toArray();
                        $updatedOptionIds = [];

                        foreach ($questionData['options'] as $optionData) {
                            if (isset($optionData['id']) && in_array($optionData['id'], $existingOptionIds)) {
                                $option = $question->options()->find($optionData['id']);
                                $option->update([
                                    'opcao' => $optionData['opcao'],
                                    'is_correct' => $optionData['is_correct'],
                                    'ordem' => $optionData['ordem'],
                                ]);
                                $updatedOptionIds[] = $option->id;
                            } else {
                                $newOption = $question->options()->create([
                                    'opcao' => $optionData['opcao'],
                                    'is_correct' => $optionData['is_correct'],
                                    'ordem' => $optionData['ordem'],
                                ]);
                                $updatedOptionIds[] = $newOption->id;
                            }
                        }
                        // Delete removed options
                        $question->options()->whereNotIn('id', $updatedOptionIds)->delete();
                    }
                } else {
                    // Create new question
                    $question = $quiz->questions()->create([
                        'pergunta' => $questionData['pergunta'],
                        'tipo' => $questionData['tipo'],
                        'ordem' => $questionData['ordem'],
                        'pontuacao' => $questionData['pontuacao'],
                    ]);
                    $updatedQuestionIds[] = $question->id;

                    if (in_array($questionData['tipo'], ['multiple_choice', 'true_false']) && isset($questionData['options'])) {
                        foreach ($questionData['options'] as $optionData) {
                            $question->options()->create([
                                'opcao' => $optionData['opcao'],
                                'is_correct' => $optionData['is_correct'],
                                'ordem' => $optionData['ordem'],
                            ]);
                        }
                    }
                }
            }
            // Delete removed questions
            $quiz->questions()->whereNotIn('id', $updatedQuestionIds)->delete();
        }

        return redirect()->route('academy.quizzes.show', $quiz->id)->with('success', 'Quiz atualizado com sucesso.');
    }

    public function assign(Request $request, $id)
    {
        $quiz = AcademyQuiz::findOrFail($id);
        $user = Auth::user();

        $validated = $request->validate([
            'class_id' => 'nullable|exists:academy_classes,id',
            'trainee_ids' => 'nullable|array',
            'trainee_ids.*' => 'exists:academy_trainees,id',
            'available_from' => 'nullable|date',
            'available_until' => 'nullable|date|after_or_equal:available_from',
        ]);

        $assignmentsCreated = [];

        // Assign to class
        if (!empty($validated['class_id'])) {
            $assignment = AcademyQuizAssignment::create([
                'quiz_id' => $quiz->id,
                'class_id' => $validated['class_id'],
                'trainee_id' => null,
                'assigned_by' => $user->id,
                'available_from' => $validated['available_from'] ?? now(),
                'available_until' => $validated['available_until'] ?? null,
            ]);
            $assignmentsCreated[] = $assignment;
        }

        // Assign to specific trainees
        if (!empty($validated['trainee_ids'])) {
            foreach ($validated['trainee_ids'] as $traineeId) {
                $assignment = AcademyQuizAssignment::create([
                    'quiz_id' => $quiz->id,
                    'class_id' => null,
                    'trainee_id' => $traineeId,
                    'assigned_by' => $user->id,
                    'available_from' => $validated['available_from'] ?? now(),
                    'available_until' => $validated['available_until'] ?? null,
                ]);
                $assignmentsCreated[] = $assignment;
            }
        }

        // Send notifications
        foreach ($assignmentsCreated as $assignment) {
            $this->sendQuizAvailableNotifications($assignment, $quiz);
        }

        return redirect()->back()->with('success', 'Quiz atribuído com sucesso. Notificações enviadas.');
    }

    /**
     * Send quiz available notifications to trainees
     */
    protected function sendQuizAvailableNotifications(AcademyQuizAssignment $assignment, AcademyQuiz $quiz)
    {
        $trainees = $assignment->getTargetTrainees();

        foreach ($trainees as $trainee) {
            if (!$trainee || !$trainee->user) continue;

            try {
                $data = [
                    'trainee_name' => $trainee->user->name,
                    'quiz_title' => $quiz->titulo,
                    'quiz_description' => $quiz->descricao,
                    'module_name' => $quiz->module?->nome ?? 'N/A',
                    'available_from' => $assignment->available_from?->format('d/m/Y') ?? 'Agora',
                    'available_until' => $assignment->available_until?->format('d/m/Y') ?? 'Sem prazo',
                    'quiz_url' => route('academy.trainee.quizzes'),
                ];

                EmailNotificationService::send('quiz_available', $data, null, $trainee->user->email);
                
                Log::info('Quiz available notification sent', [
                    'trainee_id' => $trainee->id,
                    'quiz_id' => $quiz->id,
                ]);
            } catch (\Exception $e) {
                Log::warning('Failed to send quiz notification: ' . $e->getMessage(), [
                    'trainee_id' => $trainee->id,
                    'quiz_id' => $quiz->id,
                ]);
            }
        }

        // Mark notification as sent
        $assignment->update(['notification_sent' => true]);
    }

    public function traineeQuizzes()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        // Get enrolled class IDs
        $enrolledClassIds = AcademyClassEnrollment::where('trainee_id', $trainee->id)
            ->pluck('class_id')
            ->toArray();

        // Get quizzes assigned directly to trainee or to their enrolled classes
        $assignments = AcademyQuizAssignment::where(function ($query) use ($trainee, $enrolledClassIds) {
            $query->where('trainee_id', $trainee->id)
                ->orWhereIn('class_id', $enrolledClassIds);
        })
            ->with(['quiz.module', 'quiz.trainer.user'])
            ->get();

        // Filter to only available quizzes
        $quizzes = $assignments
            ->filter(fn($a) => $a->isAvailable() && $a->quiz && $a->quiz->is_active)
            ->map(fn($a) => [
                'quiz' => $a->quiz,
                'assignment' => $a,
                'available_until' => $a->available_until,
            ])
            ->unique(fn($item) => $item['quiz']->id)
            ->values();

        // Also get quiz attempts by this trainee
        $attempts = $trainee->quizAttempts()->with('quiz')->get()->keyBy('quiz_id');

        return Inertia::render('Academy/Trainee/Quizzes', [
            'quizzes' => $quizzes,
            'attempts' => $attempts,
        ]);
    }

    /**
     * Show quiz assignment form
     */
    public function showAssignForm($id)
    {
        $quiz = AcademyQuiz::with(['module', 'trainer.user', 'assignments.academyClass', 'assignments.trainee.user'])
            ->findOrFail($id);

        $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
        $trainees = AcademyTrainee::with(['user', 'candidate'])->get();

        return Inertia::render('Academy/Quizzes/Assign', [
            'quiz' => $quiz,
            'classes' => $classes,
            'trainees' => $trainees,
        ]);
    }
}
