<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\TraineeEnrolledInClassNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100253 — ao ser inscrito numa turma, o formando recebe um email a avisar
 * da formação marcada. O envio passa pelas Definições de Email (tipo
 * trainee_enrolled_in_class, destinatário form_email = o próprio formando):
 * desligado lá, não sai nada; a inscrição acontece na mesma.
 */
class AcademyTraineeEnrolledEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'Trainer', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    private function makeClass(string $status = 'scheduled', ?string $start = null, ?int $trainerId = null): AcademyClass
    {
        return AcademyClass::create([
            'nome' => 'Turma Outubro B',
            'tipo' => 'consultor',
            'status' => $status,
            'formador_id' => $trainerId,
            'start_date' => $start ?? now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(40)->toDateString(),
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
            'status' => 'registered',
        ]);
    }

    /** Os envios on-demand deste tipo, por endereço de destino. */
    private function sentTo(): array
    {
        $to = [];
        Notification::assertSentOnDemand(
            TraineeEnrolledInClassNotification::class,
            function ($notification, $channels, AnonymousNotifiable $notifiable) use (&$to) {
                $to[] = $notifiable->routes['mail'] ?? null;

                return true;
            }
        );

        return $to;
    }

    private function setEnabled(bool $enabled): void
    {
        EmailNotificationType::where('key', 'trainee_enrolled_in_class')->firstOrFail()
            ->setting->update(['is_enabled' => $enabled]);
    }

    public function test_director_enrolment_emails_the_trainee_own_address(): void
    {
        Notification::fake();
        $class = $this->makeClass();
        $ana = $this->makeTrainee('ana.formanda@invalid.example');
        $bruno = $this->makeTrainee('bruno.formando@invalid.example');

        $this->actingAs($this->director)
            ->post(route('academy.classes.enroll', $class->id), ['trainee_ids' => [$ana->id, $bruno->id]])
            ->assertRedirect();

        $to = $this->sentTo();
        sort($to);
        $this->assertSame(['ana.formanda@invalid.example', 'bruno.formando@invalid.example'], $to);
    }

    public function test_trainer_enrolment_in_own_class_emails_the_trainee_too(): void
    {
        Notification::fake();
        $trainerUser = User::factory()->create();
        $trainerUser->assignRole('Trainer');
        $trainer = AcademyTrainer::firstOrCreate(['user_id' => $trainerUser->id]); // assignRole('Trainer') já cria o registo (LF-100413)
        $class = $this->makeClass('scheduled', null, $trainer->id);
        $ana = $this->makeTrainee('ana.formanda@invalid.example');

        $this->actingAs($trainerUser)
            ->post(route('academy.trainer.classes.enroll', $class->id), ['trainee_ids' => [$ana->id]])
            ->assertRedirect();

        $this->assertSame(['ana.formanda@invalid.example'], $this->sentTo());
    }

    public function test_switched_off_in_email_settings_nothing_is_sent_but_the_trainee_is_enrolled(): void
    {
        Notification::fake();
        $this->setEnabled(false);
        $class = $this->makeClass();
        $ana = $this->makeTrainee('ana.formanda@invalid.example');

        $this->actingAs($this->director)
            ->post(route('academy.classes.enroll', $class->id), ['trainee_ids' => [$ana->id]])
            ->assertRedirect();

        // Âncora: a inscrição aconteceu — só o email é que foi desligado.
        $this->assertTrue(AcademyClassEnrollment::where('class_id', $class->id)->where('trainee_id', $ana->id)->exists());
        Notification::assertSentOnDemandTimes(TraineeEnrolledInClassNotification::class, 0);
    }

    public function test_an_already_enrolled_trainee_is_not_emailed_again(): void
    {
        Notification::fake();
        $class = $this->makeClass();
        $ana = $this->makeTrainee('ana.formanda@invalid.example');
        $bruno = $this->makeTrainee('bruno.formando@invalid.example');

        $this->actingAs($this->director)
            ->post(route('academy.classes.enroll', $class->id), ['trainee_ids' => [$ana->id]]);
        // Segunda submissão com a Ana outra vez e o Bruno novo.
        $this->actingAs($this->director)
            ->post(route('academy.classes.enroll', $class->id), ['trainee_ids' => [$ana->id, $bruno->id]]);

        $to = $this->sentTo();
        sort($to);
        $this->assertSame(['ana.formanda@invalid.example', 'bruno.formando@invalid.example'], $to);
    }

    public function test_enrolling_into_a_cancelled_or_completed_class_sends_nothing(): void
    {
        Notification::fake();
        $open = $this->makeClass('in_progress', now()->subDays(2)->toDateString());
        $cancelled = $this->makeClass('cancelled');
        $completed = $this->makeClass('completed', now()->subDays(60)->toDateString());
        $ana = $this->makeTrainee('ana.formanda@invalid.example');
        $bruno = $this->makeTrainee('bruno.formando@invalid.example');
        $carla = $this->makeTrainee('carla.formanda@invalid.example');

        $this->actingAs($this->director)->post(route('academy.classes.enroll', $open->id), ['trainee_ids' => [$ana->id]]);
        $this->actingAs($this->director)->post(route('academy.classes.enroll', $cancelled->id), ['trainee_ids' => [$bruno->id]]);
        $this->actingAs($this->director)->post(route('academy.classes.enroll', $completed->id), ['trainee_ids' => [$carla->id]]);

        // Âncora: a turma a decorrer avisa; as outras duas inscrevem sem avisar.
        $this->assertSame(['ana.formanda@invalid.example'], $this->sentTo());
        $this->assertSame(3, AcademyClassEnrollment::count());
    }

    public function test_email_says_starts_on_for_a_future_class_and_started_on_for_a_running_one(): void
    {
        Notification::fake();
        $future = $this->makeClass('scheduled', '2099-03-02');
        $running = $this->makeClass('in_progress', now()->subDays(3)->toDateString());
        // Fronteira: começa HOJE (dia de Lisboa) → já «começou».
        $today = $this->makeClass('scheduled', now('Europe/Lisbon')->toDateString());
        $ana = $this->makeTrainee('ana.formanda@invalid.example');
        $bruno = $this->makeTrainee('bruno.formando@invalid.example');
        $carla = $this->makeTrainee('carla.formanda@invalid.example');

        $this->actingAs($this->director)->post(route('academy.classes.enroll', $future->id), ['trainee_ids' => [$ana->id]]);
        $this->actingAs($this->director)->post(route('academy.classes.enroll', $running->id), ['trainee_ids' => [$bruno->id]]);
        $this->actingAs($this->director)->post(route('academy.classes.enroll', $today->id), ['trainee_ids' => [$carla->id]]);

        $bodies = [];
        Notification::assertSentOnDemand(
            TraineeEnrolledInClassNotification::class,
            function ($notification, $channels, AnonymousNotifiable $notifiable) use (&$bodies) {
                $bodies[$notifiable->routes['mail']] = (string) $notification->toMail($notifiable)->render();

                return true;
            }
        );

        $this->assertStringContainsString('vai começar em <strong>02/03/2099</strong>', $bodies['ana.formanda@invalid.example']);
        $this->assertStringContainsString('começou em <strong>'.now()->subDays(3)->format('d/m/Y').'</strong>', $bodies['bruno.formando@invalid.example']);
        $this->assertStringNotContainsString('vai começar', $bodies['bruno.formando@invalid.example']);
        $this->assertStringContainsString('começou em <strong>'.now('Europe/Lisbon')->format('d/m/Y').'</strong>', $bodies['carla.formanda@invalid.example']);
    }
}
