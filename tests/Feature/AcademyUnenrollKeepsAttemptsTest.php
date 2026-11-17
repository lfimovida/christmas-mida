<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100440 — remover um formando de uma turma já não apaga as tentativas de
 * teste (nem respostas e notas): a inscrição passa a «dropped» (desistiu) e
 * deixa de contar como estando na turma.
 */
class AcademyUnenrollKeepsAttemptsTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        foreach (['AcademyDirector', 'Trainer', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    private function makeClass(?int $trainerId = null): AcademyClass
    {
        return AcademyClass::create([
            'nome' => 'Turma Novembro',
            'tipo' => 'consultor',
            'status' => 'scheduled',
            'formador_id' => $trainerId,
            'start_date' => now()->addDays(10)->toDateString(),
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

    private function enrol(AcademyClass $class, AcademyTrainee $trainee): AcademyClassEnrollment
    {
        return AcademyClassEnrollment::create([
            'class_id' => $class->id,
            'trainee_id' => $trainee->id,
            'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled',
        ]);
    }

    private function attemptFor(AcademyClassEnrollment $enrollment): AcademyQuizAttempt
    {
        $quiz = AcademyQuiz::create(['titulo' => 'Teste do módulo', 'pontuacao_maxima' => 20, 'is_active' => true]);

        return AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $enrollment->trainee_id,
            'enrollment_id' => $enrollment->id,
            'started_at' => now(),
            'completed_at' => now(),
            'score' => 17.5,
            'status' => 'graded',
        ]);
    }

    private function trainerWithClass(): array
    {
        $trainerUser = User::factory()->create();
        $trainerUser->assignRole('Trainer');
        $trainer = AcademyTrainer::firstOrCreate(['user_id' => $trainerUser->id]);

        return [$trainerUser, $this->makeClass($trainer->id)];
    }

    public function test_director_unenroll_keeps_the_enrolment_as_dropped_and_the_attempts(): void
    {
        $class = $this->makeClass();
        $ana = $this->makeTrainee('ana@invalid.example');
        $enrollment = $this->enrol($class, $ana);
        $attempt = $this->attemptFor($enrollment);

        $this->actingAs($this->director)
            ->delete(route('academy.classes.unenroll', [$class->id, $enrollment->id]))
            ->assertRedirect();

        $this->assertSame('dropped', $enrollment->fresh()->status);
        $kept = AcademyQuizAttempt::find($attempt->id);
        $this->assertNotNull($kept, 'a tentativa não pode desaparecer com a desinscrição');
        $this->assertSame($enrollment->id, $kept->enrollment_id);
        $this->assertEquals(17.5, (float) $kept->score);
        $this->assertSame('registered', $ana->fresh()->status);
    }

    public function test_trainer_unenroll_behaves_the_same(): void
    {
        [$trainerUser, $class] = $this->trainerWithClass();
        $bruno = $this->makeTrainee('bruno@invalid.example');
        $enrollment = $this->enrol($class, $bruno);
        $attempt = $this->attemptFor($enrollment);

        $this->actingAs($trainerUser)
            ->delete(route('academy.trainer.classes.unenroll', [$class->id, $enrollment->id]))
            ->assertRedirect();

        $this->assertSame('dropped', $enrollment->fresh()->status);
        $this->assertSame($enrollment->id, AcademyQuizAttempt::find($attempt->id)?->enrollment_id);
    }

    public function test_dropped_trainee_is_off_the_roster_and_the_counts(): void
    {
        $class = $this->makeClass();
        $ana = $this->makeTrainee('ana@invalid.example');
        $bruno = $this->makeTrainee('bruno@invalid.example');
        $anaEnrollment = $this->enrol($class, $ana);
        $this->enrol($class, $bruno);

        $this->actingAs($this->director)
            ->delete(route('academy.classes.unenroll', [$class->id, $anaEnrollment->id]));

        // Lista da turma: só o Bruno; a Ana volta a estar disponível para inscrever.
        $this->actingAs($this->director)
            ->get(route('academy.classes.show', $class->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Classes/Show')
                ->has('class.enrollments', 1)
                ->where('class.enrollments.0.trainee_id', $bruno->id)
                ->where('availableTrainees', fn ($list) => collect($list)->pluck('id')->contains($ana->id)));

        // Contagem no painel.
        $this->actingAs($this->director)
            ->get(route('academy.dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('activeFormations.0.enrollments_count', 1));

        // Helpers usados pelos leitores (agenda do formando, Mida, avisos).
        $this->assertSame([], $ana->activeEnrollments()->pluck('class_id')->all());
        $this->assertSame([$class->id], $bruno->activeEnrollments()->pluck('class_id')->all());
        $this->assertSame(1, $class->activeEnrollments()->count());
        // O histórico mantém-se.
        $this->assertSame(2, $class->enrollments()->count());
    }

    public function test_trainer_lists_do_not_include_a_dropped_trainee(): void
    {
        [$trainerUser, $class] = $this->trainerWithClass();
        $ana = $this->makeTrainee('ana@invalid.example');
        $enrollment = $this->enrol($class, $ana);

        $this->actingAs($trainerUser)
            ->get(route('academy.trainer.trainees.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('trainees', 1));

        $this->actingAs($trainerUser)
            ->delete(route('academy.trainer.classes.unenroll', [$class->id, $enrollment->id]));

        $this->actingAs($trainerUser)
            ->get(route('academy.trainer.trainees.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('trainees', 0));
    }

    public function test_reenrolling_a_dropped_trainee_reuses_the_row_and_keeps_the_attempts(): void
    {
        $class = $this->makeClass();
        $ana = $this->makeTrainee('ana@invalid.example');
        $enrollment = $this->enrol($class, $ana);
        $attempt = $this->attemptFor($enrollment);

        $this->actingAs($this->director)
            ->delete(route('academy.classes.unenroll', [$class->id, $enrollment->id]));

        $this->actingAs($this->director)
            ->post(route('academy.classes.enroll', $class->id), ['trainee_ids' => [$ana->id]])
            ->assertRedirect();

        $this->assertSame(1, AcademyClassEnrollment::where('class_id', $class->id)->where('trainee_id', $ana->id)->count());
        $this->assertSame('enrolled', $enrollment->fresh()->status);
        $this->assertSame($enrollment->id, AcademyQuizAttempt::find($attempt->id)?->enrollment_id);
        $this->assertSame($class->id, $ana->fresh()->class_id);
        $this->assertSame('in_training', $ana->fresh()->status);
        $this->assertSame(1, $class->activeEnrollments()->count());
    }

    public function test_trainer_can_reenroll_a_dropped_trainee_too(): void
    {
        [$trainerUser, $class] = $this->trainerWithClass();
        $ana = $this->makeTrainee('ana@invalid.example');
        $enrollment = $this->enrol($class, $ana);

        $this->actingAs($trainerUser)
            ->delete(route('academy.trainer.classes.unenroll', [$class->id, $enrollment->id]));
        $this->assertSame('dropped', $enrollment->fresh()->status);

        $this->actingAs($trainerUser)
            ->post(route('academy.trainer.classes.enroll', $class->id), ['trainee_ids' => [$ana->id]])
            ->assertRedirect();

        $this->assertSame('enrolled', $enrollment->fresh()->status);
        $this->assertSame(1, AcademyClassEnrollment::where('trainee_id', $ana->id)->count());
    }

    /**
     * A rede de segurança da base de dados: mesmo um delete direto da inscrição
     * (ex.: a limpeza de um avanço automático) já não leva as tentativas atrás.
     * Só faz sentido onde a FK existe (testes, instalações novas); em prod não há FK.
     */
    public function test_deleting_an_enrolment_directly_no_longer_cascades_to_attempts(): void
    {
        $class = $this->makeClass();
        $ana = $this->makeTrainee('ana@invalid.example');
        $enrollment = $this->enrol($class, $ana);
        $attempt = $this->attemptFor($enrollment);

        $enrollment->delete();

        $kept = AcademyQuizAttempt::find($attempt->id);
        $this->assertNotNull($kept);
        $this->assertNull($kept->enrollment_id);
    }
}
