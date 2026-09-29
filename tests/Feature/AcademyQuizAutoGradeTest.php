<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
use App\Models\User;
use App\Notifications\TraineeReprovedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
