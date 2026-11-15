<?php

namespace App\Http\Controllers;

use App\Models\AcademyQuizDraft;
use App\Models\AcademyModule;
use App\Models\AcademyTrainer;
use App\Support\AcademyRecordScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AcademyQuizDraftsController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        if ($trainer) {
            // Trainers see only their own drafts
            $drafts = AcademyQuizDraft::where('formador_id', $trainer->id)
                ->with(['module', 'trainer.user:id,name', 'questions', 'sections'])
                ->withCount(['questions', 'sections'])
                ->orderBy('updated_at', 'desc')
                ->get()
                ->map(function ($draft) use ($user, $isAcademyDirector) {
                    $draft->is_academy_director_quiz = is_null($draft->formador_id);
                    $draft->is_created_by_current_user = $isAcademyDirector && is_null($draft->formador_id);
                    return $draft;
                });
        } elseif (AcademyRecordScope::manages($user)) {
            // AcademyDirector sees all drafts
            $drafts = AcademyQuizDraft::with(['module', 'trainer.user:id,name', 'questions', 'sections'])
                ->withCount(['questions', 'sections'])
                ->orderBy('updated_at', 'desc')
                ->get()
                ->map(function ($draft) use ($user, $isAcademyDirector) {
                    $draft->is_academy_director_quiz = is_null($draft->formador_id);
                    $draft->is_created_by_current_user = $isAcademyDirector && is_null($draft->formador_id);
                    return $draft;
                });
        } else {
            // LF-100495 (auditoria #42): um Trainer sem ficha de formador não tem
            // rascunhos seus; antes caía no ramo de cima e via todos.
            $drafts = collect();
        }

        return Inertia::render('Academy/Drafts/Index', [
            'drafts' => $drafts,
            'isTrainer' => $trainer ? true : false,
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
            'isDraftOnly' => true,
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Determine formador_id
        $formadorId = null;
        if ($trainer) {
            $formadorId = $trainer->id;
        } elseif ($user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin'])) {
            $formadorId = $request->formador_id ?: null;
        } else {
            return redirect()->back()->withErrors(['error' => 'Apenas formadores ou diretores da academia podem criar rascunhos.']);
        }

        // Minimal validation for drafts - only title is required
        // All other fields are optional and can be partially filled
        $validated = $request->validate([
            'formador_id' => 'nullable|exists:academy_trainers,id',
            'module_id' => 'nullable|exists:academy_modules,id',
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'pontuacao_maxima' => 'nullable|numeric|min:1',
            'sections' => 'nullable|array',
            'sections.*.id' => 'nullable|integer',
            'sections.*.titulo' => 'nullable|string|max:255',
            'sections.*.descricao' => 'nullable|string',
            'sections.*.ordem' => 'nullable|integer|min:0',
            'questions' => 'nullable|array',
            'questions.*.pergunta' => 'nullable|string',
            'questions.*.tipo' => 'nullable|in:multiple_choice,true_false,text',
            'questions.*.pontuacao' => 'nullable|numeric|min:0',
            'questions.*.ordem' => 'nullable|integer|min:0',
            'questions.*.section_id' => 'nullable|integer',
            'questions.*.options' => 'nullable|array',
            'questions.*.options.*.opcao' => 'nullable|string',
            'questions.*.options.*.is_correct' => 'nullable|boolean',
            'questions.*.options.*.is_other_option' => 'nullable|boolean',
            'questions.*.options.*.ordem' => 'nullable|integer',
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

        // Create draft
        $draft = AcademyQuizDraft::create([
            'module_id' => $validated['module_id'] ?? null,
            'formador_id' => $formadorId,
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'] ?? null,
            'pontuacao_maxima' => $validated['pontuacao_maxima'] ?? 100,
            'last_edited_at' => now(),
        ]);

        // Create sections
        $sectionMap = [];
        if (isset($validated['sections']) && is_array($validated['sections'])) {
            foreach ($validated['sections'] as $sectionData) {
                $section = $draft->sections()->create([
                    'titulo' => $sectionData['titulo'] ?? null,
                    'descricao' => $sectionData['descricao'] ?? null,
                    'ordem' => $sectionData['ordem'] ?? 0,
                ]);
                if (isset($sectionData['id'])) {
                    $sectionMap[(string) $sectionData['id']] = $section->id;
                }
            }
        }

        // Create questions
        if (isset($validated['questions']) && is_array($validated['questions'])) {
            foreach ($validated['questions'] as $questionData) {
                // Skip questions without essential fields (pergunta)
                if (empty($questionData['pergunta'])) {
                    continue;
                }
                // section_id is optional — null when the quiz has no sections
                $sectionId = null;
                if (isset($questionData['section_id']) && $questionData['section_id']) {
                    $tempSectionId = (string) $questionData['section_id'];
                    $sectionId = $sectionMap[$tempSectionId] ?? null;
                    if (!$sectionId && is_numeric($questionData['section_id'])) {
                        $sectionId = (int) $questionData['section_id'];
                    }
                }

                $question = $draft->questions()->create([
                    'pergunta' => $questionData['pergunta'],
                    'tipo' => $questionData['tipo'] ?? 'text',
                    'ordem' => $questionData['ordem'] ?? 0,
                    'pontuacao' => $questionData['pontuacao'] ?? 0,
                    'draft_section_id' => $sectionId,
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

        // Check if we should complete immediately
        if ($request->input('complete_immediately')) {
            // Convert draft to final quiz immediately
            $quiz = $draft->convertToFinalQuiz();

            // Detect context for redirect
            $isTrainerContext = $request->routeIs('academy.trainer.drafts.*');
            $quizRoutePrefix = $isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

            return redirect()->route($quizRoutePrefix . '.show', $quiz->id)
                ->with('success', 'Teste de avaliação criado com sucesso!');
        }

        // Detect if we're in the trainer context
        $isTrainerContext = $request->routeIs('academy.trainer.drafts.*');
        $routePrefix = $isTrainerContext ? 'academy.trainer.drafts' : 'academy.drafts';

        return redirect()->route($routePrefix . '.edit', $draft->id)->with('success', 'Rascunho criado com sucesso.');
    }

    public function edit($id)
    {
        $user = Auth::user();
        $draft = AcademyQuizDraft::with(['module', 'sections.questions.options', 'questions.options'])->findOrFail($id);

        // LF-100495 (auditoria #42): a página traz a chave de respostas; abre só
        // para quem gere a Academia ou para o formador dono, como o update().
        if (!AcademyRecordScope::manages($user) && !AcademyRecordScope::ownsByFormador($user, $draft->formador_id)) {
            abort(403, 'Não tem permissão para abrir este rascunho.');
        }

        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        $draft->is_academy_director_quiz = is_null($draft->formador_id);
        $draft->is_created_by_current_user = $isAcademyDirector && is_null($draft->formador_id);

        $modules = AcademyModule::where('is_active', true)->orderBy('ordem')->get();
        $trainers = AcademyTrainer::where('is_active', true)->with('user:id,name')->get();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        return Inertia::render('Academy/Quizzes/Edit', [
            'quiz' => $draft,
            'isDraft' => true,
            'modules' => $modules,
            'trainer' => $trainer,
            'trainers' => $trainers,
        ]);
    }

    public function update(Request $request, $id)
    {
        $draft = AcademyQuizDraft::findOrFail($id);
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Only allow edit if user is AcademyDirector or the trainer who created the draft
        if (!$user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin']) && (!$trainer || $draft->formador_id !== $trainer->id)) {
            return redirect()->back()->withErrors(['error' => 'Não tem permissão para editar este rascunho.']);
        }

        // Minimal validation for drafts - only title is required
        // All other fields are optional and can be partially filled
        $validated = $request->validate([
            'module_id' => 'nullable|exists:academy_modules,id',
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'pontuacao_maxima' => 'nullable|numeric|min:1',
            'sections' => 'nullable|array',
            'sections.*.id' => 'nullable|integer',
            'sections.*.titulo' => 'nullable|string|max:255',
            'sections.*.descricao' => 'nullable|string',
            'sections.*.ordem' => 'nullable|integer|min:0',
            'questions' => 'nullable|array',
            'questions.*.id' => 'nullable|integer',
            'questions.*.pergunta' => 'nullable|string',
            'questions.*.tipo' => 'nullable|in:multiple_choice,true_false,text',
            'questions.*.pontuacao' => 'nullable|numeric|min:0',
            'questions.*.ordem' => 'nullable|integer|min:0',
            'questions.*.section_id' => 'nullable|integer',
            'questions.*.options' => 'nullable|array',
            'questions.*.options.*.id' => 'nullable|integer',
            'questions.*.options.*.opcao' => 'nullable|string',
            'questions.*.options.*.is_correct' => 'nullable|boolean',
            'questions.*.options.*.is_other_option' => 'nullable|boolean',
            'questions.*.options.*.ordem' => 'nullable|integer',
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

        // Update draft
        $draft->update([
            'module_id' => $validated['module_id'] ?? null,
            'titulo' => $validated['titulo'],
            'descricao' => $validated['descricao'] ?? null,
            'pontuacao_maxima' => $validated['pontuacao_maxima'] ?? 100,
            'last_edited_at' => now(),
        ]);

        // Update sections
        $sectionMap = [];
        if (isset($validated['sections']) && is_array($validated['sections'])) {
            $existingSectionIds = $draft->sections->pluck('id')->toArray();
            $updatedSectionIds = [];

            foreach ($validated['sections'] as $sectionData) {
                if (isset($sectionData['id']) && in_array($sectionData['id'], $existingSectionIds)) {
                    // Update existing section
                    $section = $draft->sections()->find($sectionData['id']);
                    $section->update([
                        'titulo' => $sectionData['titulo'] ?? null,
                        'descricao' => $sectionData['descricao'] ?? null,
                        'ordem' => $sectionData['ordem'] ?? 0,
                    ]);
                    $updatedSectionIds[] = $section->id;
                    $sectionMap[(string) $sectionData['id']] = $section->id;
                } else {
                    // Create new section
                    $section = $draft->sections()->create([
                        'titulo' => $sectionData['titulo'] ?? null,
                        'descricao' => $sectionData['descricao'] ?? null,
                        'ordem' => $sectionData['ordem'] ?? 0,
                    ]);
                    $updatedSectionIds[] = $section->id;
                    if (isset($sectionData['id'])) {
                        $sectionMap[(string) $sectionData['id']] = $section->id;
                    }
                }
            }
            // Delete removed sections
            $sectionsToDelete = $draft->sections()->whereNotIn('id', $updatedSectionIds)->pluck('id');
            if ($sectionsToDelete->isNotEmpty()) {
                $draft->questions()->whereIn('draft_section_id', $sectionsToDelete)->delete();
                $draft->sections()->whereNotIn('id', $updatedSectionIds)->delete();
            }
        }

        // Update questions
        if (isset($validated['questions']) && is_array($validated['questions'])) {
            $existingQuestionIds = $draft->questions->pluck('id')->toArray();
            $updatedQuestionIds = [];

            foreach ($validated['questions'] as $questionData) {
                // Skip questions without essential fields (pergunta)
                if (empty($questionData['pergunta'])) {
                    continue;
                }
                // section_id is optional — null when the quiz has no sections
                $sectionId = null;
                if (isset($questionData['section_id']) && $questionData['section_id']) {
                    $tempSectionId = (string) $questionData['section_id'];
                    $sectionId = $sectionMap[$tempSectionId] ?? null;
                    if (!$sectionId && is_numeric($questionData['section_id'])) {
                        $sectionId = (int) $questionData['section_id'];
                    }
                }

                if (isset($questionData['id']) && in_array($questionData['id'], $existingQuestionIds)) {
                    // Update existing question
                    $question = $draft->questions()->find($questionData['id']);
                    $question->update([
                        'pergunta' => $questionData['pergunta'],
                        'tipo' => $questionData['tipo'] ?? 'text',
                        'ordem' => $questionData['ordem'] ?? 0,
                        'pontuacao' => $questionData['pontuacao'] ?? 0,
                        'draft_section_id' => $sectionId,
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
                        $question->options()->whereNotIn('id', $updatedOptionIds)->delete();
                    }
                } else {
                    // Create new question
                    $question = $draft->questions()->create([
                        'pergunta' => $questionData['pergunta'],
                        'tipo' => $questionData['tipo'] ?? 'text',
                        'ordem' => $questionData['ordem'] ?? 0,
                        'pontuacao' => $questionData['pontuacao'] ?? 0,
                        'draft_section_id' => $sectionId,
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
            $draft->questions()->whereNotIn('id', $updatedQuestionIds)->delete();
        }

        // Detect if we're in the trainer context
        $isTrainerContext = $request->routeIs('academy.trainer.drafts.*');
        $routePrefix = $isTrainerContext ? 'academy.trainer.drafts' : 'academy.drafts';

        return redirect()->route($routePrefix . '.edit', $draft->id)->with('success', 'Rascunho guardado com sucesso.');
    }

    public function destroy($id)
    {
        $draft = AcademyQuizDraft::findOrFail($id);
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Only allow delete if user is AcademyDirector or the trainer who created the draft
        if (!$user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin']) && (!$trainer || $draft->formador_id !== $trainer->id)) {
            return redirect()->back()->withErrors(['error' => 'Não tem permissão para eliminar este rascunho.']);
        }

        $draft->delete();

        return redirect()->route('academy.drafts.index')->with('success', 'Rascunho eliminado com sucesso.');
    }

    public function complete(Request $request, $id)
    {
        $draft = AcademyQuizDraft::with(['sections', 'questions.options'])->findOrFail($id);
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        // Only allow complete if user is AcademyDirector or the trainer who created the draft
        if (!$user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin']) && (!$trainer || $draft->formador_id !== $trainer->id)) {
            return redirect()->back()->withErrors(['error' => 'Não tem permissão para finalizar este rascunho.']);
        }

        // First, update the draft with the submitted data (if any)
        // This ensures we validate against the current form state, not stale database data
        if ($request->has('questions') || $request->has('sections') || $request->has('module_id')) {
            // Validation for completing (stricter than drafts)
            $validated = $request->validate([
                'module_id' => 'required|exists:academy_modules,id',
                'titulo' => 'required|string|max:255',
                'descricao' => 'nullable|string',
                'pontuacao_maxima' => 'required|numeric|min:1',
                'sections' => 'nullable|array',
                'sections.*.id' => 'nullable|integer',
                'sections.*.titulo' => 'nullable|string|max:255',
                'sections.*.descricao' => 'nullable|string',
                'sections.*.ordem' => 'nullable|integer|min:0',
                'questions' => 'required|array|min:1',
                'questions.*.id' => 'nullable|integer',
                'questions.*.pergunta' => 'required|string',
                'questions.*.tipo' => 'required|in:multiple_choice,true_false,text',
                'questions.*.pontuacao' => 'required|numeric|min:0',
                'questions.*.ordem' => 'nullable|integer|min:0',
                'questions.*.section_id' => 'nullable|integer',
                'questions.*.options' => 'nullable|array',
                'questions.*.options.*.id' => 'nullable|integer',
                'questions.*.options.*.opcao' => 'nullable|string',
                'questions.*.options.*.is_correct' => 'nullable|boolean',
                'questions.*.options.*.is_other_option' => 'nullable|boolean',
                'questions.*.options.*.ordem' => 'nullable|integer',
            ]);

            // Validate points match
            $totalPoints = array_sum(array_column($validated['questions'], 'pontuacao'));
            if ($totalPoints != $validated['pontuacao_maxima']) {
                return redirect()->back()->withErrors([
                    'error' => "A soma das pontuações das perguntas ({$totalPoints}) não corresponde à pontuação máxima definida ({$validated['pontuacao_maxima']})."
                ]);
            }

            // Update draft with submitted data (reuse update logic)
            $draft->update([
                'module_id' => $validated['module_id'],
                'titulo' => $validated['titulo'],
                'descricao' => $validated['descricao'] ?? null,
                'pontuacao_maxima' => $validated['pontuacao_maxima'] ?? 100,
                'last_edited_at' => now(),
            ]);

            // Update sections
            $sectionMap = [];
            if (isset($validated['sections']) && is_array($validated['sections'])) {
                $existingSectionIds = $draft->sections->pluck('id')->toArray();
                $updatedSectionIds = [];

                foreach ($validated['sections'] as $sectionData) {
                    if (isset($sectionData['id']) && in_array($sectionData['id'], $existingSectionIds)) {
                        $section = $draft->sections()->find($sectionData['id']);
                        $section->update([
                            'titulo' => $sectionData['titulo'] ?? null,
                            'descricao' => $sectionData['descricao'] ?? null,
                            'ordem' => $sectionData['ordem'] ?? 0,
                        ]);
                        $updatedSectionIds[] = $section->id;
                        if (isset($sectionData['id'])) {
                            $sectionMap[(string) $sectionData['id']] = $section->id;
                        }
                    } else {
                        $section = $draft->sections()->create([
                            'titulo' => $sectionData['titulo'] ?? null,
                            'descricao' => $sectionData['descricao'] ?? null,
                            'ordem' => $sectionData['ordem'] ?? 0,
                        ]);
                        $updatedSectionIds[] = $section->id;
                        if (isset($sectionData['id'])) {
                            $sectionMap[(string) $sectionData['id']] = $section->id;
                        }
                    }
                }
                $sectionsToDelete = $draft->sections()->whereNotIn('id', $updatedSectionIds)->pluck('id');
                if ($sectionsToDelete->isNotEmpty()) {
                    $draft->questions()->whereIn('draft_section_id', $sectionsToDelete)->delete();
                    $draft->sections()->whereNotIn('id', $updatedSectionIds)->delete();
                }
            }

            // Update questions
            if (isset($validated['questions']) && is_array($validated['questions'])) {
                $existingQuestionIds = $draft->questions->pluck('id')->toArray();
                $updatedQuestionIds = [];

                foreach ($validated['questions'] as $questionData) {
                    if (empty($questionData['pergunta'])) {
                        continue;
                    }
                    // section_id is optional — null when the quiz has no sections
                    $sectionId = null;
                    if (isset($questionData['section_id']) && $questionData['section_id']) {
                        $tempSectionId = (string) $questionData['section_id'];
                        $sectionId = $sectionMap[$tempSectionId] ?? null;
                        if (!$sectionId && is_numeric($questionData['section_id'])) {
                            $sectionId = (int) $questionData['section_id'];
                        }
                    }

                    if (isset($questionData['id']) && in_array($questionData['id'], $existingQuestionIds)) {
                        $question = $draft->questions()->find($questionData['id']);
                        $question->update([
                            'pergunta' => $questionData['pergunta'],
                            'tipo' => $questionData['tipo'] ?? 'text',
                            'ordem' => $questionData['ordem'] ?? 0,
                            'pontuacao' => $questionData['pontuacao'] ?? 0,
                            'draft_section_id' => $sectionId,
                        ]);
                        $updatedQuestionIds[] = $question->id;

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
                            $question->options()->whereNotIn('id', $updatedOptionIds)->delete();
                        }
                    } else {
                        $question = $draft->questions()->create([
                            'pergunta' => $questionData['pergunta'],
                            'tipo' => $questionData['tipo'] ?? 'text',
                            'ordem' => $questionData['ordem'] ?? 0,
                            'pontuacao' => $questionData['pontuacao'] ?? 0,
                            'draft_section_id' => $sectionId,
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
                $draft->questions()->whereNotIn('id', $updatedQuestionIds)->delete();
            }

            // Reload draft with updated data
            $draft->refresh();
            $draft->load(['sections', 'questions.options']);
        }

        // Now validate the (updated) draft
        if (!$draft->module_id) {
            return redirect()->back()->withErrors(['error' => 'Por favor, selecione um módulo antes de finalizar o rascunho.']);
        }

        if ($draft->questions->count() === 0) {
            return redirect()->back()->withErrors(['error' => 'Por favor, adicione pelo menos uma pergunta antes de finalizar o rascunho.']);
        }

        // Validate points match
        $totalPoints = $draft->questions->sum('pontuacao');
        if ($totalPoints != $draft->pontuacao_maxima) {
            return redirect()->back()->withErrors([
                'error' => "A soma das pontuações das perguntas ({$totalPoints}) não corresponde à pontuação máxima definida ({$draft->pontuacao_maxima})."
            ]);
        }

        // Convert draft to final quiz
        $quiz = $draft->convertToFinalQuiz();

        // Detect if we're in the trainer context
        $isTrainerContext = $request->routeIs('academy.trainer.drafts.*');
        $routePrefix = $isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

        return redirect()->route($routePrefix . '.show', $quiz->id)->with('success', 'Rascunho finalizado com sucesso! O teste de avaliação está agora ativo.');
    }
}
