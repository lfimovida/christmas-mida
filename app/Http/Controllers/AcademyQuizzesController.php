<?php

namespace App\Http\Controllers;

use App\Models\AcademyQuiz;
use App\Models\AcademyQuizSection;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyModule;
use App\Models\AcademyTrainer;
use App\Models\AcademyTrainee;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Services\EmailNotificationService;
use App\Support\AcademyRecordScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class AcademyQuizzesController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        if ($trainer) {
            // Os testes dele e os do diretor da academia (formador_id null), os
            // mesmos que show() lhe abre (Q9 do André, 07/11) e que o painel conta
            // (LF-100824). Os de outros formadores não.
            $quizzes = AcademyQuiz::where(fn ($q) => $q->where('formador_id', $trainer->id)->orWhereNull('formador_id'))
                ->with(['module', 'trainer.user:id,name', 'questions'])
                ->withCount('questions')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($quiz) use ($user, $isAcademyDirector, $trainer) {
                    // Add flag to indicate if quiz was created by Academy Director
                    $quiz->is_academy_director_quiz = is_null($quiz->formador_id);
                    // Check if current user created this quiz
                    $quiz->is_created_by_current_user = ($isAcademyDirector && is_null($quiz->formador_id))
                        || ($trainer && $quiz->formador_id == $trainer->id);
                    return $quiz;
                });
        } elseif (request()->routeIs('academy.trainer.quizzes.*') && !AcademyRecordScope::manages($user)) {
            // LF-100495 (auditoria #41): um Trainer sem ficha de formador não tem
            // testes seus; antes caía no ramo de baixo e via todos (como nos rascunhos).
            $quizzes = collect();
        } else {
            // AcademyDirector sees all
            $quizzes = AcademyQuiz::with(['module', 'trainer.user:id,name', 'questions'])
                ->withCount('questions')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($quiz) use ($user, $isAcademyDirector, $trainer) {
                    // Add flag to indicate if quiz was created by Academy Director
                    $quiz->is_academy_director_quiz = is_null($quiz->formador_id);
                    // Check if current user created this quiz
                    $quiz->is_created_by_current_user = ($isAcademyDirector && is_null($quiz->formador_id))
                        || ($trainer && $quiz->formador_id == $trainer->id);
                    return $quiz;
                });
        }

        return Inertia::render('Academy/Quizzes/Index', [
            'quizzes' => $quizzes,
            'isTrainer' => $trainer ? true : false,
            'isAcademyDirector' => $isAcademyDirector,
        ]);
    }

    public function create()
    {
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::where('is_active', true)->with('user:id,name')->get();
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
        } elseif ($user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin'])) {
            // AcademyDirector / CEO / SuperAdmin can specify a trainer or leave it null
            $formadorId = $request->formador_id ?: null;
        } else {
            return redirect()->back()->withErrors(['error' => 'Apenas formadores ou diretores da academia podem criar testes de avaliação.']);
        }

        // Validation for final quizzes only
        $validated = $request->validate([
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'module_id' => 'required|exists:academy_modules,id',
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'pontuacao_maxima' => 'required|numeric|min:1',
            'sections' => 'nullable|array',
            'sections.*.id' => 'nullable|integer',
            'sections.*.titulo' => 'nullable|string|max:255',
            'sections.*.descricao' => 'nullable|string',
            'sections.*.ordem' => 'required|integer|min:0',
            'questions' => 'required|array|min:1',
            'questions.*.pergunta' => 'required|string',
            'questions.*.tipo' => 'required|in:multiple_choice,true_false,text',
            'questions.*.pontuacao' => 'required|numeric|min:0',
            'questions.*.ordem' => 'required|integer|min:0',
            'questions.*.section_id' => 'nullable|integer',
            'questions.*.options' => 'required_if:questions.*.tipo,multiple_choice,true_false|array',
            'questions.*.options.*.opcao' => 'required|string',
            'questions.*.options.*.is_correct' => 'required|boolean',
            'questions.*.options.*.is_other_option' => 'nullable|boolean',
            'questions.*.options.*.ordem' => 'required|integer',
        ]);

        // Validate that each question has at most one "Other" option
        if (isset($validated['questions']) && is_array($validated['questions'])) {
            foreach ($validated['questions'] as $index => $questionData) {
                if (isset($questionData['options']) && is_array($questionData['options'])) {
                    $otherOptionCount = collect($questionData['options'])
                        ->filter(fn($opt) => isset($opt['is_other_option']) && $opt['is_other_option'] === true)
                        ->count();

                    if ($otherOptionCount > 1) {
                        return redirect()->back()
                            ->withErrors(['questions' => "A pergunta " . ($index + 1) . " tem múltiplas opções 'Outro'. Apenas uma opção 'Outro' é permitida por pergunta."])
                            ->withInput();
                    }
                }
            }
        }

        // Validate that sum of question points equals maximum points
        if (isset($validated['questions']) && count($validated['questions']) > 0) {
            $totalPoints = array_sum(array_column($validated['questions'], 'pontuacao'));
            if ($totalPoints != $validated['pontuacao_maxima']) {
                return redirect()->back()
                    ->withErrors(['pontuacao_maxima' => "A soma das pontuações das perguntas ({$totalPoints}) não corresponde à pontuação máxima definida ({$validated['pontuacao_maxima']})."])
                    ->withInput();
            }
        }

        $quiz = AcademyQuiz::create([
            'module_id' => $validated['module_id'],
            'formador_id' => $formadorId,
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'] ?? null,
            'pontuacao_maxima' => $validated['pontuacao_maxima'],
            'is_active' => true,
        ]);

        // Create sections first
        $sectionMap = []; // Maps temporary section IDs to database IDs
        if (isset($validated['sections']) && is_array($validated['sections'])) {
            foreach ($validated['sections'] as $sectionData) {
                $section = $quiz->sections()->create([
                    'titulo' => $sectionData['titulo'] ?? null,
                    'descricao' => $sectionData['descricao'] ?? null,
                    'ordem' => $sectionData['ordem'],
                ]);
                // Map the temporary ID from frontend to the database ID
                if (isset($sectionData['id'])) {
                    $sectionMap[(string) $sectionData['id']] = $section->id;
                }
            }
        }

        // Create questions and options (only if provided)
        if (isset($validated['questions']) && is_array($validated['questions'])) {
            foreach ($validated['questions'] as $questionData) {
                // Map section_id from temporary ID to database ID (null when the quiz has no sections)
                $sectionId = null;
                if (isset($questionData['section_id']) && $questionData['section_id']) {
                    $tempSectionId = (string) $questionData['section_id'];
                    $sectionId = $sectionMap[$tempSectionId] ?? null;
                    // If not found, maybe it is already a DB id (editing)
                    if (!$sectionId && is_numeric($questionData['section_id'])) {
                        $sectionId = (int) $questionData['section_id'];
                    }
                }

                $question = $quiz->questions()->create([
                    'pergunta' => $questionData['pergunta'],
                    'tipo' => $questionData['tipo'],
                    'ordem' => $questionData['ordem'],
                    'pontuacao' => $questionData['pontuacao'],
                    'section_id' => $sectionId,
                ]);

                if (in_array($questionData['tipo'], ['multiple_choice', 'true_false']) && isset($questionData['options'])) {
                    foreach ($questionData['options'] as $optionData) {
                        $question->options()->create([
                            'opcao' => $optionData['opcao'] ?? '',
                            'is_correct' => $optionData['is_correct'],
                            'is_other_option' => $optionData['is_other_option'] ?? false,
                            'ordem' => $optionData['ordem'],
                        ]);
                    }
                }
            }
        }

        // Detect if we're in the trainer context based on the route name
        $isTrainerContext = $request->routeIs('academy.trainer.quizzes.*');
        $routePrefix = $isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

        return redirect()->route($routePrefix . '.show', $quiz->id)->with('success', 'Teste de avaliação criado com sucesso.');
    }

    public function show(Request $request, $id)
    {
        $user = Auth::user();
        $quiz = AcademyQuiz::with(['module', 'trainer.user:id,name', 'sections.questions.options', 'questions.options'])
            ->findOrFail($id);

        // LF-100495 (auditoria #41; decisão do André 07/11): o formador vê os
        // testes dele e os do diretor da academia (formador_id null), com a chave:
        // estes são atribuídos às turmas dele e é ele quem os corrige. Os de
        // outros formadores não.
        if ($this->trainerScoped($request)
            && $quiz->formador_id !== null
            && !AcademyRecordScope::ownsByFormador($user, $quiz->formador_id)) {
            abort(403, 'Não tem acesso a este teste de avaliação.');
        }

        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Add flag to indicate if quiz was created by Academy Director
        $quiz->is_academy_director_quiz = is_null($quiz->formador_id);
        // Check if current user created this quiz
        $quiz->is_created_by_current_user = ($isAcademyDirector && is_null($quiz->formador_id))
            || ($trainer && $quiz->formador_id == $trainer->id);

        $isTrainer = $user->hasRole('Trainer');

        return Inertia::render('Academy/Quizzes/Show', [
            'quiz' => $quiz,
            'isAcademyDirector' => $isAcademyDirector,
            'isTrainer' => $isTrainer,
        ]);
    }

    public function edit(Request $request, $id)
    {
        $user = Auth::user();
        $quiz = AcademyQuiz::with(['module', 'sections.questions.options', 'questions.options'])->findOrFail($id);

        // LF-100495 (auditoria #41): a página de edição traz a chave de respostas;
        // na rota do formador abre só para o dono, como o update().
        $this->authorizeTrainerOwnsQuiz($request, $quiz);
        
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        
        // Add flag to indicate if quiz was created by Academy Director
        $quiz->is_academy_director_quiz = is_null($quiz->formador_id);
        // Check if current user created this quiz (Academy Director with null formador_id)
        $quiz->is_created_by_current_user = $isAcademyDirector && is_null($quiz->formador_id);
        
        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::where('is_active', true)->with('user:id,name')->get();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        return Inertia::render('Academy/Quizzes/Edit', [
            'quiz' => $quiz,
            'modules' => $modules,
            'trainer' => $trainer,
            'trainers' => $trainers,
        ]);
    }

    public function update(Request $request, $id)
    {
        $quiz = AcademyQuiz::findOrFail($id);
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Only allow edit if user is AcademyDirector or the trainer who created the quiz
        if (!$user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin']) && (!$trainer || $quiz->formador_id !== $trainer->id)) {
            return redirect()->back()->withErrors(['error' => 'Não tem permissão para editar este quiz.']);
        }

        // Validation rules for final quizzes
        $validationRules = [
            'module_id' => 'required|exists:academy_modules,id',
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'pontuacao_maxima' => 'required|numeric|min:1',
            'sections' => 'nullable|array',
            'sections.*.id' => 'nullable|integer',
            'sections.*.titulo' => 'nullable|string|max:255',
            'sections.*.descricao' => 'nullable|string',
            'sections.*.ordem' => 'required|integer|min:0',
            'questions' => 'required|array|min:1',
            'questions.*.id' => 'nullable|integer',
            'questions.*.pergunta' => 'required|string',
            'questions.*.tipo' => 'required|in:multiple_choice,true_false,text',
            'questions.*.pontuacao' => 'required|numeric|min:0',
            'questions.*.ordem' => 'required|integer|min:0',
            'questions.*.section_id' => 'nullable|integer',
            'questions.*.options' => 'nullable|array',
            'questions.*.options.*.id' => 'nullable|integer',
            'questions.*.options.*.opcao' => 'required|string',
            'questions.*.options.*.is_correct' => 'required|boolean',
            'questions.*.options.*.is_other_option' => 'nullable|boolean',
            'questions.*.options.*.ordem' => 'required|integer',
        ];

        $validated = $request->validate($validationRules);

        // Validate that each question has at most one "Other" option
        if (isset($validated['questions']) && is_array($validated['questions'])) {
            foreach ($validated['questions'] as $index => $questionData) {
                if (isset($questionData['options']) && is_array($questionData['options'])) {
                    $otherOptionCount = collect($questionData['options'])
                        ->filter(fn($opt) => isset($opt['is_other_option']) && $opt['is_other_option'] === true)
                        ->count();

                    if ($otherOptionCount > 1) {
                        return redirect()->back()
                            ->withErrors(['questions' => "A pergunta " . ($index + 1) . " tem múltiplas opções 'Outro'. Apenas uma opção 'Outro' é permitida por pergunta."])
                            ->withInput();
                    }
                }
            }
        }

        // Validate that sum of question points equals maximum points
        if (isset($validated['questions']) && count($validated['questions']) > 0) {
            $totalPoints = array_sum(array_column($validated['questions'], 'pontuacao'));
            if ($totalPoints != $validated['pontuacao_maxima']) {
                return redirect()->back()
                    ->withErrors(['pontuacao_maxima' => "A soma das pontuações das perguntas ({$totalPoints}) não corresponde à pontuação máxima definida ({$validated['pontuacao_maxima']})."])
                    ->withInput();
            }
        }

        $updateData = [
            'module_id' => $validated['module_id'],
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'] ?? null,
            'pontuacao_maxima' => $validated['pontuacao_maxima'],
        ];

        $quiz->update($updateData);

        // Refresh quiz to get updated values
        $quiz->refresh();

        // Update sections if provided
        $sectionMap = []; // Maps temporary section IDs to database IDs
        if (isset($validated['sections']) && is_array($validated['sections'])) {
            $existingSectionIds = $quiz->sections->pluck('id')->toArray();
            $updatedSectionIds = [];

            foreach ($validated['sections'] as $sectionData) {
                if (isset($sectionData['id']) && in_array($sectionData['id'], $existingSectionIds)) {
                    // Update existing section
                    $section = $quiz->sections()->find($sectionData['id']);
                    $section->update([
                        'titulo' => $sectionData['titulo'] ?? null,
                        'descricao' => $sectionData['descricao'] ?? null,
                        'ordem' => $sectionData['ordem'],
                    ]);
                    $updatedSectionIds[] = $section->id;
                    // Map the ID (even if it's the same, for consistency)
                    if (isset($sectionData['id'])) {
                        $sectionMap[(string) $sectionData['id']] = $section->id;
                    }
                } else {
                    // Create new section
                    $section = $quiz->sections()->create([
                        'titulo' => $sectionData['titulo'] ?? null,
                        'descricao' => $sectionData['descricao'] ?? null,
                        'ordem' => $sectionData['ordem'],
                    ]);
                    $updatedSectionIds[] = $section->id;
                    // Map the temporary ID from frontend to the database ID
                    if (isset($sectionData['id'])) {
                        $sectionMap[(string) $sectionData['id']] = $section->id;
                    }
                }
            }
            // Delete removed sections (questions in these sections will also be deleted)
            $sectionsToDelete = $quiz->sections()->whereNotIn('id', $updatedSectionIds)->pluck('id');
            if ($sectionsToDelete->isNotEmpty()) {
                // Delete questions in removed sections
                $quiz->questions()->whereIn('section_id', $sectionsToDelete)->delete();
                // Delete sections
                $quiz->sections()->whereNotIn('id', $updatedSectionIds)->delete();
            }
        }

        // Update questions if provided
        if (isset($validated['questions']) && is_array($validated['questions'])) {
            $existingQuestionIds = $quiz->questions->pluck('id')->toArray();
            $updatedQuestionIds = [];

            foreach ($validated['questions'] as $questionData) {
                // Map section_id from temporary ID to database ID (null when the quiz has no sections)
                $sectionId = null;
                if (isset($questionData['section_id']) && $questionData['section_id']) {
                    $tempSectionId = (string) $questionData['section_id'];
                    $sectionId = $sectionMap[$tempSectionId] ?? null;
                    // If not found, maybe it is already a DB id
                    if (!$sectionId && is_numeric($questionData['section_id'])) {
                        $sectionId = (int) $questionData['section_id'];
                    }
                }

                if (isset($questionData['id']) && in_array($questionData['id'], $existingQuestionIds)) {
                    // Update existing question
                    $question = $quiz->questions()->find($questionData['id']);
                    $question->update([
                        'pergunta' => $questionData['pergunta'],
                        'tipo' => $questionData['tipo'],
                        'ordem' => $questionData['ordem'],
                        'pontuacao' => $questionData['pontuacao'],
                        'section_id' => $sectionId,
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
                                    'opcao' => $optionData['opcao'] ?? '',
                                    'is_correct' => $optionData['is_correct'],
                                    'is_other_option' => $optionData['is_other_option'] ?? false,
                                    'ordem' => $optionData['ordem'],
                                ]);
                                $updatedOptionIds[] = $option->id;
                            } else {
                                $newOption = $question->options()->create([
                                    'opcao' => $optionData['opcao'] ?? '',
                                    'is_correct' => $optionData['is_correct'],
                                    'is_other_option' => $optionData['is_other_option'] ?? false,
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
                        'section_id' => $sectionId,
                    ]);
                    $updatedQuestionIds[] = $question->id;

                    if (in_array($questionData['tipo'], ['multiple_choice', 'true_false']) && isset($questionData['options'])) {
                        foreach ($questionData['options'] as $optionData) {
                            $question->options()->create([
                                'opcao' => $optionData['opcao'] ?? '',
                                'is_correct' => $optionData['is_correct'],
                                'is_other_option' => $optionData['is_other_option'] ?? false,
                                'ordem' => $optionData['ordem'],
                            ]);
                        }
                    }
                }
            }
            // Delete removed questions
            $quiz->questions()->whereNotIn('id', $updatedQuestionIds)->delete();
        }

        // Detect if we're in the trainer context based on the route name
        $isTrainerContext = $request->routeIs('academy.trainer.quizzes.*');
        $routePrefix = $isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

        return redirect()->route($routePrefix . '.show', $quiz->id)->with('success', 'Teste de avaliação atualizado com sucesso.');
    }

    public function assign(Request $request, $id)
    {
        $quiz = AcademyQuiz::findOrFail($id);
        $user = Auth::user();

        // LF-100495 (auditoria #41): na rota do formador, só os testes dele.
        $this->authorizeTrainerOwnsQuiz($request, $quiz);

        $validated = $request->validate([
            'class_id' => 'nullable|exists:academy_classes,id',
            'trainee_ids' => 'nullable|array',
            'trainee_ids.*' => 'exists:academy_trainees,id',
            'available_from' => 'nullable|date',
            'available_until' => 'nullable|date|after_or_equal:available_from',
        ]);

        // LF-100495: e só para as turmas dele e os formandos dessas turmas — o
        // que o formulário (showAssignForm) lhe oferece.
        if ($this->trainerScoped($request)) {
            $trainerClassIds = AcademyClass::forTrainer(AcademyRecordScope::trainerId($user))->pluck('id')->all();

            if (!empty($validated['class_id']) && !in_array((int) $validated['class_id'], array_map('intval', $trainerClassIds), true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'class_id' => 'Só pode atribuir testes às suas turmas.',
                ]);
            }

            if (!empty($validated['trainee_ids'])) {
                $ownTraineeIds = AcademyClassEnrollment::active()
                    ->whereIn('class_id', $trainerClassIds)
                    ->pluck('trainee_id')->map(fn ($id) => (int) $id)->all();
                $foreign = array_diff(array_map('intval', $validated['trainee_ids']), $ownTraineeIds);
                if (!empty($foreign)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'trainee_ids' => 'Só pode atribuir testes aos formandos das suas turmas.',
                    ]);
                }
            }
        }

        $assignmentsCreated = [];

        // LF-1932 — the writes are all-or-nothing: a failure answers an error and
        // saves nothing; the notifications run only after the commit.
        DB::transaction(function () use ($validated, $quiz, $user, &$assignmentsCreated) {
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
                // Remove duplicates from trainee_ids array
                $uniqueTraineeIds = array_unique($validated['trainee_ids']);
            
                foreach ($uniqueTraineeIds as $traineeId) {
                    // Check if assignment already exists for this quiz and trainee
                    $existingAssignment = AcademyQuizAssignment::where('quiz_id', $quiz->id)
                        ->where('trainee_id', $traineeId)
                        ->whereNull('class_id')
                        ->first();
                
                    if ($existingAssignment) {
                        // Update existing assignment instead of creating duplicate
                        $existingAssignment->update([
                            'assigned_by' => $user->id,
                            'available_from' => $validated['available_from'] ?? now(),
                            'available_until' => $validated['available_until'] ?? null,
                        ]);
                        // LF-100237 — voltar a atribuir é o que permite uma nova
                        // tentativa (AcademyQuizAttemptsController::start compara o
                        // updated_at com a última entrega). Com as mesmas datas o
                        // update() não grava nada; o touch() marca a reatribuição.
                        $existingAssignment->touch();
                        $assignmentsCreated[] = $existingAssignment;
                    } else {
                        // Create new assignment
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
            }
        });

        // Send notifications
        foreach ($assignmentsCreated as $assignment) {
            $this->sendQuizAvailableNotifications($assignment, $quiz);
        }

        return redirect()->back()->with('success', 'Teste de avaliação atribuído com sucesso. Notificações enviadas.');
    }

    /**
     * Send quiz available notifications to trainees
     */
    protected function sendQuizAvailableNotifications(AcademyQuizAssignment $assignment, AcademyQuiz $quiz)
    {
        $trainees = $assignment->getTargetTrainees();
        // LF-1932 — explicit query, not a lazy load (preventLazyLoading); once per assignment.
        $moduleName = $quiz->module()->value('nome') ?? 'N/A';

        foreach ($trainees as $trainee) {
            if (!$trainee || !$trainee->user) continue;

            try {
                $data = [
                    'trainee_name' => $trainee->user->name,
                    'quiz_title' => $quiz->titulo,
                    'quiz_description' => $quiz->descricao,
                    'module_name' => $moduleName,
                    'available_from' => $assignment->available_from?->format('d/m/Y') ?? 'Agora',
                    'available_until' => $assignment->available_until?->format('d/m/Y') ?? 'Sem prazo',
                    'quiz_url' => \App\Support\AppUrl::route('academy.trainee.quizzes'),
                ];

                EmailNotificationService::send('quiz_available', $data, null, $trainee->user->email);

                Log::info('Quiz available notification sent', [
                    'trainee_id' => $trainee->id,
                    'quiz_id' => $quiz->id,
                ]);
            } catch (\Throwable $e) {
                // LF-1932 — the assignment is already saved; one trainee's failed
                // email must not turn the whole answer into «Erro no servidor».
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
        $enrolledClassIds = AcademyClassEnrollment::active()->where('trainee_id', $trainee->id)
            ->pluck('class_id')
            ->toArray();

        // Get quizzes assigned directly to trainee or to their enrolled classes
        $assignments = AcademyQuizAssignment::where(function ($query) use ($trainee, $enrolledClassIds) {
            $query->where('trainee_id', $trainee->id)
                ->orWhereIn('class_id', $enrolledClassIds);
        })
            ->with([
                'quiz.module',
                'quiz.trainer.user:id,name',
                'quiz.sections.questions',
                'quiz.questions',
            ])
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

        // Also get quiz attempts by this trainee. Loaded with module + estrutura
        // para a página "Os Meus Testes" conseguir mostrar os testes já
        // realizados (mesmo que a atribuição entretanto tenha expirado)
        // agrupados por formação/módulo.
        $attempts = $trainee->quizAttempts()
            ->with(['quiz.module', 'quiz.sections.questions', 'quiz.questions'])
            ->get()
            ->keyBy('quiz_id');

        return Inertia::render('Academy/Trainee/Quizzes', [
            'quizzes' => $quizzes,
            'attempts' => $attempts,
        ]);
    }

    /**
     * Show quiz assignment form
     */
    public function showAssignForm(Request $request, $id)
    {
        $user = Auth::user();
        $quiz = AcademyQuiz::with([
            'module',
            'trainer.user:id,name',
            'assignments.academyClass',
            'assignments.trainee.user:id,name',
            'sections.questions.options',
            'questions.options',
        ])
            ->findOrFail($id);

        // LF-100495 (auditoria #41): o formulário traz a chave e as atribuições
        // com nomes de formandos; na rota do formador, só para o dono.
        $this->authorizeTrainerOwnsQuiz($request, $quiz);

        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Add flag to indicate if quiz was created by Academy Director
        $quiz->is_academy_director_quiz = is_null($quiz->formador_id);
        // Check if current user created this quiz (Academy Director with null formador_id)
        $quiz->is_created_by_current_user = $isAcademyDirector && is_null($quiz->formador_id);

        // Filter classes and trainees based on user role
        if ($trainer && !$isAcademyDirector) {
            // Trainers only see their own classes (main or additional)
            $classes = AcademyClass::forTrainer($trainer->id)
                ->where('status', '!=', 'cancelled')
                ->get();

            // Trainers only see trainees enrolled in their classes
            $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id')->toArray();
            $trainees = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
                $q->active()->whereIn('class_id', $trainerClassIds);
            })->with(['user:id,name,email', 'candidate:id,nome_completo,email'])->get();
        } else {
            // Academy Directors see all classes and trainees
            $classes = AcademyClass::where('status', '!=', 'cancelled')->get();
            $trainees = AcademyTrainee::with(['user:id,name,email', 'candidate:id,nome_completo,email'])->get();
        }

        return Inertia::render('Academy/Quizzes/Assign', [
            'quiz' => $quiz,
            'classes' => $classes,
            'trainees' => $trainees,
        ]);
    }

    /**
     * Toggle quiz archive status (activate/deactivate)
     */
    public function toggleArchive(Request $request, $id)
    {
        $quiz = AcademyQuiz::findOrFail($id);
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Only allow archive if user is AcademyDirector or the trainer who created the quiz
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        if (!$isAcademyDirector && (!$trainer || $quiz->formador_id !== $trainer->id)) {
            return redirect()->back()->withErrors(['error' => 'Não tem permissão para arquivar/ativar este teste de avaliação.']);
        }

        // Toggle the is_active status
        $quiz->update([
            'is_active' => !$quiz->is_active,
        ]);

        $message = $quiz->is_active
            ? 'Teste de avaliação ativado com sucesso.'
            : 'Teste de avaliação arquivado com sucesso.';

        // Detect if we're in the trainer context
        $isTrainerContext = $request->routeIs('academy.trainer.quizzes.*');
        $routePrefix = $isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

        return redirect()->route($routePrefix . '.show', $quiz->id)->with('success', $message);
    }

    /**
     * Delete a quiz permanently
     */
    public function destroy(Request $request, $id)
    {
        $quiz = AcademyQuiz::with(['attempts', 'assignments'])->findOrFail($id);
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Only allow delete if user is AcademyDirector or the trainer who created the quiz
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);
        if (!$isAcademyDirector && (!$trainer || $quiz->formador_id !== $trainer->id)) {
            return redirect()->back()->withErrors(['error' => 'Não tem permissão para eliminar este teste de avaliação.']);
        }

        // Check if quiz has attempts
        if ($quiz->attempts()->count() > 0) {
            return redirect()->back()->withErrors([
                'error' => 'Não é possível eliminar este teste de avaliação porque já existem tentativas associadas. Considere arquivar em vez de eliminar.'
            ]);
        }

        // Delete related records
        $quiz->sections()->delete();
        $quiz->questions()->each(function ($question) {
            $question->options()->delete();
            $question->delete();
        });
        $quiz->assignments()->delete();

        // Delete the quiz
        $quiz->delete();

        // Detect if we're in the trainer context
        $isTrainerContext = $request->routeIs('academy.trainer.quizzes.*');
        $routePrefix = $isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

        return redirect()->route($routePrefix . '.index')->with('success', 'Teste de avaliação eliminado com sucesso.');
    }

    /**
     * LF-100495 (auditoria #41): pedido na rota do formador por quem não gere a
     * Academia — o âmbito é o dos registos dele.
     */
    private function trainerScoped(Request $request): bool
    {
        return $request->routeIs('academy.trainer.quizzes.*') && !AcademyRecordScope::manages($request->user());
    }

    /** LF-100495: na rota do formador, o teste tem de ser dele (formador_id). */
    private function authorizeTrainerOwnsQuiz(Request $request, AcademyQuiz $quiz): void
    {
        if ($this->trainerScoped($request) && !AcademyRecordScope::ownsByFormador($request->user(), $quiz->formador_id)) {
            abort(403, 'Não tem acesso a este teste de avaliação.');
        }
    }
}
