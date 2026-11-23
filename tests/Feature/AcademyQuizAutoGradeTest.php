<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
use App\Models\User;
use App\Notifications\TraineeReprovedNotification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100237 (sub-bug do fluxo de testes) — um teste sem nada para corrigir à
 * mão (só escolha múltipla / verdadeiro-falso, sem a opção «Outra») fica logo
 * «Avaliado» com a nota automática; com uma pergunta aberta, ou com «Outra»
 * escolhida, fica «Submetido» à espera do formador. Uma nota automática abaixo
 * do limiar dispara o aviso de reprovação (LF-072), como a avaliação manual.
 */
class AcademyQuizAutoGradeTest extends TestCase
{
    use RefreshDatabase;

    private AcademyTrainee $trainee;

    private AcademyClassEnrollment $enrollment;

    private AcademyModule $module;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'Trainee', 'Trainer', 'FinancialDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        $user = User::factory()->create();
        $user->assignRole('Trainee');
        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name, 'email' => $user->email, 'contacto' => '910000000', 'status' => 'registered',
        ]);
        $this->trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id, 'class_id' => $class->id,
            'registration_date' => now()->toDateString(), 'status' => 'in_training',
        ]);
        $this->enrollment = AcademyClassEnrollment::create([
            'class_id' => $class->id, 'trainee_id' => $this->trainee->id, 'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled', 'attendance_count' => 0, 'absences_count' => 0,
        ]);
    }

    private function quiz(): AcademyQuiz
    {
        // 10 pontos no total: o limiar de reprovação (50 %) é 5.
        return AcademyQuiz::create(['module_id' => $this->module->id, 'titulo' => 'Teste M1', 'pontuacao_maxima' => 10, 'is_active' => true]);
    }

    /** @return array{0: AcademyQuizQuestion, 1: AcademyQuizQuestionOption, 2: AcademyQuizQuestionOption, 3: AcademyQuizQuestionOption} */
    private function mcq(AcademyQuiz $quiz, int $points, int $order): array
    {
        $q = AcademyQuizQuestion::create(['quiz_id' => $quiz->id, 'pergunta' => "P{$order}?", 'tipo' => 'multiple_choice', 'ordem' => $order, 'pontuacao' => $points]);
        $right = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Certa', 'is_correct' => true, 'ordem' => 0]);
        $wrong = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Errada', 'is_correct' => false, 'ordem' => 1]);
        $other = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Outra', 'is_correct' => false, 'is_other_option' => true, 'ordem' => 2]);

        return [$q, $right, $wrong, $other];
    }

    private function attempt(AcademyQuiz $quiz): AcademyQuizAttempt
    {
        return AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id, 'trainee_id' => $this->trainee->id, 'enrollment_id' => $this->enrollment->id,
            'started_at' => now(), 'status' => 'in_progress',
        ]);
    }

    private function submit(AcademyQuizAttempt $attempt, array $answers): void
    {
        $this->actingAs($this->trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $answers])
            ->assertRedirect(route('academy.trainee.quiz-attempts.show', $attempt->id));
    }

    public function test_multiple_choice_only_quiz_is_graded_on_submit_with_the_automatic_score(): void
    {
        $quiz = $this->quiz();
        [$q1, $right1] = $this->mcq($quiz, 7, 0);
        [$q2, , $wrong2] = $this->mcq($quiz, 3, 1);
        $attempt = $this->attempt($quiz);

        $this->submit($attempt, [
            ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
            ['question_id' => $q2->id, 'selected_option_id' => $wrong2->id],
        ]);

        $attempt->refresh();
        $this->assertSame('graded', $attempt->status);
        $this->assertEquals(7, (float) $attempt->score);
        $this->assertNotNull($attempt->evaluated_at);
        $this->assertNull($attempt->evaluated_by);
    }

    public function test_a_quiz_with_an_open_question_waits_for_the_trainer(): void
    {
        $quiz = $this->quiz();
        [$q1, $right1] = $this->mcq($quiz, 5, 0);
        $open = AcademyQuizQuestion::create(['quiz_id' => $quiz->id, 'pergunta' => 'Explica.', 'tipo' => 'text', 'ordem' => 1, 'pontuacao' => 5]);
        $attempt = $this->attempt($quiz);

        $this->submit($attempt, [
            ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
            ['question_id' => $open->id, 'text_answer' => 'Porque sim.'],
        ]);

        $attempt->refresh();
        $this->assertSame('completed', $attempt->status);
        $this->assertNull($attempt->evaluated_at);
    }

    public function test_omitting_the_open_answer_from_the_request_does_not_skip_the_trainer(): void
    {
        $quiz = $this->quiz();
        [$q1, $right1] = $this->mcq($quiz, 5, 0);
        AcademyQuizQuestion::create(['quiz_id' => $quiz->id, 'pergunta' => 'Explica.', 'tipo' => 'text', 'ordem' => 1, 'pontuacao' => 5]);
        $attempt = $this->attempt($quiz);

        // Só a resposta de escolha múltipla vai no pedido.
        $this->submit($attempt, [
            ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
        ]);

        $this->assertSame('completed', $attempt->fresh()->status);
    }

    public function test_choosing_the_other_option_waits_for_the_trainer(): void
    {
        $quiz = $this->quiz();
        [$q1, $right1] = $this->mcq($quiz, 5, 0);
        [$q2, , , $other2] = $this->mcq($quiz, 5, 1);
        $attempt = $this->attempt($quiz);

        $this->submit($attempt, [
            ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
            ['question_id' => $q2->id, 'selected_option_id' => $other2->id, 'text_answer' => 'Depende.'],
        ]);

        $this->assertSame('completed', $attempt->fresh()->status);
    }

    public function test_an_automatic_fail_warns_the_financial_director_and_a_pass_does_not(): void
    {
        Notification::fake();
        $fd = User::factory()->create();
        $fd->assignRole('FinancialDirector');

        // Passa: 7 de 10.
        $passQuiz = $this->quiz();
        [$p1, $pRight] = $this->mcq($passQuiz, 7, 0);
        [$p2, , $pWrong] = $this->mcq($passQuiz, 3, 1);
        $this->submit($this->attempt($passQuiz), [
            ['question_id' => $p1->id, 'selected_option_id' => $pRight->id],
            ['question_id' => $p2->id, 'selected_option_id' => $pWrong->id],
        ]);
        Notification::assertNotSentTo($fd, TraineeReprovedNotification::class);

        // Reprova: 3 de 10.
        $failQuiz = $this->quiz();
        [$f1, , $fWrong] = $this->mcq($failQuiz, 7, 0);
        [$f2, $fRight] = $this->mcq($failQuiz, 3, 1);
        $failed = $this->attempt($failQuiz);
        $this->submit($failed, [
            ['question_id' => $f1->id, 'selected_option_id' => $fWrong->id],
            ['question_id' => $f2->id, 'selected_option_id' => $fRight->id],
        ]);

        $this->assertSame('graded', $failed->fresh()->status);
        Notification::assertSentToTimes($fd, TraineeReprovedNotification::class, 1);
    }

    public function test_a_mixed_quiz_with_a_low_provisional_score_does_not_warn_before_the_trainer_grades(): void
    {
        Notification::fake();
        $fd = User::factory()->create();
        $fd->assignRole('FinancialDirector');

        // Âncora: um teste só de escolha múltipla com 3/10 avisa.
        $mcqOnly = $this->quiz();
        [$a1, , $aWrong] = $this->mcq($mcqOnly, 7, 0);
        [$a2, $aRight] = $this->mcq($mcqOnly, 3, 1);
        $this->submit($this->attempt($mcqOnly), [
            ['question_id' => $a1->id, 'selected_option_id' => $aWrong->id],
            ['question_id' => $a2->id, 'selected_option_id' => $aRight->id],
        ]);
        Notification::assertSentToTimes($fd, TraineeReprovedNotification::class, 1);

        // O mesmo 3/10 provisório com uma pergunta aberta por corrigir: nada.
        $mixed = $this->quiz();
        [$m1, $mRight] = $this->mcq($mixed, 3, 0);
        $open = AcademyQuizQuestion::create(['quiz_id' => $mixed->id, 'pergunta' => 'Explica.', 'tipo' => 'text', 'ordem' => 1, 'pontuacao' => 7]);
        $this->submit($this->attempt($mixed), [
            ['question_id' => $m1->id, 'selected_option_id' => $mRight->id],
            ['question_id' => $open->id, 'text_answer' => 'Resposta longa.'],
        ]);
        Notification::assertSentToTimes($fd, TraineeReprovedNotification::class, 1);
    }

    public function test_a_delivered_quiz_cannot_be_restarted_until_it_is_reassigned(): void
    {
        $quiz = $this->quiz();
        [$q1, , $wrong1] = $this->mcq($quiz, 10, 0);
        $assignment = AcademyQuizAssignment::create([
            'quiz_id' => $quiz->id, 'trainee_id' => $this->trainee->id, 'available_from' => now()->subDay(),
        ]);
        $start = fn () => $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id));

        // Primeira tentativa: começa, entrega, fica avaliada com 0.
        $start()->assertRedirect();
        $first = AcademyQuizAttempt::where('quiz_id', $quiz->id)->sole();
        $this->submit($first, [['question_id' => $q1->id, 'selected_option_id' => $wrong1->id]]);
        $this->assertSame('graded', $first->fresh()->status);

        // Voltar a /iniciar sem nova atribuição: recusado, nenhuma tentativa nova.
        $this->travel(5)->minutes();
        $start()->assertRedirect(route('academy.trainee.quizzes'))->assertSessionHas('error');
        $this->assertSame(1, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());

        // O formador volta a atribuir (a página de atribuição: «Permitir nova tentativa»).
        $this->travel(5)->minutes();
        $assignment->update(['available_from' => now()]);
        $start()->assertRedirect();
        $this->assertSame(2, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());
    }

    public function test_a_quiz_waiting_for_the_trainer_cannot_be_restarted_either(): void
    {
        $quiz = $this->quiz();
        [$q1, $right1] = $this->mcq($quiz, 5, 0);
        $open = AcademyQuizQuestion::create(['quiz_id' => $quiz->id, 'pergunta' => 'Explica.', 'tipo' => 'text', 'ordem' => 1, 'pontuacao' => 5]);
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'trainee_id' => $this->trainee->id, 'available_from' => now()->subDay()]);
        $start = fn () => $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id));

        $start()->assertRedirect();
        $first = AcademyQuizAttempt::where('quiz_id', $quiz->id)->sole();
        $this->submit($first, [
            ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
            ['question_id' => $open->id, 'text_answer' => 'Porque sim.'],
        ]);
        $this->assertSame('completed', $first->fresh()->status);

        $this->travel(5)->minutes();
        $start()->assertRedirect(route('academy.trainee.quizzes'))->assertSessionHas('error');
        $this->assertSame(1, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());
    }

    public function test_a_new_class_assignment_after_the_delivery_reopens_the_quiz(): void
    {
        $quiz = $this->quiz();
        [$q1, , $wrong1] = $this->mcq($quiz, 10, 0);
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'class_id' => $this->enrollment->class_id, 'available_from' => now()->subDay()]);
        $start = fn () => $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id));

        $start()->assertRedirect();
        $this->submit(AcademyQuizAttempt::where('quiz_id', $quiz->id)->sole(), [['question_id' => $q1->id, 'selected_option_id' => $wrong1->id]]);
        $this->travel(5)->minutes();
        $start()->assertSessionHas('error');
        $this->assertSame(1, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());

        // A turma recebe o teste outra vez (assign() cria sempre uma linha nova para turmas).
        $this->travel(5)->minutes();
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'class_id' => $this->enrollment->class_id, 'available_from' => now()]);
        $start()->assertSessionMissing('error');
        $this->assertSame(2, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());
    }

    public function test_the_guard_is_per_trainee_a_classmate_neither_blocks_nor_reopens(): void
    {
        $quiz = $this->quiz();
        [$q1, , $wrong1] = $this->mcq($quiz, 10, 0);
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'class_id' => $this->enrollment->class_id, 'available_from' => now()->subDay()]);

        $mateUser = User::factory()->create();
        $mateUser->assignRole('Trainee');
        $mateCandidate = AcademyCandidate::create([
            'nome_completo' => $mateUser->name, 'email' => $mateUser->email, 'contacto' => '910000001', 'status' => 'registered',
        ]);
        $mate = AcademyTrainee::create(['candidate_id' => $mateCandidate->id, 'user_id' => $mateUser->id, 'class_id' => $this->enrollment->class_id, 'registration_date' => now()->toDateString(), 'status' => 'in_training']);
        AcademyClassEnrollment::create([
            'class_id' => $this->enrollment->class_id, 'trainee_id' => $mate->id, 'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled', 'attendance_count' => 0, 'absences_count' => 0,
        ]);

        // A colega entrega primeiro: eu continuo a poder começar.
        $this->actingAs($mateUser)->post(route('academy.trainee.quizzes.start', $quiz->id))->assertRedirect();
        $mateAttempt = AcademyQuizAttempt::where('trainee_id', $mate->id)->sole();
        $this->actingAs($mateUser)->post(route('academy.trainee.quiz-attempts.submit', $mateAttempt->id), [
            'answers' => [['question_id' => $q1->id, 'selected_option_id' => $wrong1->id]],
        ]);
        $this->assertSame('graded', $mateAttempt->fresh()->status);

        $this->travel(5)->minutes();
        $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id))->assertSessionMissing('error');
        $mine = AcademyQuizAttempt::where('trainee_id', $this->trainee->id)->sole();
        $this->submit($mine, [['question_id' => $q1->id, 'selected_option_id' => $wrong1->id]]);

        // O teste é reatribuído só à colega: a mim não reabre.
        $this->travel(5)->minutes();
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'trainee_id' => $mate->id, 'available_from' => now()]);
        $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id))->assertSessionHas('error');
        $this->assertSame(1, AcademyQuizAttempt::where('trainee_id', $this->trainee->id)->count());
    }

    public function test_reassigning_through_the_page_with_the_same_dates_reopens_the_quiz(): void
    {
        $director = User::factory()->create();
        $director->assignRole('AcademyDirector');
        $quiz = $this->quiz();
        [$q1, , $wrong1] = $this->mcq($quiz, 10, 0);
        $window = ['trainee_ids' => [$this->trainee->id], 'available_from' => now()->toDateString(), 'available_until' => now()->addWeek()->toDateString()];

        $this->actingAs($director)->post(route('academy.quizzes.assign', $quiz->id), $window)->assertSessionHas('success');
        $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id))->assertSessionMissing('error');
        $this->submit(AcademyQuizAttempt::where('quiz_id', $quiz->id)->sole(), [['question_id' => $q1->id, 'selected_option_id' => $wrong1->id]]);

        // Âncora: sem reatribuição, recusado.
        $this->travel(10)->minutes();
        $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id))->assertSessionHas('error');

        // O Diretor carrega outra vez em «Atribuir» com as mesmas datas.
        $this->travel(1)->minutes();
        $this->actingAs($director)->post(route('academy.quizzes.assign', $quiz->id), $window)->assertSessionHas('success');
        $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id))->assertSessionMissing('error');
        $this->assertSame(2, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());
    }

    public function test_an_unfinished_attempt_is_resumed_even_next_to_a_delivered_one(): void
    {
        $quiz = $this->quiz();
        [$q1, , $wrong1] = $this->mcq($quiz, 10, 0);
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'trainee_id' => $this->trainee->id, 'available_from' => now()->subDay()]);
        // Estado herdado de antes da guarda: uma entregue e outra a meio.
        $delivered = $this->attempt($quiz);
        $this->submit($delivered, [['question_id' => $q1->id, 'selected_option_id' => $wrong1->id]]);
        $this->assertSame('graded', $delivered->fresh()->status);
        $open = $this->attempt($quiz);

        $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id))
            ->assertRedirect(route('academy.trainee.quiz-attempts.take', $open->id));
        $this->assertSame(2, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());
    }

    /**
     * LF-100400 — dois arranques simultâneos do mesmo teste criavam duas
     * tentativas: cada pedido via «nenhuma a meio» antes de o outro gravar a
     * sua. A guarda é o bloqueio da linha do formando, na mesma transação que
     * a procura da tentativa a meio e a criação: um segundo pedido espera pelo
     * primeiro e encontra a tentativa dele. Um teste de um só processo não
     * consegue intercalar dois pedidos, por isso afirma-se a ordem das
     * consultas que dá a garantia (bloqueio antes da procura e da criação, as
     * três dentro da mesma transação).
     */
    public function test_start_locks_the_trainee_row_before_looking_up_and_creating_the_attempt(): void
    {
        $quiz = $this->quiz();
        $this->mcq($quiz, 10, 0);
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'trainee_id' => $this->trainee->id, 'available_from' => now()->subDay()]);

        $baseLevel = DB::transactionLevel();
        $log = [];
        DB::listen(function (QueryExecuted $query) use (&$log, $baseLevel) {
            $log[] = ['sql' => strtolower($query->sql), 'in_tx' => DB::transactionLevel() > $baseLevel];
        });

        $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id))->assertRedirect();

        $find = function (callable $match) use (&$log): ?int {
            foreach ($log as $i => $entry) {
                if ($match($entry['sql'])) {
                    return $i;
                }
            }

            return null;
        };
        $lock = $find(fn ($sql) => str_contains($sql, 'from `academy_trainees`') && str_ends_with($sql, 'for update'));
        $lookup = $find(fn ($sql) => str_contains($sql, 'from `academy_quiz_attempts`') && str_contains($sql, '`status` = ?'));
        $insert = $find(fn ($sql) => str_starts_with($sql, 'insert into `academy_quiz_attempts`'));

        $this->assertNotNull($lock, 'start() não bloqueia a linha do formando.');
        $this->assertNotNull($lookup);
        $this->assertNotNull($insert);
        $this->assertLessThan($lookup, $lock, 'o bloqueio tem de vir antes da procura da tentativa a meio.');
        $this->assertLessThan($insert, $lock);
        foreach ([$lock, $lookup, $insert] as $i) {
            $this->assertTrue($log[$i]['in_tx'], 'bloqueio, procura e criação têm de correr na mesma transação: '.$log[$i]['sql']);
        }
    }

    public function test_a_second_start_while_the_first_is_open_returns_the_same_attempt(): void
    {
        $quiz = $this->quiz();
        $this->mcq($quiz, 10, 0);
        AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'trainee_id' => $this->trainee->id, 'available_from' => now()->subDay()]);
        $start = fn () => $this->actingAs($this->trainee->user)->post(route('academy.trainee.quizzes.start', $quiz->id));

        $start()->assertRedirect();
        $first = AcademyQuizAttempt::where('quiz_id', $quiz->id)->sole();

        $start()->assertRedirect(route('academy.trainee.quiz-attempts.take', $first->id));
        $this->assertSame(1, AcademyQuizAttempt::where('quiz_id', $quiz->id)->count());
    }

    /**
     * LF-100564 — duas entregas simultâneas da mesma tentativa passavam ambas a
     * verificação «ainda em curso» e corrigiam-na duas vezes. A guarda é o
     * bloqueio da linha do formando, na mesma transação que volta a ler o estado
     * da tentativa e grava respostas e nota. Um teste de um só processo não
     * intercala dois pedidos: afirma-se a ordem das consultas que dá a garantia.
     */
    public function test_submit_locks_the_trainee_row_before_grading_and_saving_the_answers(): void
    {
        $quiz = $this->quiz();
        [$q1, $right1] = $this->mcq($quiz, 10, 0);
        $attempt = $this->attempt($quiz);

        $baseLevel = DB::transactionLevel();
        $log = [];
        DB::listen(function (QueryExecuted $query) use (&$log, $baseLevel) {
            $log[] = ['sql' => strtolower($query->sql), 'in_tx' => DB::transactionLevel() > $baseLevel];
        });

        $this->submit($attempt, [['question_id' => $q1->id, 'selected_option_id' => $right1->id]]);

        $find = function (callable $match) use (&$log): ?int {
            foreach ($log as $i => $entry) {
                if ($match($entry['sql'])) {
                    return $i;
                }
            }

            return null;
        };
        $lock = $find(fn ($sql) => str_contains($sql, 'from `academy_trainees`') && str_ends_with($sql, 'for update'));
        $recheck = $find(fn ($sql) => str_contains($sql, 'from `academy_quiz_attempts`') && str_ends_with($sql, 'for update'));
        $answer = $find(fn ($sql) => str_starts_with($sql, 'insert into `academy_quiz_attempt_answers`'));
        $update = $find(fn ($sql) => str_starts_with($sql, 'update `academy_quiz_attempts`'));

        $this->assertNotNull($lock, 'submit() não bloqueia a linha do formando.');
        $this->assertNotNull($recheck, 'submit() não volta a ler o estado da tentativa com bloqueio.');
        $this->assertNotNull($answer);
        $this->assertNotNull($update);
        $this->assertLessThan($recheck, $lock, 'o bloqueio do formando tem de vir antes da releitura do estado.');
        $this->assertLessThan($answer, $recheck);
        $this->assertLessThan($update, $recheck);
        foreach ([$lock, $recheck, $answer, $update] as $i) {
            $this->assertTrue($log[$i]['in_tx'], 'bloqueio, releitura e gravação têm de correr na mesma transação: '.$log[$i]['sql']);
        }
    }

    public function test_a_second_submit_of_the_same_attempt_is_a_no_op_that_returns_the_first_result(): void
    {
        Notification::fake();
        $quiz = $this->quiz();
        [$q1, , $wrong1] = $this->mcq($quiz, 10, 0);
        $attempt = $this->attempt($quiz);
        $payload = ['answers' => [['question_id' => $q1->id, 'selected_option_id' => $wrong1->id]]];

        $this->submit($attempt, $payload['answers']);
        $first = $attempt->fresh();

        // Entrega repetida em sequência: apanhada pela verificação inicial.
        // A corrida real (as duas passam essa verificação) é a coberta pelo teste
        // de bloqueio acima e pela corrida de 2 processos descrita no PR.
        $this->travel(5)->minutes();
        $this->actingAs($this->trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), $payload)
            ->assertRedirect();

        $again = $attempt->fresh();
        $this->assertSame(1, $again->answers()->count());
        $this->assertSame($first->score, $again->score);
        $this->assertEquals($first->completed_at, $again->completed_at);
    }

    /**
     * LF-100399 — um pedido feito à mão com o mesmo `question_id` duas vezes
     * batia no índice único (attempt_id, question_id) e devolvia 500. A
     * transação já desfazia tudo, por isso a tentativa não ficava presa; mas a
     * resposta tem de ser um erro de validação, não um 500.
     */
    public function test_a_repeated_question_id_is_a_validation_error_not_a_500(): void
    {
        config(['app.debug' => false]);
        $quiz = $this->quiz();
        [$q1, $right1, $wrong1] = $this->mcq($quiz, 7, 0);
        $attempt = $this->attempt($quiz);

        $this->actingAs($this->trainee->user)
            ->from(route('academy.trainee.quiz-attempts.show', $attempt->id))
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => [
                ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
                ['question_id' => $q1->id, 'selected_option_id' => $wrong1->id],
            ]])
            ->assertRedirect(route('academy.trainee.quiz-attempts.show', $attempt->id))
            ->assertSessionHasErrors('answers.1.question_id');

        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->status);
        $this->assertNull($attempt->score);
        $this->assertSame(0, DB::table('academy_quiz_attempt_answers')->where('attempt_id', $attempt->id)->count());
    }

    /** LF-100399 — depois do pedido recusado, a entrega normal da mesma tentativa corre: o formando não fica preso. */
    public function test_after_a_rejected_repeated_question_id_the_attempt_can_still_be_submitted(): void
    {
        config(['app.debug' => false]);
        $quiz = $this->quiz();
        [$q1, $right1, $wrong1] = $this->mcq($quiz, 7, 0);
        [$q2, , $wrong2] = $this->mcq($quiz, 3, 1);
        $attempt = $this->attempt($quiz);

        $this->actingAs($this->trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => [
                ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
                ['question_id' => $q1->id, 'selected_option_id' => $wrong1->id],
            ]])
            ->assertSessionHasErrors('answers.1.question_id');

        $this->submit($attempt, [
            ['question_id' => $q1->id, 'selected_option_id' => $right1->id],
            ['question_id' => $q2->id, 'selected_option_id' => $wrong2->id],
        ]);

        $attempt->refresh();
        $this->assertSame('graded', $attempt->status);
        $this->assertEquals(7, (float) $attempt->score);
        $this->assertSame(2, DB::table('academy_quiz_attempt_answers')->where('attempt_id', $attempt->id)->count());
    }
}
