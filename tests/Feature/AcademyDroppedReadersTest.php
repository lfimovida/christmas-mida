<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademySchedule;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Services\MidaDigest\MidaDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100440 — cada leitor que tem de tratar «dropped» como «já não está na
 * turma». Cenário: a turma A tem a Ana (desistiu) e o Bruno (inscrito). Cada
 * teste tem a âncora positiva (o Bruno aparece) e o negativo (a Ana não).
 * Tirar o active() do leitor correspondente deixa o teste vermelho.
 */
class AcademyDroppedReadersTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    private AcademyTrainer $trainerX;

    private AcademyClass $classA;

    private AcademyTrainee $ana;

    private AcademyTrainee $bruno;

    private AcademyClassEnrollment $anaEnrollment;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'Trainer', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->director = $this->userWithRole('AcademyDirector');
        $this->trainerX = $this->trainerRecord();
        $this->classA = $this->makeClass($this->trainerX->id);

        $this->ana = $this->makeTrainee('ana@invalid.example');
        $this->bruno = $this->makeTrainee('bruno@invalid.example');
        $this->anaEnrollment = $this->enrol($this->classA, $this->ana, 'dropped');
        $this->enrol($this->classA, $this->bruno);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function trainerRecord(): AcademyTrainer
    {
        return AcademyTrainer::firstOrCreate(['user_id' => $this->userWithRole('Trainer')->id], ['is_active' => true]);
    }

    private function makeClass(int $trainerId): AcademyClass
    {
        return AcademyClass::create([
            'nome' => 'Turma '.$trainerId,
            'tipo' => 'consultor',
            'status' => 'in_progress',
            'formador_id' => $trainerId,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
        ]);
    }

    private function makeTrainee(string $email): AcademyTrainee
    {
        $user = User::factory()->create(['email' => $email]);
        $user->assignRole('Trainee');
        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name,
            'email' => $email,
            'contacto' => '910000000',
            'status' => 'registered',
        ]);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);
    }

    private function enrol(AcademyClass $class, AcademyTrainee $trainee, string $status = 'enrolled'): AcademyClassEnrollment
    {
        return AcademyClassEnrollment::create([
            'class_id' => $class->id,
            'trainee_id' => $trainee->id,
            'enrollment_date' => now()->toDateString(),
            'status' => $status,
        ]);
    }

    private function makeQuiz(): AcademyQuiz
    {
        return AcademyQuiz::create(['titulo' => 'Teste', 'pontuacao_maxima' => 10, 'is_active' => true]);
    }

    private function makeSchedule(?AcademyClass $class = null, int $daysAhead = 1): AcademySchedule
    {
        $module = AcademyModule::create(['nome' => 'Módulo', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);

        return AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => ($class ?? $this->classA)->id,
            'module_id' => $module->id,
            'title' => 'Aula futura',
            'start_time' => now()->addDays($daysAhead),
            'end_time' => now()->addDays($daysAhead)->addHours(2),
            'status' => 'scheduled',
        ]);
    }

    private function callPrivate(object $obj, string $method, array $args)
    {
        $m = new ReflectionMethod($obj, $method);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    // ---- Formando ---------------------------------------------------------------

    public function test_trainee_quiz_list_ignores_classes_the_trainee_dropped(): void
    {
        $quiz = $this->makeQuiz();
        AcademyQuizAssignment::create([
            'quiz_id' => $quiz->id,
            'class_id' => $this->classA->id,
            'assigned_by' => $this->director->id,
            'available_from' => now()->subDay(),
        ]);

        $this->actingAs($this->bruno->user)->get(route('academy.trainee.quizzes'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('quizzes', 1));

        $this->actingAs($this->ana->user)->get(route('academy.trainee.quizzes'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('quizzes', 0));
    }

    public function test_trainee_calendar_ignores_classes_the_trainee_dropped(): void
    {
        $this->makeSchedule();

        $this->actingAs($this->bruno->user)->get(route('academy.trainee.schedule'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('schedules', 1));

        $this->actingAs($this->ana->user)->get(route('academy.trainee.schedule'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('schedules', 0));
    }

    public function test_my_progress_lists_only_active_enrolments(): void
    {
        $this->actingAs($this->bruno->user)->get(route('academy.trainee.progress'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('enrollments', 1));

        $this->actingAs($this->ana->user)->get(route('academy.trainee.progress'))
            ->assertOk()->assertInertia(fn ($p) => $p->has('enrollments', 0));
    }

    // ---- Avisos e atribuições -------------------------------------------------

    public function test_quiz_assignment_targets_only_active_enrolments(): void
    {
        $assignment = AcademyQuizAssignment::create([
            'quiz_id' => $this->makeQuiz()->id,
            'class_id' => $this->classA->id,
            'assigned_by' => $this->director->id,
            'available_from' => now(),
        ]);

        $ids = $assignment->load('academyClass.enrollments.trainee')->getTargetTrainees()->pluck('id')->all();

        $this->assertSame([$this->bruno->id], $ids);
    }

    /**
     * LF-1852 — atribuir um teste a uma turma com mais de uma inscrição
     * rebentava com LazyLoadingViolationException (trainee/user carregados à
     * preguiça) no envio dos avisos. Pela rota real, sem pré-carregar nada.
     */
    public function test_assigning_a_quiz_to_a_class_does_not_lazy_load_trainees(): void
    {
        $quiz = $this->makeQuiz();

        $this->actingAs($this->director)
            ->post(route('academy.quizzes.assign', $quiz->id), ['class_id' => $this->classA->id])
            ->assertRedirect()
            ->assertSessionHas('success');

        $assignment = AcademyQuizAssignment::where('quiz_id', $quiz->id)->firstOrFail();
        $this->assertTrue((bool) $assignment->notification_sent);
        $this->assertSame([$this->bruno->id], $assignment->fresh()->getTargetTrainees()->pluck('id')->values()->all());
    }

    public function test_new_schedule_emails_skip_a_trainee_who_dropped(): void
    {
        Notification::fake();
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        EmailNotificationType::where('key', 'schedule_created')->firstOrFail()
            ->setting->update(['is_enabled' => true]);
        $schedule = $this->makeSchedule();

        $this->callPrivate(app(\App\Http\Controllers\AcademyScheduleController::class), 'sendScheduleNotifications', [$schedule]);

        $to = [];
        Notification::assertSentOnDemand(
            \App\Notifications\ScheduleCreatedNotification::class,
            function ($n, $channels, AnonymousNotifiable $notifiable) use (&$to) {
                $to[] = $notifiable->routes['mail'] ?? null;

                return true;
            }
        );
        $this->assertContains('bruno@invalid.example', $to);
        $this->assertNotContains('ana@invalid.example', $to);
    }

    // ---- Mida ---------------------------------------------------------------------

    public function test_mida_upcoming_trainings_ignore_a_dropped_class(): void
    {
        $this->makeSchedule();
        $registry = app(MidaToolRegistry::class);

        $bruno = json_decode($this->callPrivate($registry, 'listUpcomingTrainings', [[], $this->bruno->user])['content'], true);
        $ana = json_decode($this->callPrivate($registry, 'listUpcomingTrainings', [[], $this->ana->user])['content'], true);

        $this->assertSame(1, $bruno['returned']);
        $this->assertSame(0, $ana['returned']);
    }

    public function test_mida_digest_upcoming_training_ignores_a_dropped_class(): void
    {
        $this->makeSchedule();
        $digest = app(MidaDigestService::class);

        $this->assertNotNull($this->callPrivate($digest, 'upcomingTraining', [$this->bruno->user]));
        $this->assertNull($this->callPrivate($digest, 'upcomingTraining', [$this->ana->user]));
    }

    // ---- Formador ---------------------------------------------------------------

    public function test_trainer_document_pickers_list_only_active_trainees(): void
    {
        foreach (['academy.trainer.documents.create', 'academy.trainer.documents.index'] as $route) {
            $this->actingAs($this->trainerX->user)->get(route($route))
                ->assertOk()
                ->assertInertia(fn ($p) => $p->where('academyUsers', fn ($list) => collect($list)->pluck('id')->all() === [$this->bruno->user_id]));
        }
    }

    public function test_trainer_trainee_list_excludes_a_dropped_trainee(): void
    {
        $this->actingAs($this->trainerX->user)->get(route('academy.trainer.trainees.index'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->has('trainees', 1)->where('trainees.0.id', $this->bruno->id));
    }

    // ---- Acesso do formador às tentativas ---------------------------------------

    public function test_former_trainer_loses_access_to_attempts_the_current_trainer_keeps_it(): void
    {
        $trainerY = $this->trainerRecord();
        $classB = $this->makeClass($trainerY->id);
        $this->enrol($classB, $this->ana); // a Ana saiu da A (formador X) e está na B (formador Y)
        $enrollmentB = AcademyClassEnrollment::where('class_id', $classB->id)->where('trainee_id', $this->ana->id)->first();

        $attempt = AcademyQuizAttempt::create([
            'quiz_id' => $this->makeQuiz()->id,
            'trainee_id' => $this->ana->id,
            'enrollment_id' => $enrollmentB->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'score' => 5,
            'status' => 'completed',
        ]);

        // Âncora: o formador atual (Y) abre e pode avaliar (a validação responde, não 403).
        $this->actingAs($trainerY->user)
            ->get(route('academy.trainer.quiz-attempts.show', $attempt->id))->assertOk();
        $this->assertNotSame(403, $this->actingAs($trainerY->user)
            ->post(route('academy.trainer.quiz-attempts.grade', $attempt->id), [])->getStatusCode());

        // O antigo formador (X) já não tem ligação ativa à Ana: 403 a ver e a avaliar.
        $this->actingAs($this->trainerX->user)
            ->get(route('academy.trainer.quiz-attempts.show', $attempt->id))->assertForbidden();
        $this->actingAs($this->trainerX->user)
            ->post(route('academy.trainer.quiz-attempts.grade', $attempt->id), [])->assertForbidden();
    }
}
