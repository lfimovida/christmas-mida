<?php

namespace App\Http\Controllers;

use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuiz;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModuleEvaluation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AcademyQuizAttemptsController extends Controller
{
    /**
     * Remove the answer key (which option is correct) from a quiz before it is
     * sent to a trainee. Trainees must not be able to see the correct answers —
     * neither while taking the quiz nor on the results page — even via dev tools.
     */
    private function stripAnswerKeyForTrainee(AcademyQuiz $quiz): void
    {
        $quiz->loadMissing(['questions.options', 'sections.questions.options']);

        $hide = function ($questions) {
            foreach ($questions as $question) {
                // LF-100225 — o formando não vê a chave, mas tem de saber se a
                // pergunta pede várias respostas (caixas) ou uma só (rádio).
                $question->setAttribute('allows_multiple', $question->allowsMultipleAnswers());
                $question->options->each->makeHidden('is_correct');
            }
        };

        $hide($quiz->questions);
        $quiz->sections->each(fn ($section) => $hide($section->questions));
    }

    /** LF-100401 */
    private const OUT_OF_WINDOW_MESSAGE = 'Este teste de avaliação não está disponível nesta data.';

    /**
     * The assignments of a quiz that reach this trainee: directly or through a
     * class they are enrolled in.
     */
    private function assignmentsFor(int $quizId, int $traineeId, array $enrolledClassIds)
    {
        return \App\Models\AcademyQuizAssignment::where('quiz_id', $quizId)
            ->where(function ($query) use ($traineeId, $enrolledClassIds) {
                $query->where('trainee_id', $traineeId)
                    ->orWhereIn('class_id', $enrolledClassIds);
            })
            ->get();
    }

    public function start($quizId)
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->firstOrFail();
        $quiz = AcademyQuiz::with([
            'sections.questions.options',
            'questions.options',
        ])->findOrFail($quizId);

        // Check if quiz is assigned to this trainee
        $enrolledClassIds = AcademyClassEnrollment::where('trainee_id', $trainee->id)
            ->where('status', 'enrolled')
            ->pluck('class_id')
            ->toArray();

        $assignments = $this->assignmentsFor($quiz->id, $trainee->id, $enrolledClassIds);

        if ($assignments->isEmpty()) {
            return redirect()->route('academy.trainee.quizzes')
                ->with('error', 'Este teste de avaliação não está atribuído a si.');
        }

        // LF-271 — o teste do módulo só desbloqueia quando o formando concluiu
        // TODOS os vídeos do módulo. Validado no servidor (não contornável pela
        // UI). Integra com a atribuição de teste do #210: o #210 decide QUANDO
        // o teste é atribuído/enviado; este gate garante o pré-requisito dos
        // vídeos. Um teste sem módulo, ou de um módulo sem vídeos, não bloqueia.
        $module = $quiz->module;
        if ($module && !$module->videosCompletedBy($user->id)) {
            return redirect()->route('academy.trainee.quizzes')
                ->with('error', 'Tens de concluir todos os vídeos do módulo antes de iniciar este teste.');
        }

        // LF-100400 — dois pedidos a /iniciar ao mesmo tempo (duplo clique, dois
        // separadores) passavam ambos a verificação da tentativa a meio e criavam
        // DUAS. A que sobrava ficava «em curso» e, depois da entrega, a retoma
        // reabria-a: uma segunda tentativa sem a reatribuição que a guarda
        // LF-100237 exige. A decisão (retomar, recusar ou criar) corre agora numa
        // transação com a linha do formando bloqueada: o segundo pedido espera
        // pelo primeiro e já encontra a tentativa dele, que retoma.
        return DB::transaction(function () use ($quiz, $trainee, $assignments, $enrolledClassIds) {
            AcademyTrainee::whereKey($trainee->id)->lockForUpdate()->first();

            return $this->resumeOrCreateAttempt($quiz, $trainee, $assignments, $enrolledClassIds);
        });
    }

    /**
     * Retoma a tentativa a meio, recusa um teste já entregue ou cria a nova
     * tentativa. Só se chama dentro da transação de start(), com a linha do
     * formando bloqueada (LF-100400).
     */
    private function resumeOrCreateAttempt(AcademyQuiz $quiz, AcademyTrainee $trainee, $assignments, array $enrolledClassIds)
    {
        // Uma tentativa ainda por entregar retoma-se sempre (antes da guarda
        // abaixo: quem tem uma entregue E uma a meio, de antes da guarda, não
        // pode ficar impedido de acabar a que começou).
        $attempt = AcademyQuizAttempt::where('quiz_id', $quiz->id)
            ->where('trainee_id', $trainee->id)
            ->where('status', 'in_progress')
            ->first();
        if ($attempt) {
            $startedAt = $attempt->started_at ?? $attempt->created_at ?? now();
            if ($assignments->contains(fn ($a) => $a->isAvailableOn($startedAt))) {
                return redirect()->route('academy.trainee.quiz-attempts.take', $attempt->id);
            }
            // LF-100401 (revisão do #681) — tentativa a meio começada FORA da
            // janela atual: abandonada antes de o formador voltar a atribuir o
            // teste (a reatribuição move o available_from). A entrega julga-a
            // pelo dia em que começou e recusá-la-ia sempre, e a retoma acima
            // impedia uma nova — o formando ficava sem teste. Uma tentativa a
            // meio não tem respostas gravadas (só a entrega as grava), por isso
            // recomeça-se a MESMA linha, se a janela estiver aberta agora.
            if ($assignments->contains(fn ($a) => $a->isAvailable())) {
                $attempt->update(['started_at' => now()]);
                return redirect()->route('academy.trainee.quiz-attempts.take', $attempt->id);
            }
        }

        // LF-100401 — a janela «disponível de / até» da atribuição vale no
        // servidor, não só na lista do formando: fora dela não se inicia uma
        // tentativa nova. (Depois da retoma acima: uma tentativa começada
        // dentro da janela continua a poder abrir-se e entregar-se.)
        if (!$assignments->contains(fn ($a) => $a->isAvailable())) {
            return redirect()->route('academy.trainee.quizzes')
                ->with('error', self::OUT_OF_WINDOW_MESSAGE);
        }

        // LF-100237 — um teste já entregue não se repete por conta própria. Com a
        // correção automática, uma tentativa só de escolha múltipla fica «Avaliada»
        // na hora e sem formador pelo meio: sem esta guarda, bastava voltar a
        // POSTar /iniciar para tentar até passar (o progresso guarda a melhor
        // nota) e cada tentativa falhada avisava a Direção Financeira. A nova
        // tentativa continua possível como a página de atribuição a descreve
        // («Permitir nova tentativa a um formando»): voltar a atribuir o teste
        // (ao formando ou à turma) depois da última entrega.
        $lastFinished = AcademyQuizAttempt::where('quiz_id', $quiz->id)
            ->where('trainee_id', $trainee->id)
            ->whereIn('status', ['completed', 'graded'])
            ->max('completed_at');
        if ($lastFinished !== null) {
            $reassignedAfter = \App\Models\AcademyQuizAssignment::where('quiz_id', $quiz->id)
                ->where(function ($query) use ($trainee, $enrolledClassIds) {
                    $query->where('trainee_id', $trainee->id)
                        ->orWhereIn('class_id', $enrolledClassIds);
                })
                ->where('updated_at', '>', $lastFinished)
                ->exists();

            if (!$reassignedAfter) {
                return redirect()->route('academy.trainee.quizzes')
                    ->with('error', 'Já entregaste este teste de avaliação. Para uma nova tentativa, fala com o teu formador.');
            }
        }

        // Get any active enrollment (optional — trainee may have direct assignment without class)
        $enrollment = AcademyClassEnrollment::where('trainee_id', $trainee->id)
            ->where('status', 'enrolled')
            ->first();

        $attempt = AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $trainee->id,
            'enrollment_id' => $enrollment?->id,
            'started_at' => now(),
            'status' => 'in_progress',
        ]);

        // Redirect to the GET answering page so the browser URL is GET-able.
        // (Rendering inline here left the URL on the POST-only route, so a page
        // refresh fired a GET against it and 500'd — LF log "GET .../iniciar".)
        return redirect()->route('academy.trainee.quiz-attempts.take', $attempt->id);
    }

    /**
     * GET page to answer an in-progress attempt. Reached via redirect from start()
     * so the answering page survives a browser refresh.
     */
    public function take($attemptId)
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->firstOrFail();

        $attempt = AcademyQuizAttempt::with([
            'quiz.sections.questions.options',
            'quiz.questions.options',
        ])->findOrFail($attemptId);

        if ((int) $attempt->trainee_id !== (int) $trainee->id) {
            abort(403);
        }

        // Already submitted/graded → send to the results page instead.
        if ($attempt->status !== 'in_progress') {
            return redirect()->route('academy.trainee.quiz-attempts.show', $attempt->id);
        }

        // Never ship the answer key to the trainee taking the quiz.
        $this->stripAnswerKeyForTrainee($attempt->quiz);

        return Inertia::render('Academy/Trainee/QuizAttempt', [
            'quiz' => $attempt->quiz,
            'attempt' => $attempt,
        ]);
    }

    public function submit(Request $request, $attemptId)
    {
        $attempt = AcademyQuizAttempt::with([
            'quiz.sections.questions.options',
            'quiz.questions.options',
        ])->findOrFail($attemptId);
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->firstOrFail();

        if ((int) $attempt->trainee_id !== (int) $trainee->id) {
            abort(403);
        }

        if ($attempt->status !== 'in_progress') {
            return redirect()->back()->withErrors(['error' => 'Este teste de avaliação já foi submetido.']);
        }

        // LF-100401 — também na entrega, julgada pelo DIA em que a tentativa
        // começou: uma POSTada à mão fora da janela é recusada, mas quem começou
        // às 23:50 do último dia entrega à 00:05. Sem nenhuma atribuição
        // (retirada depois de iniciar) não há janela a aplicar.
        $enrolledClassIds = AcademyClassEnrollment::where('trainee_id', $trainee->id)
            ->where('status', 'enrolled')
            ->pluck('class_id')
            ->toArray();
        $assignments = $this->assignmentsFor($attempt->quiz_id, $trainee->id, $enrolledClassIds);
        $startedAt = $attempt->started_at ?? $attempt->created_at ?? now();
        if ($assignments->isNotEmpty() && !$assignments->contains(fn ($a) => $a->isAvailableOn($startedAt))) {
            return redirect()->back()->withErrors(['error' => self::OUT_OF_WINDOW_MESSAGE]);
        }

        $validated = $request->validate([
            'answers' => 'required|array',
            // LF-100399 — `distinct`: o mesmo id duas vezes batia no índice único
            // (attempt_id, question_id) e dava 500; passa a ser erro de validação.
            'answers.*.question_id' => 'required|distinct|exists:academy_quiz_questions,id',
            'answers.*.selected_option_id' => 'nullable|exists:academy_quiz_question_options,id',
            // LF-100225 — perguntas com várias respostas certas enviam o conjunto.
            'answers.*.selected_option_ids' => 'nullable|array',
            'answers.*.selected_option_ids.*' => 'integer|exists:academy_quiz_question_options,id',
            'answers.*.text_answer' => 'nullable|string',
        ]);

        // LF-100564 — duas entregas simultâneas da mesma tentativa (duplo clique,
        // dois separadores) passavam ambas a verificação «ainda em curso» acima:
        // a tentativa era corrigida duas vezes (respostas duplicadas, nota e aviso
        // de reprovação repetidos). A correção e a gravação correm agora numa
        // transação que começa por bloquear a linha do formando (como o start(),
        // LF-100400) e volta a ler o estado da tentativa já com o bloqueio: a
        // segunda entrega encontra-a entregue e não faz nada, devolvendo o
        // resultado da primeira. Os avisos saem depois do commit, nunca dentro.
        $graded = DB::transaction(function () use ($attempt, $trainee, $validated) {
            AcademyTrainee::whereKey($trainee->id)->lockForUpdate()->first();

            $currentStatus = AcademyQuizAttempt::whereKey($attempt->id)->lockForUpdate()->value('status');
            if ($currentStatus !== 'in_progress') {
                return null;
            }

            $totalScore = 0;
            $maxScore = 0;
            // LF-16 (correção do fluxo de testes) — um teste em que TODAS as perguntas
            // são de correção automática (escolha múltipla / verdadeiro-falso, sem a
            // opção "Outra") não tem nada para o formador avaliar à mão. Sem esta
            // distinção a tentativa ficava presa em "Submetido" à espera de uma
            // avaliação que nunca podia acontecer (o formulário de avaliação só
            // aparece quando há perguntas manuais), e o formando nunca via a nota —
            // que, no entanto, já estava calculada. Correção manual = pergunta de
            // texto OU opção "Outra" escolhida (a regra do formulário de avaliação).
            // As perguntas de texto contam-se no TESTE, não nas respostas enviadas:
            // um pedido que omita uma resposta aberta não pode transformar o teste
            // em correção automática e saltar o formador.
            $needsManualGrading = $attempt->quiz->questions->contains(fn ($q) => $q->tipo === 'text');

            // Process each answer
            foreach ($validated['answers'] as $answerData) {
                $question = $attempt->quiz->questions->find($answerData['question_id']);
                if (!$question) continue;

                $maxScore += $question->pontuacao;

                $isCorrect = null;
                $pointsObtained = 0;

                $selectedOptionId = $answerData['selected_option_id'] ?? null;
                $selectedOptionIds = null;

                // LF-100225 — pergunta com várias respostas certas: tudo ou nada.
                // Vale os pontos só se o conjunto escolhido for exatamente o das
                // opções certas; a opção «Outra» continua a ir para o formador.
                if ($question->tipo === 'multiple_choice' && $question->allowsMultipleAnswers()) {
                    $validIds = $question->options->pluck('id')->map(fn ($id) => (int) $id)->all();
                    // Um separador antigo (aberto antes desta mudança) envia só
                    // `selected_option_id`: vale como conjunto de um elemento.
                    $rawIds = $answerData['selected_option_ids'] ?? [];
                    if (! $rawIds && $selectedOptionId) {
                        $rawIds = [$selectedOptionId];
                    }
                    $selectedOptionIds = collect($rawIds)
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->filter(fn ($id) => in_array($id, $validIds, true))
                        ->sort()
                        ->values()
                        ->all();
                    // `selected_option_id` guarda a opção «Outra» quando está marcada:
                    // é por ela que o ecrã do formador e o grade() reconhecem uma
                    // resposta que precisa de correção manual.
                    $otherId = $question->options->whereIn('id', $selectedOptionIds)->firstWhere('is_other_option', true)?->id;
                    $selectedOptionId = $otherId ?? ($selectedOptionIds[0] ?? null);

                    if ($selectedOptionIds) {
                        $selectedOptions = $question->options->whereIn('id', $selectedOptionIds);

                        if ($selectedOptions->contains(fn ($o) => $o->is_other_option)) {
                            $isCorrect = null; // Requires manual grading
                            $pointsObtained = 0;
                            $needsManualGrading = true;
                        } else {
                            $correctIds = $question->options->where('is_correct', true)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                            $isCorrect = $selectedOptionIds === $correctIds;
                            $pointsObtained = $isCorrect ? $question->pontuacao : 0;
                            $totalScore += $pointsObtained;
                        }
                    } else {
                        $isCorrect = false;
                    }
                } elseif (in_array($question->tipo, ['multiple_choice', 'true_false']) && $selectedOptionId) {
                    // Auto-validate option-based questions
                    $selectedOption = $question->options->find($selectedOptionId);

                    // If "Other" option is selected, mark for manual grading
                    if ($selectedOption && $selectedOption->is_other_option) {
                        $isCorrect = null; // Requires manual grading
                        $pointsObtained = 0; // No points until trainer grades
                        $needsManualGrading = true;
                    } else {
                        $isCorrect = $selectedOption ? $selectedOption->is_correct : false;
                        $pointsObtained = $isCorrect ? $question->pontuacao : 0;
                        $totalScore += $pointsObtained;
                    }
                } elseif ($question->tipo === 'text') {
                    // Resposta aberta: só o formador a pode pontuar.
                    $needsManualGrading = true;
                }

                // Create answer record
                $attempt->answers()->create([
                    'question_id' => $answerData['question_id'],
                    'selected_option_id' => $selectedOptionId,
                    'selected_option_ids' => $selectedOptionIds,
                    'text_answer' => $answerData['text_answer'] ?? null,
                    'is_correct' => $isCorrect,
                    'pontuacao_obtida' => $pointsObtained,
                ]);
            }

            // Update attempt. Sem perguntas de correção manual, a tentativa é
            // finalizada já como "Avaliado" (nota automática) e o formando vê o
            // resultado na hora; com perguntas manuais, fica "Submetido" à espera do
            // formador.
            $attempt->update([
                'completed_at' => now(),
                'score' => $totalScore,
                'status' => $needsManualGrading ? 'completed' : 'graded',
                'evaluated_at' => $needsManualGrading ? null : now(),
            ]);

            return [$totalScore, $needsManualGrading];
        });

        if ($graded === null) {
            // Quem chega aqui é sempre o formando (firstOrFail acima).
            return redirect()->route('academy.trainee.quiz-attempts.show', $attempt->id);
        }

        [$totalScore, $needsManualGrading] = $graded;

        // A nota automática é a final: se reprova, o aviso do LF-072 tem de sair
        // aqui, porque esta tentativa nunca vai passar pela avaliação do formador.
        if (!$needsManualGrading) {
            $this->notifyIfReproved($attempt, (float) $totalScore);
        }

        // Determine the correct route based on user role
        $user = Auth::user();
        $isTrainee = AcademyTrainee::where('user_id', $user->id)->exists();

        // LF-306 — notify the DA (Diretor de Academia) that a trainee submitted the
        // test, and LF-258 — issue the day's document to the trainee. Both fire only
        // when a trainee submits, and are best-effort (never block the submission).
        if ($isTrainee) {
            try {
                $attempt->loadMissing(['quiz.module', 'trainee.user']);
                \App\Services\EmailNotificationService::send('test_submitted', [
                    'trainee_name' => $attempt->trainee->user->name ?? 'Um formando',
                    'quiz_title' => $attempt->quiz->titulo ?? $attempt->quiz->title ?? 'Teste de avaliação',
                    'module_name' => $attempt->quiz->module?->nome ?? 'N/A',
                    // The management "show" URI is shadowed by the trainee route of the
                    // same path; the DA reaches the attempt through the formador route.
                    'attempt_url' => \App\Support\AppUrl::route('academy.trainer.quiz-attempts.show', $attempt->id),
                    'date' => now()->format('d/m/Y'),
                ], $attempt);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Falha ao notificar DA da submissão do teste: ' . $e->getMessage());
            }

            try {
                app(\App\Services\Academy\AcademyTestAutomationService::class)->issueDayDocument($attempt);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Falha ao emitir documento do dia: ' . $e->getMessage());
            }

            // LF-100170 — avaliação positiva na escolha múltipla: se a Academia
            // ficou concluída, gera a minuta do contrato de consultor.
            try {
                app(\App\Services\Academy\AcademyConsultantContractService::class)->handleEvaluatedAttempt($attempt);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Falha ao gerar contrato de consultor: ' . $e->getMessage());
            }
        }

        if ($isTrainee) {
            return redirect()->route('academy.trainee.quiz-attempts.show', $attempt->id)->with('success', 'Teste de avaliação submetido com sucesso.');
        } else {
            // LF-100435 — academy.quiz-attempts.show não existe (ver routes/academy.php).
            return redirect()->route('academy.trainer.quiz-attempts.show', $attempt->id)->with('success', 'Teste de avaliação submetido com sucesso.');
        }
    }

    public function show($attemptId)
    {
        // Both AcademyDirector and Trainers can view quiz attempts
        // Only Trainers can grade (see grade() method)
        $attempt = AcademyQuizAttempt::with([
            'quiz.module',
            'quiz.sections.questions.options',
            'quiz.questions.options',
            'answers.question',
            'answers.selectedOption',
            // LF-100412 — o ecrã mostra só o nome do formando.
            'trainee.user:id,name',
        ])->findOrFail($attemptId);

        $user = Auth::user();
        $isTrainee = (int) $attempt->trainee?->user_id === (int) $user->id;
        $isFormador = AcademyTrainer::where('user_id', $user->id)->exists();

        // LF-100422 — quem abre a tentativa tem de ter direito a ela. Antes, um
        // formando que mudasse o número no URL caía no ecrã de gestão (chave de
        // respostas + respostas do colega) e um formador abria as de qualquer turma.
        if (!$isTrainee && !$this->canViewAsStaff($user, $attempt)) {
            abort(403);
        }

        // Use different views based on user role
        if ($isTrainee) {
            // Hide the answer key from the trainee: which option is correct and
            // whether each given answer was right/wrong. Points are still shown.
            $this->stripAnswerKeyForTrainee($attempt->quiz);
            $attempt->answers->each(function ($answer) {
                $answer->makeHidden('is_correct');
                if ($answer->selectedOption) {
                    $answer->selectedOption->makeHidden('is_correct');
                }
            });

            return Inertia::render('Academy/Trainee/QuizResults', [
                'attempt' => $attempt,
                'isTrainee' => $isTrainee,
                'isFormador' => $isFormador,
            ]);
        } else {
            return Inertia::render('Academy/Quizzes/Results', [
                'attempt' => $attempt,
                'isTrainee' => $isTrainee,
                'isFormador' => $isFormador,
            ]);
        }
    }

    /**
     * LF-100422 — leitura de uma tentativa alheia: Diretor da Academia / CEO /
     * SuperAdmin veem todas; um formador só as de formandos inscritos numa turma
     * em que é formador principal ou adicional (a regra de grade()). Os outros
     * papéis, incluindo o formando, não veem tentativas de terceiros.
     */
    private function canViewAsStaff($user, AcademyQuizAttempt $attempt): bool
    {
        if ($user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin'])) {
            return true;
        }

        if (!$user->hasRole('Trainer')) {
            return false;
        }

        $trainer = AcademyTrainer::where('user_id', $user->id)->first();
        if (!$trainer) {
            return false;
        }

        return AcademyClassEnrollment::active()->where('trainee_id', $attempt->trainee_id)
            ->whereIn('class_id', AcademyClass::forTrainer($trainer->id)->select('id'))
            ->exists();
    }

    public function grade(Request $request, $attemptId)
    {
        $attempt = AcademyQuizAttempt::with(['quiz.questions', 'answers.question', 'answers.selectedOption', 'enrollment'])->findOrFail($attemptId);
        $user = Auth::user();

        // Only Academy Directors/CEO/SuperAdmin and the affiliated trainer can grade
        $isAcademyDirector = $user->hasAnyRole(['AcademyDirector', 'CEO', 'SuperAdmin']);

        if (!$isAcademyDirector) {
            $trainer = AcademyTrainer::where('user_id', $user->id)->first();

            if (!$trainer) {
                abort(403, 'Apenas formadores e diretores da academia podem avaliar testes de avaliação.');
            }

            // Verify this trainer is affiliated with the trainee's class
            $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id');
            $isAffiliated = AcademyClassEnrollment::active()->where('trainee_id', $attempt->trainee_id)
                ->whereIn('class_id', $trainerClassIds)
                ->exists();

            if (!$isAffiliated) {
                abort(403, 'Apenas o formador da turma do formando pode avaliar este teste de avaliação.');
            }
        }

        $validated = $request->validate([
            'answers' => 'required|array',
            'answers.*.answer_id' => 'required|exists:academy_quiz_attempt_answers,id',
            'answers.*.pontuacao_obtida' => 'required|numeric|min:0',
            'final_score' => 'required|numeric|min:0',
        ]);

        // Validate that scores don't exceed maximum for each question
        foreach ($validated['answers'] as $answerData) {
            $answer = $attempt->answers->find($answerData['answer_id']);
            if ($answer && $answer->question) {
                $maxScore = $answer->question->pontuacao;
                if ($answerData['pontuacao_obtida'] > $maxScore) {
                    return redirect()->back()->withErrors([
                        'error' => "A pontuação para a pergunta '{$answer->question->pergunta}' não pode exceder {$maxScore} pontos."
                    ]);
                }
            }
        }

        // Update text question answers and "Other" option answers
        foreach ($validated['answers'] as $answerData) {
            $answer = $attempt->answers->find($answerData['answer_id']);
            if ($answer && $answer->question) {
                // Check if this is a text question or an "Other" option
                $isTextQuestion = $answer->question->tipo === 'text';
                $isOtherOption = $answer->selectedOption && $answer->selectedOption->is_other_option;

                if ($isTextQuestion || $isOtherOption) {
                    $answer->update([
                        'pontuacao_obtida' => $answerData['pontuacao_obtida'],
                        'is_correct' => $answerData['pontuacao_obtida'] > 0,
                    ]);
                }
            }
        }

        // LF-1147 — a avaliação pode ser gravada outra vez (duplo clique, correção
        // da nota): o aviso de reprovação só sai na passagem para «reprovado», não
        // em cada gravação. Duas gravações em paralelo leriam ambas o estado
        // antigo, por isso o estado anterior é lido com a linha bloqueada e a
        // gravação é feita na mesma transação: a segunda espera e já vê a nota
        // da primeira.
        $wasReproved = \Illuminate\Support\Facades\DB::transaction(function () use ($attempt, $validated, $user) {
            $locked = AcademyQuizAttempt::whereKey($attempt->id)->lockForUpdate()->first();
            $was = $locked->status === 'graded'
                && $this->isReproved($attempt, (float) $locked->score);

            $attempt->update([
                'score' => $validated['final_score'],
                'status' => 'graded',
                'evaluated_by' => $user->id,
                'evaluated_at' => now(),
            ]);

            return $was;
        });

        // Create module evaluation if not exists (only if trainee has an enrollment)
        if ($attempt->enrollment_id) {
            AcademyModuleEvaluation::firstOrCreate(
                [
                    'enrollment_id' => $attempt->enrollment_id,
                    'module_id' => $attempt->quiz->module_id,
                ],
                [
                    'evaluation_type' => 'quiz',
                    'quiz_attempt_id' => $attempt->id,
                    'grade' => $validated['final_score'],
                    'evaluated_by' => $user->id,
                    'evaluation_date' => now(),
                ]
            );
        }

        // Notify FinancialDirector if trainee scored below passing threshold (LF-072)
        if (!$wasReproved) {
            $this->notifyIfReproved($attempt, (float) $validated['final_score']);
        }

        // LF-100170 — a correção manual também pode fechar a Academia com
        // aproveitamento (perguntas de texto / opção "Outra").
        try {
            app(\App\Services\Academy\AcademyConsultantContractService::class)->handleEvaluatedAttempt($attempt->fresh());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Falha ao gerar contrato de consultor: ' . $e->getMessage());
        }

        return redirect()->back()->with('success', 'Teste de avaliação avaliado com sucesso.');
    }

    /**
     * LF-072 — avisa (Definições de Email, tipo trainee_reproved) quando a nota
     * final fica abaixo do limiar de aprovação. Chamado pela avaliação do
     * formador e, desde o LF-100237, também pela correção automática de um teste
     * sem perguntas manuais — que nunca passa pela avaliação do formador e, sem
     * isto, reprovava em silêncio. Best effort: nunca parte a avaliação.
     */
    private function isReproved(AcademyQuizAttempt $attempt, float $finalScore): bool
    {
        $attempt->loadMissing('quiz');
        $maxScore = $attempt->quiz->pontuacao_maxima ?? 0;
        $passingThreshold = $attempt->quiz->passing_percentage ?? 0.5;

        return $maxScore > 0 && $finalScore < ($maxScore * $passingThreshold);
    }

    private function notifyIfReproved(AcademyQuizAttempt $attempt, float $finalScore): void
    {
        $attempt->loadMissing(['quiz', 'trainee.user']);

        try {
            $maxScore = $attempt->quiz->pontuacao_maxima ?? 0;

            if ($this->isReproved($attempt, $finalScore)) {
                $traineeName = $attempt->trainee->user->name ?? 'Formando desconhecido';
                \App\Services\EmailNotificationService::send('trainee_reproved', [
                    'attempt_id' => $attempt->id,
                    'trainee_user_id' => $attempt->trainee->user->id ?? null,
                    'trainee_name' => $traineeName,
                    'quiz_name' => $attempt->quiz->titulo ?? $attempt->quiz->title ?? 'Teste',
                    'score' => $finalScore,
                    'max_score' => $maxScore,
                    'date' => now()->format('d/m/Y'),
                ], $attempt);
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send trainee reproved notification: ' . $e->getMessage());
        }
    }
}
