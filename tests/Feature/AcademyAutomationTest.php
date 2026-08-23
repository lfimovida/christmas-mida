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
use App\Models\AcademySchedule;
use App\Models\AcademyScheduleAttendance;
use App\Models\AcademyScheduleSession;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Models\User;
use App\Notifications\AcademyAbsenceAdvancedNotification;
use App\Notifications\AcademyDayDocumentIssuedNotification;
use App\Notifications\TestSubmittedNotification;
use App\Services\Academy\AcademyTestAutomationService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package DD — academia automation.
 *  - LF-258: auto-send the test when a training session ends + issue that day's document on completion.
 *  - LF-261: a justified-absent trainee is automatically moved to the next training.
 *  - LF-306: the DA (Diretor de Academia) is notified when a trainee submits the test.
 */
class AcademyAutomationTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'Trainee', 'Trainer'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // The email gate self-heals from this seeder; the new keys must be present.
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    private function makeModule(): AcademyModule
    {
        return AcademyModule::create([
            'nome' => 'Módulo 1',
            'tipo' => 'consultor',
            'ordem' => 0,
            'is_active' => true,
        ]);
    }

    private function makeClass(string $name): AcademyClass
    {
        return AcademyClass::create([
            'nome' => $name,
            'tipo' => 'consultor',
            'status' => 'scheduled',
        ]);
    }

    private function makeTrainee(AcademyClass $class): AcademyTrainee
    {
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name,
            'email' => $user->email,
            'contacto' => '910000000',
            'status' => 'registered',
        ]);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'class_id' => $class->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);
    }

    private function enroll(AcademyClass $class, AcademyTrainee $trainee): AcademyClassEnrollment
    {
        return AcademyClassEnrollment::create([
            'class_id' => $class->id,
            'trainee_id' => $trainee->id,
            'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled',
            'attendance_count' => 0,
            'absences_count' => 0,
        ]);
    }

    /** LF-258 (part 1) — the test is auto-assigned once the training session has ended. */
    public function test_auto_send_assigns_module_quiz_when_training_session_ended(): void
    {
        Notification::fake();

        $module = $this->makeModule();
        $class = $this->makeClass('Turma A');
        $trainee = $this->makeTrainee($class);
        $this->enroll($class, $trainee);

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste do Módulo 1',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);

        // An 'aula' whose training already ended, not yet completed.
        AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class->id,
            'module_id' => $module->id,
            'title' => 'Aula 1',
            'start_time' => now()->subHours(3),
            'end_time' => now()->subHour(),
            'status' => 'scheduled',
        ]);

        $this->artisan('academy:auto-send-tests')->assertSuccessful();

        $this->assertDatabaseHas('academy_quiz_assignments', [
            'quiz_id' => $quiz->id,
            'class_id' => $class->id,
        ]);
        $this->assertDatabaseHas('academy_schedules', [
            'class_id' => $class->id,
            'status' => 'completed',
        ]);

        // Idempotent: a second run must not create a duplicate assignment.
        $this->artisan('academy:auto-send-tests')->assertSuccessful();
        $this->assertSame(1, AcademyQuizAssignment::where('quiz_id', $quiz->id)->count());
    }

    /** LF-258 (part 1) — a training that has not ended yet is left untouched. */
    public function test_auto_send_ignores_future_training(): void
    {
        $module = $this->makeModule();
        $class = $this->makeClass('Turma Futura');
        $trainee = $this->makeTrainee($class);
        $this->enroll($class, $trainee);

        AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);

        AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class->id,
            'module_id' => $module->id,
            'title' => 'Aula Futura',
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(2),
            'status' => 'scheduled',
        ]);

        $this->artisan('academy:auto-send-tests')->assertSuccessful();

        $this->assertSame(0, AcademyQuizAssignment::count());
        $this->assertDatabaseHas('academy_schedules', [
            'class_id' => $class->id,
            'status' => 'scheduled',
        ]);
    }

    /** LF-258 (part 2) + LF-306 — submitting the test notifies the DA and issues the day's document. */
    public function test_submitting_test_notifies_da_and_issues_day_document(): void
    {
        Notification::fake();

        $module = $this->makeModule();
        $class = $this->makeClass('Turma A');
        $trainee = $this->makeTrainee($class);
        $enrollment = $this->enroll($class, $trainee);

        $document = Document::create([
            'name' => 'Manual do Dia 1.pdf',
            'academy_specific' => true,
        ]);

        // The day's training carries the document to be issued.
        AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class->id,
            'module_id' => $module->id,
            'document_id' => $document->id,
            'title' => 'Aula 1',
            'start_time' => now()->subHours(3),
            'end_time' => now()->subHour(),
            'status' => 'completed',
        ]);

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste do Módulo 1',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);
        $question = AcademyQuizQuestion::create([
            'quiz_id' => $quiz->id,
            'pergunta' => '1+1?',
            'tipo' => 'multiple_choice',
            'ordem' => 0,
            'pontuacao' => 10,
        ]);
        $option = AcademyQuizQuestionOption::create([
            'question_id' => $question->id,
            'opcao' => '2',
            'is_correct' => true,
            'ordem' => 0,
        ]);

        $attempt = AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $trainee->id,
            'enrollment_id' => $enrollment->id,
            'started_at' => now(),
            'status' => 'in_progress',
        ]);

        $response = $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), [
                'answers' => [
                    ['question_id' => $question->id, 'selected_option_id' => $option->id],
                ],
            ]);

        $response->assertRedirect(route('academy.trainee.quiz-attempts.show', $attempt->id));

        $this->assertDatabaseHas('academy_quiz_attempts', [
            'id' => $attempt->id,
            'status' => 'completed',
        ]);

        // LF-306: the DA is notified.
        Notification::assertSentTo($this->director, TestSubmittedNotification::class);

        // LF-258: the day's document is issued to the trainee (dynamic-email recipient).
        Notification::assertSentOnDemand(AcademyDayDocumentIssuedNotification::class);
    }

    /** LF-258 (part 2) — no document is issued when the day's training has none attached. */
    public function test_no_document_issued_when_schedule_has_none(): void
    {
        $module = $this->makeModule();
        $class = $this->makeClass('Turma A');
        $trainee = $this->makeTrainee($class);
        $enrollment = $this->enroll($class, $trainee);

        AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class->id,
            'module_id' => $module->id,
            'document_id' => null,
            'title' => 'Aula 1',
            'start_time' => now()->subHours(3),
            'end_time' => now()->subHour(),
            'status' => 'completed',
        ]);

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);
        $attempt = AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $trainee->id,
            'enrollment_id' => $enrollment->id,
            'started_at' => now(),
            'status' => 'completed',
        ]);

        $issued = app(AcademyTestAutomationService::class)->issueDayDocument($attempt);

        $this->assertNull($issued);
    }

    /** LF-261 — a justified absence auto-moves the trainee into the next training (different turma). */
    public function test_justified_absence_moves_trainee_to_next_training(): void
    {
        Notification::fake();

        $module = $this->makeModule();
        $class1 = $this->makeClass('Turma A');
        $class2 = $this->makeClass('Turma B');
        $trainee = $this->makeTrainee($class1);
        $this->enroll($class1, $trainee);

        // Missed training (Turma A).
        $missed = AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class1->id,
            'module_id' => $module->id,
            'title' => 'Aula A',
            'start_time' => now()->subDay(),
            'end_time' => now()->subDay()->addHours(2),
            'status' => 'scheduled',
        ]);
        $session = AcademyScheduleSession::create([
            'schedule_id' => $missed->id,
            'start_time' => now()->subDay(),
            'end_time' => now()->subDay()->addHours(2),
            'ordem' => 0,
        ]);

        // Next training for the same module in a different turma.
        $next = AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class2->id,
            'module_id' => $module->id,
            'title' => 'Aula B',
            'start_time' => now()->addWeek(),
            'end_time' => now()->addWeek()->addHours(2),
            'status' => 'scheduled',
        ]);

        $response = $this->actingAs($this->director)
            ->post(route('academy.schedule.attendance', $missed->id), [
                'session_id' => $session->id,
                'attendances' => [
                    [
                        'trainee_id' => $trainee->id,
                        'status' => 'absent',
                        'justified' => true,
                        'justification' => 'Atestado médico',
                    ],
                ],
            ]);

        $response->assertRedirect();

        // Enrolled in the next turma.
        $this->assertDatabaseHas('academy_class_enrollments', [
            'class_id' => $class2->id,
            'trainee_id' => $trainee->id,
            'status' => 'enrolled',
        ]);

        // Attendance marked as processed.
        $attendance = AcademyScheduleAttendance::where('trainee_id', $trainee->id)
            ->where('session_id', $session->id)
            ->first();
        $this->assertNotNull($attendance);
        $this->assertTrue((bool) $attendance->justified);
        $this->assertNotNull($attendance->advanced_at);
        $this->assertSame($next->id, $attendance->advanced_to_schedule_id);

        Notification::assertSentOnDemand(AcademyAbsenceAdvancedNotification::class);

        // Idempotent: re-recording the same justified absence must not re-enroll.
        $this->actingAs($this->director)
            ->post(route('academy.schedule.attendance', $missed->id), [
                'session_id' => $session->id,
                'attendances' => [
                    ['trainee_id' => $trainee->id, 'status' => 'absent', 'justified' => true],
                ],
            ]);

        $this->assertSame(
            1,
            AcademyClassEnrollment::where('class_id', $class2->id)->where('trainee_id', $trainee->id)->count()
        );
    }

    /** LF-261 — an UNjustified absence must not move the trainee anywhere. */
    public function test_unjustified_absence_does_not_move_trainee(): void
    {
        Notification::fake();

        $module = $this->makeModule();
        $class1 = $this->makeClass('Turma A');
        $class2 = $this->makeClass('Turma B');
        $trainee = $this->makeTrainee($class1);
        $this->enroll($class1, $trainee);

        $missed = AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class1->id,
            'module_id' => $module->id,
            'title' => 'Aula A',
            'start_time' => now()->subDay(),
            'end_time' => now()->subDay()->addHours(2),
            'status' => 'scheduled',
        ]);
        $session = AcademyScheduleSession::create([
            'schedule_id' => $missed->id,
            'start_time' => now()->subDay(),
            'end_time' => now()->subDay()->addHours(2),
            'ordem' => 0,
        ]);
        AcademySchedule::create([
            'schedule_type' => 'aula',
            'class_id' => $class2->id,
            'module_id' => $module->id,
            'title' => 'Aula B',
            'start_time' => now()->addWeek(),
            'end_time' => now()->addWeek()->addHours(2),
            'status' => 'scheduled',
        ]);

        $this->actingAs($this->director)
            ->post(route('academy.schedule.attendance', $missed->id), [
                'session_id' => $session->id,
                'attendances' => [
                    ['trainee_id' => $trainee->id, 'status' => 'absent', 'justified' => false],
                ],
            ]);

        $this->assertDatabaseMissing('academy_class_enrollments', [
            'class_id' => $class2->id,
            'trainee_id' => $trainee->id,
        ]);
        Notification::assertNothingSent();
    }
}
