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
use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100422 — a página de resultados de uma tentativa de teste não verificava
 * a quem pertencia a tentativa: um formando que mudasse o número no URL via o
 * ecrã de gestão (chave de respostas + respostas do colega) e um formador
 * abria tentativas de qualquer turma.
 *
 * Regra: o formando vê só as suas (sem chave de respostas); o formador só as
 * de formandos das turmas em que é principal ou adicional; Diretor da
 * Academia / CEO / SuperAdmin veem todas.
 */
class AcademyQuizAttemptAccessTest extends TestCase
{
    use RefreshDatabase;

    /** Texto único da opção certa — só pode chegar a quem pode ver a chave. */
    private const RIGHT = 'Opção certa LF-100422';

    private const WRONG = 'Opção errada LF-100422';

    private AcademyTrainer $mainTrainer;

    private AcademyTrainer $extraTrainer;

    private AcademyTrainer $otherTrainer;

    private AcademyTrainee $owner;

    private AcademyTrainee $classmate;

    private AcademyTrainee $outsider;

    private AcademyQuizAttempt $attempt;

    private AcademyClassEnrollment $enrollment;

    private AcademyClass $otherClass;

    private int $answerId;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'CEO', 'SuperAdmin', 'Trainer', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->mainTrainer = $this->trainerRecord();
        $this->extraTrainer = $this->trainerRecord();
        $this->otherTrainer = $this->trainerRecord();

        $class = $this->makeClass($this->mainTrainer->id);
        $class->additionalTrainers()->sync([$this->extraTrainer->id]);
        $otherClass = $this->otherClass = $this->makeClass($this->otherTrainer->id);

        $this->owner = $this->trainee('Olga Dona');
        $this->classmate = $this->trainee('Carla Colega');
        $this->outsider = $this->trainee('Filipe Fora');
        $enrollment = $this->enrollment = $this->enroll($class, $this->owner);
        $this->enroll($class, $this->classmate);
        $this->enroll($otherClass, $this->outsider);

        $module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste LF-100422',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);
        $question = AcademyQuizQuestion::create([
            'quiz_id' => $quiz->id,
            'pergunta' => 'Qual a opção certa?',
            'tipo' => 'multiple_choice',
            'ordem' => 0,
            'pontuacao' => 10,
        ]);
        AcademyQuizQuestionOption::create(['question_id' => $question->id, 'opcao' => self::RIGHT, 'is_correct' => true, 'ordem' => 0]);
        $wrong = AcademyQuizQuestionOption::create(['question_id' => $question->id, 'opcao' => self::WRONG, 'is_correct' => false, 'ordem' => 1]);

        $this->attempt = AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $this->owner->id,
            'enrollment_id' => $enrollment->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'score' => 0,
            'status' => 'completed',
        ]);
        $this->answerId = $this->attempt->answers()->create([
            'question_id' => $question->id,
            'selected_option_id' => $wrong->id,
            'is_correct' => false,
            'pontuacao_obtida' => 0,
        ])->id;
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function trainerRecord(): AcademyTrainer
    {
        return AcademyTrainer::create(['user_id' => $this->userWithRole('Trainer')->id, 'is_active' => true]);
    }

    private function makeClass(int $formadorId): AcademyClass
    {
        return AcademyClass::create([
            'nome' => 'Turma LF-100422',
            'tipo' => 'consultor',
            'formador_id' => $formadorId,
            'status' => 'scheduled',
        ]);
    }

    private function trainee(string $name): AcademyTrainee
    {
        $user = $this->userWithRole('Trainee', ['name' => $name]);
        $candidate = AcademyCandidate::create([
            'nome_completo' => $name,
            'email' => $user->email,
            'contacto' => '910000000',
            'status' => 'registered',
        ]);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'status' => 'registered',
            'registration_date' => now()->toDateString(),
        ]);
    }

    private function enroll(AcademyClass $class, AcademyTrainee $trainee): AcademyClassEnrollment
    {
        return AcademyClassEnrollment::create([
            'class_id' => $class->id,
            'trainee_id' => $trainee->id,
            'enrollment_date' => now(),
            'attendance_count' => 0,
            'absences_count' => 0,
            'status' => 'enrolled',
        ]);
    }

    private function attemptJson($response): string
    {
        return json_encode($response->viewData('page')['props']['attempt'], JSON_UNESCAPED_UNICODE);
    }

    // ---- Formando -------------------------------------------------------------

    public function test_trainee_sees_own_attempt_without_the_answer_key(): void
    {
        $response = $this->actingAs($this->owner->user)
            ->get(route('academy.trainee.quiz-attempts.show', $this->attempt->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Trainee/QuizResults')
                ->where('attempt.id', $this->attempt->id));

        // Âncora positiva: as opções e a resposta dada chegam à página.
        $json = $this->attemptJson($response);
        $this->assertStringContainsString(self::RIGHT, $json);
        $this->assertStringContainsString(self::WRONG, $json);
        $this->assertCount(1, $response->viewData('page')['props']['attempt']['answers']);

        // A chave de respostas não: nem nas opções, nem na resposta, nem na opção escolhida.
        $this->assertStringNotContainsString('"is_correct"', $json);
    }

    public function test_trainee_cannot_open_a_classmates_attempt(): void
    {
        // Âncora positiva: a mesma rota abre para a dona.
        $this->actingAs($this->owner->user)
            ->get(route('academy.trainee.quiz-attempts.show', $this->attempt->id))
            ->assertOk();

        // A colega da mesma turma é recusada sem página nenhuma.
        $response = $this->actingAs($this->classmate->user)
            ->get(route('academy.trainee.quiz-attempts.show', $this->attempt->id));

        $response->assertForbidden();
        $this->assertStringNotContainsString(self::RIGHT, $response->getContent());
    }

    // ---- Formador ------------------------------------------------------------

    public static function trainersOfTheClass(): array
    {
        return [
            'formador principal' => ['mainTrainer'],
            'formador adicional' => ['extraTrainer'],
        ];
    }

    /** @dataProvider trainersOfTheClass */
    public function test_trainer_of_the_trainees_class_sees_the_attempt_with_the_answer_key(string $which): void
    {
        $response = $this->actingAs($this->{$which}->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Quizzes/Results')
                ->where('attempt.id', $this->attempt->id));

        // Quem avalia precisa da chave.
        $this->assertStringContainsString('"is_correct"', $this->attemptJson($response));
    }

    public function test_trainer_of_another_class_is_refused(): void
    {
        // Âncora positiva: o formador de fora abre a tentativa do seu formando.
        $own = $this->attempt->replicate()->fill(['trainee_id' => $this->outsider->id, 'enrollment_id' => null]);
        $own->save();
        $this->actingAs($this->otherTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $own->id))
            ->assertOk();

        $this->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertForbidden();
    }

    public function test_trainer_role_without_trainer_record_is_refused(): void
    {
        // Âncora positiva: a mesma rota abre para o formador da turma.
        $this->actingAs($this->mainTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk();

        $this->actingAs($this->userWithRole('Trainer'))
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertForbidden();
    }

    // ---- Turma da própria inscrição da tentativa (show e grade) -------------------

    private function gradeAs(User $user)
    {
        return $this->actingAs($user)->post(route('academy.trainer.quiz-attempts.grade', $this->attempt->id), [
            'answers' => [['answer_id' => $this->answerId, 'pontuacao_obtida' => 10]],
            'final_score' => 10,
        ]);
    }

    public function test_trainer_of_another_class_of_the_same_trainee_cannot_see_or_grade_this_attempt(): void
    {
        // A formanda está também na turma do outro formador, mas a tentativa foi
        // feita pela inscrição na turma do formador principal.
        $this->enroll($this->otherClass, $this->owner);

        $this->actingAs($this->otherTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertForbidden();
        $this->gradeAs($this->otherTrainer->user)->assertForbidden();
        $this->assertSame('completed', $this->attempt->fresh()->status);

        // Âncora positiva: o formador da turma da tentativa vê e avalia.
        $this->actingAs($this->mainTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk();
        $this->gradeAs($this->mainTrainer->user)->assertSessionHasNoErrors();
        $this->assertSame('graded', $this->attempt->fresh()->status);
    }

    public function test_a_dropped_enrollment_closes_the_attempt_to_the_trainer_but_a_completed_one_does_not(): void
    {
        // Âncora positiva: com a inscrição ativa, o formador da turma vê.
        $this->actingAs($this->mainTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk();

        $this->enrollment->update(['status' => 'completed']);
        $this->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))->assertOk();

        $this->enrollment->update(['status' => 'dropped']);
        $this->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))->assertForbidden();
        $this->gradeAs($this->mainTrainer->user)->assertForbidden();
        $this->assertSame('completed', $this->attempt->fresh()->status);

        // A direção continua a ver.
        $this->actingAs($this->userWithRole('AcademyDirector'))
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk();
    }

    public function test_attempt_without_enrollment_is_seen_by_the_trainer_of_an_active_class_only(): void
    {
        $this->attempt->update(['enrollment_id' => null]);

        // Âncora positiva: a formanda está inscrita (ativa) na turma do principal.
        $this->actingAs($this->mainTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk();
        $this->actingAs($this->otherTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertForbidden();

        // Anulada essa inscrição, já nenhum formador a cobre.
        $this->enrollment->update(['status' => 'dropped']);
        $this->actingAs($this->mainTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertForbidden();
    }

    public function test_trainer_of_the_class_the_quiz_was_assigned_to_keeps_access_when_start_stamps_another_enrollment(): void
    {
        // Como no avanço por faltas (LF-261): a formanda fica inscrita na turma
        // nova sem que a antiga deixe de estar ativa, e o teste é dado SÓ à nova.
        $this->attempt->answers()->delete();
        $this->attempt->delete();
        $this->enroll($this->otherClass, $this->owner);
        $quiz = \App\Models\AcademyQuiz::firstOrFail();
        \App\Models\AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'class_id' => $this->otherClass->id]);

        $this->actingAs($this->owner->user)
            ->post(route('academy.trainee.quizzes.start', $quiz->id))
            ->assertRedirect();
        $attempt = AcademyQuizAttempt::where('trainee_id', $this->owner->id)->sole();
        // O cenário só prova algo se start() gravou a inscrição ANTIGA (turma A).
        $this->assertSame($this->enrollment->id, $attempt->enrollment_id);
        $question = $quiz->questions()->firstOrFail();
        $answerId = $attempt->answers()->create([
            'question_id' => $question->id,
            'selected_option_id' => $question->options()->where('is_correct', false)->value('id'),
            'is_correct' => false,
            'pontuacao_obtida' => 0,
        ])->id;
        $attempt->update(['status' => 'completed', 'completed_at' => now()]);

        // O formador da turma a que o teste foi dado vê e avalia, seja qual for a
        // inscrição que start() gravou na tentativa.
        $this->actingAs($this->otherTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $attempt->id))
            ->assertOk();
        $this->actingAs($this->otherTrainer->user)
            ->post(route('academy.trainer.quiz-attempts.grade', $attempt->id), [
                'answers' => [['answer_id' => $answerId, 'pontuacao_obtida' => 10]],
                'final_score' => 10,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('graded', $attempt->fresh()->status);
    }

    public function test_a_different_quiz_assigned_to_the_other_class_does_not_open_this_attempt(): void
    {
        $this->enroll($this->otherClass, $this->owner);
        $quiz = \App\Models\AcademyQuiz::firstOrFail();
        $otherQuiz = \App\Models\AcademyQuiz::create(['module_id' => $quiz->module_id, 'titulo' => 'Outro teste', 'pontuacao_maxima' => 10, 'is_active' => true]);
        \App\Models\AcademyQuizAssignment::create(['quiz_id' => $otherQuiz->id, 'class_id' => $this->otherClass->id]);

        $this->actingAs($this->otherTrainer->user)
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertForbidden();

        // Âncora positiva: com ESTE teste atribuído à turma, o formador dela cobre.
        \App\Models\AcademyQuizAssignment::create(['quiz_id' => $quiz->id, 'class_id' => $this->otherClass->id]);
        $this->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk();
    }

    public static function directorGradeRoutes(): array
    {
        return [
            'AcademyDirector, rota de gestão' => ['AcademyDirector', 'academy.quiz-attempts.grade'],
            'CEO, rota do formador' => ['CEO', 'academy.trainer.quiz-attempts.grade'],
            'SuperAdmin, rota de gestão' => ['SuperAdmin', 'academy.quiz-attempts.grade'],
        ];
    }

    /** @dataProvider directorGradeRoutes */
    public function test_directors_grade_any_attempt(string $role, string $routeName): void
    {
        // Sem formador nenhum ligado à direção: só o papel lhe dá a avaliação.
        $this->actingAs($this->userWithRole($role))
            ->post(route($routeName, $this->attempt->id), [
                'answers' => [['answer_id' => $this->answerId, 'pontuacao_obtida' => 10]],
                'final_score' => 10,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('graded', $this->attempt->fresh()->status);
    }

    // ---- Direção -------------------------------------------------------------

    public static function directorRoles(): array
    {
        return [
            'AcademyDirector' => ['AcademyDirector'],
            'CEO' => ['CEO'],
            'SuperAdmin' => ['SuperAdmin'],
        ];
    }

    /** @dataProvider directorRoles */
    public function test_directors_see_any_attempt(string $role): void
    {
        $this->actingAs($this->userWithRole($role))
            ->get(route('academy.trainer.quiz-attempts.show', $this->attempt->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Quizzes/Results')
                ->where('attempt.id', $this->attempt->id));
    }
}
