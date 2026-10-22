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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100401 — a janela «disponível de / até» de uma atribuição de teste vale
 * no servidor: fora dela o formando não inicia nem entrega o teste, mesmo
 * fazendo o POST à mão (a lista do formando já o escondia).
 */
class AcademyQuizAvailabilityWindowTest extends TestCase
{
    use RefreshDatabase;

    private AcademyTrainee $trainee;

    private AcademyClass $class;

    private AcademyClassEnrollment $enrollment;

    private AcademyQuiz $quiz;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'Trainee', 'Trainer', 'FinancialDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $this->class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        $user = User::factory()->create();
        $user->assignRole('Trainee');
        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name, 'email' => $user->email, 'contacto' => '910000000', 'status' => 'registered',
        ]);
        $this->trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id, 'class_id' => $this->class->id,
            'registration_date' => now()->toDateString(), 'status' => 'in_training',
        ]);
        $this->enrollment = AcademyClassEnrollment::create([
            'class_id' => $this->class->id, 'trainee_id' => $this->trainee->id, 'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled', 'attendance_count' => 0, 'absences_count' => 0,
        ]);
        $this->quiz = AcademyQuiz::create(['module_id' => $module->id, 'titulo' => 'Teste M1', 'pontuacao_maxima' => 10, 'is_active' => true]);
    }

    private function assign(?string $from, ?string $until, bool $toClass = false): AcademyQuizAssignment
    {
        return AcademyQuizAssignment::create([
            'quiz_id' => $this->quiz->id,
            'trainee_id' => $toClass ? null : $this->trainee->id,
            'class_id' => $toClass ? $this->class->id : null,
            'available_from' => $from,
            'available_until' => $until,
        ]);
    }

    private function start()
    {
        return $this->actingAs($this->trainee->user)
            ->post(route('academy.trainee.quizzes.start', $this->quiz->id));
    }

    private function attemptsCount(): int
    {
        return AcademyQuizAttempt::where('quiz_id', $this->quiz->id)->where('trainee_id', $this->trainee->id)->count();
    }

    public function test_start_before_the_window_opens_is_refused(): void
    {
        $this->assign(now()->addDays(2)->toDateString(), now()->addDays(9)->toDateString());

        $this->start()->assertRedirect(route('academy.trainee.quizzes'))
            ->assertSessionHas('error', 'Este teste de avaliação não está disponível nesta data.');
        $this->assertSame(0, $this->attemptsCount());
    }

    public function test_start_after_the_window_closed_is_refused(): void
    {
        $this->assign(now()->subDays(9)->toDateString(), now()->subDay()->toDateString(), toClass: true);

        $this->start()->assertRedirect(route('academy.trainee.quizzes'))
            ->assertSessionHas('error', 'Este teste de avaliação não está disponível nesta data.');
        $this->assertSame(0, $this->attemptsCount());
    }

    public function test_start_inside_the_window_creates_the_attempt(): void
    {
        // O último dia conta por inteiro.
        $this->assign(now()->subDays(3)->toDateString(), now()->toDateString());

        $response = $this->start();

        $attempt = AcademyQuizAttempt::where('quiz_id', $this->quiz->id)->where('trainee_id', $this->trainee->id)->firstOrFail();
        $response->assertRedirect(route('academy.trainee.quiz-attempts.take', $attempt->id));
    }

    public function test_one_open_assignment_is_enough_when_another_is_closed(): void
    {
        $this->assign(now()->subDays(9)->toDateString(), now()->subDay()->toDateString(), toClass: true);
        $this->assign(null, null);

        $this->start()->assertRedirect();
        $this->assertSame(1, $this->attemptsCount());
    }

    public function test_submit_after_the_window_closed_is_refused_and_the_attempt_stays_open(): void
    {
        $this->assign(now()->subDays(9)->toDateString(), now()->subDay()->toDateString());
        [$question, $option] = $this->question();
        $attempt = $this->attempt();

        $this->actingAs($this->trainee->user)
            ->from(route('academy.trainee.quiz-attempts.take', $attempt->id))
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), [
                'answers' => [['question_id' => $question->id, 'selected_option_id' => $option->id]],
            ])
            ->assertRedirect(route('academy.trainee.quiz-attempts.take', $attempt->id))
            ->assertSessionHasErrors(['error' => 'Este teste de avaliação não está disponível nesta data.']);

        $attempt->refresh();
        $this->assertSame('in_progress', $attempt->status);
        $this->assertNull($attempt->completed_at);
        $this->assertSame(0, $attempt->answers()->count());
    }

    public function test_submit_inside_the_window_is_accepted(): void
    {
        $this->assign(now()->subDays(3)->toDateString(), now()->addDays(3)->toDateString());
        [$question, $option] = $this->question();
        $attempt = $this->attempt();

        $this->actingAs($this->trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), [
                'answers' => [['question_id' => $question->id, 'selected_option_id' => $option->id]],
            ])
            ->assertRedirect(route('academy.trainee.quiz-attempts.show', $attempt->id));

        $this->assertSame('graded', $attempt->refresh()->status);
    }

    /** @return array{0: AcademyQuizQuestion, 1: AcademyQuizQuestionOption} */
    private function question(): array
    {
        $q = AcademyQuizQuestion::create(['quiz_id' => $this->quiz->id, 'pergunta' => 'P?', 'tipo' => 'multiple_choice', 'ordem' => 0, 'pontuacao' => 10]);
        $right = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Certa', 'is_correct' => true, 'ordem' => 0]);

        return [$q, $right];
    }

    private function attempt(): AcademyQuizAttempt
    {
        return AcademyQuizAttempt::create([
            'quiz_id' => $this->quiz->id, 'trainee_id' => $this->trainee->id, 'enrollment_id' => $this->enrollment->id,
            'started_at' => now()->subDays(2), 'status' => 'in_progress',
        ]);
    }
}
