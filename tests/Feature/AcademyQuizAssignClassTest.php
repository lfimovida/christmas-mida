<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyTrainee;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\QuizAvailableNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1932 (Francisco 17/11, «A corrigir» #8): assigning a test to a class
 * answered «Erro no servidor» although the assignment was saved. With two or
 * more trainees, getTargetTrainees() lazy-loaded each enrollment's trainee and
 * Model::preventLazyLoading() (on outside production) threw after the insert:
 * DEV assignment #17 stayed `notification_sent = false`.
 */
class AcademyQuizAssignClassTest extends TestCase
{
    use RefreshDatabase;

    private AcademyClass $class;

    private AcademyQuiz $quiz;

    /** @var AcademyTrainee[] */
    private array $trainees = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        foreach (['AcademyDirector', 'CEO', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $module = AcademyModule::create(['nome' => 'Objetivos', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $this->class = AcademyClass::create(['nome' => 'TESTE 17nov turma', 'tipo' => 'consultor', 'status' => 'in_progress']);
        foreach (['enrolled', 'enrolled', 'dropped'] as $status) {
            $this->trainees[] = $this->trainee($status);
        }
        $this->quiz = AcademyQuiz::create(['module_id' => $module->id, 'titulo' => 'Objetivos', 'pontuacao_maxima' => 10, 'is_active' => true]);
    }

    private function trainee(string $enrollmentStatus): AcademyTrainee
    {
        $user = User::factory()->create();
        $user->assignRole('Trainee');
        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name, 'email' => $user->email, 'contacto' => '910000000', 'status' => 'registered',
        ]);
        $trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id, 'class_id' => $this->class->id,
            'registration_date' => now()->toDateString(), 'status' => 'in_training',
        ]);
        AcademyClassEnrollment::create([
            'class_id' => $this->class->id, 'trainee_id' => $trainee->id, 'enrollment_date' => now()->toDateString(),
            'status' => $enrollmentStatus, 'attendance_count' => 0, 'absences_count' => 0,
        ]);

        return $trainee;
    }

    private function ceo(): User
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');

        return $user;
    }

    public function test_assigning_to_a_class_of_several_trainees_answers_success_and_notifies(): void
    {
        $this->assertTrue(\Illuminate\Database\Eloquent\Model::preventsLazyLoading(), 'the guard that broke DEV must be on here');
        Notification::fake();
        // The seeded «quiz_available» setting (EmailNotificationTypesSeeder): on, sent to the trainee's own email.
        $type = EmailNotificationType::firstOrCreate(
            ['key' => 'quiz_available'],
            ['name' => 'Novo Quiz Disponível', 'description' => 'x', 'category' => 'academy', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => true, 'recipient_type' => 'user_related', 'recipient_roles' => null, 'recipient_emails' => [], 'user_related_field' => 'form_email']
        );

        $this->actingAs($this->ceo())
            ->from(route('academy.quizzes.show', $this->quiz->id))
            ->post(route('academy.quizzes.assign', $this->quiz->id), ['class_id' => $this->class->id])
            ->assertRedirect(route('academy.quizzes.show', $this->quiz->id))
            ->assertSessionHas('success', 'Teste de avaliação atribuído com sucesso. Notificações enviadas.');

        $assignment = AcademyQuizAssignment::sole();
        $this->assertSame($this->class->id, (int) $assignment->class_id);
        $this->assertTrue($assignment->notification_sent);

        // One email per non-dropped trainee (to their own address), none to the dropped one.
        $to = fn (AcademyTrainee $t) => fn ($notification, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) === $t->user->email;
        Notification::assertSentOnDemandTimes(QuizAvailableNotification::class, 2);
        Notification::assertSentOnDemand(QuizAvailableNotification::class, $to($this->trainees[0]));
        Notification::assertSentOnDemand(QuizAvailableNotification::class, $to($this->trainees[1]));
        Notification::assertNotSentTo(new \Illuminate\Notifications\AnonymousNotifiable, QuizAvailableNotification::class, $to($this->trainees[2]));
        Notification::assertCount(2);
    }

    public function test_class_targets_are_the_non_dropped_trainees_with_their_users(): void
    {
        $assignment = AcademyQuizAssignment::create(['quiz_id' => $this->quiz->id, 'class_id' => $this->class->id]);
        // Read back in a batch, as list pages do: this is what arms preventLazyLoading.
        AcademyQuizAssignment::create(['quiz_id' => $this->quiz->id, 'trainee_id' => $this->trainees[0]->id]);
        [$fromBatch, $single] = AcademyQuizAssignment::orderBy('id')->get()->all();

        $targets = $fromBatch->getTargetTrainees();
        $this->assertEqualsCanonicalizing([$this->trainees[0]->id, $this->trainees[1]->id], $targets->pluck('id')->all());
        $this->assertTrue($targets->every(fn ($t) => $t->relationLoaded('user') && $t->user !== null));
        $this->assertSame([$this->trainees[0]->id], $single->getTargetTrainees()->pluck('id')->all());
    }

    public function test_a_failing_write_saves_nothing_and_answers_an_error(): void
    {
        AcademyQuizAssignment::creating(function (AcademyQuizAssignment $assignment) {
            if ($assignment->trainee_id !== null) {
                throw new \RuntimeException('write failed');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->ceo())->post(route('academy.quizzes.assign', $this->quiz->id), [
                'class_id' => $this->class->id, 'trainee_ids' => [$this->trainees[0]->id],
            ]);
            $this->fail('The failed write must surface as an error.');
        } catch (\RuntimeException $e) {
            $this->assertSame('write failed', $e->getMessage());
        }
        $this->assertDatabaseCount('academy_quiz_assignments', 0);
    }
}
