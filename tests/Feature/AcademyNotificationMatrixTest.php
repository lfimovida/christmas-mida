<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizAttemptAnswer;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
use App\Models\User;
use App\Notifications\TestSubmittedNotification;
use App\Notifications\TraineeReprovedNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1147 — matriz de notificações da Academia, provada em testes: quem
 * recebe o quê, uma só vez, e o que o sininho conta.
 */
class AcademyNotificationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private User $da;
    private User $fd;
    private AcademyTrainee $trainee;
    private AcademyQuiz $quiz;
    private AcademyQuizQuestion $question;
    private AcademyQuizQuestionOption $right;
    private AcademyQuizQuestionOption $wrong;
    private AcademyClassEnrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'FinancialDirector', 'Trainee', 'Trainer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->seed(EmailNotificationTypesSeeder::class);
        // A migração 2026_02_24 (que não corre nos testes) dá o trainee_reproved
        // à Diretora Financeira; o seeder não o cria, por isso replica-se aqui.
        $this->ensureReprovedType();

        $this->da = User::factory()->create();
        $this->da->assignRole('AcademyDirector');
        $this->fd = User::factory()->create();
        $this->fd->assignRole('FinancialDirector');

        $module = AcademyModule::create(['nome' => 'M1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $class = AcademyClass::create(['nome' => 'Turma', 'tipo' => 'consultor', 'status' => 'scheduled']);

        $user = User::factory()->create();
        $user->assignRole('Trainee');
        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name,
            'email' => $user->email,
            'contacto' => '910000000',
            'status' => 'registered',
        ]);
        $this->trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'class_id' => $class->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);
        $this->enrollment = AcademyClassEnrollment::create([
            'class_id' => $class->id,
            'trainee_id' => $this->trainee->id,
            'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled',
            'attendance_count' => 0,
            'absences_count' => 0,
        ]);

        $this->quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);
        $this->question = AcademyQuizQuestion::create([
            'quiz_id' => $this->quiz->id,
            'pergunta' => '1+1?',
            'tipo' => 'multiple_choice',
            'ordem' => 0,
            'pontuacao' => 10,
        ]);
        $this->right = AcademyQuizQuestionOption::create(['question_id' => $this->question->id, 'opcao' => '2', 'is_correct' => true, 'ordem' => 0]);
        $this->wrong = AcademyQuizQuestionOption::create(['question_id' => $this->question->id, 'opcao' => '3', 'is_correct' => false, 'ordem' => 1]);
    }

    private function ensureReprovedType(): void
    {
        $type = \App\Models\EmailNotificationType::firstOrCreate(
            ['key' => 'trainee_reproved'],
            ['name' => 'Formando Reprovado', 'description' => 'x', 'category' => 'academy', 'is_active' => true]
        );
        \App\Models\EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => ['FinancialDirector'], 'recipient_emails' => []]
        );
    }

    private function newAttempt(): AcademyQuizAttempt
    {
        return AcademyQuizAttempt::create([
            'quiz_id' => $this->quiz->id,
            'trainee_id' => $this->trainee->id,
            'enrollment_id' => $this->enrollment->id,
            'started_at' => now(),
            'status' => 'in_progress',
        ]);
    }

    private function submit(AcademyQuizAttempt $attempt, AcademyQuizQuestionOption $option)
    {
        return $this->actingAs($this->trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), [
                'answers' => [['question_id' => $this->question->id, 'selected_option_id' => $option->id]],
            ]);
    }

    public function test_failed_submission_notifies_da_once_and_financial_director_once(): void
    {
        Notification::fake();
        $attempt = $this->newAttempt();

        $this->submit($attempt, $this->wrong);
        // Reenvio do mesmo POST (duplo clique / refresh): a tentativa já não está
        // em curso, por isso não pode voltar a notificar ninguém.
        $this->submit($attempt, $this->wrong);

        Notification::assertSentToTimes($this->da, TestSubmittedNotification::class, 1);
        Notification::assertSentToTimes($this->fd, TraineeReprovedNotification::class, 1);
        // O DA recebe «submeteu», não «reprovou»; a DF recebe «reprovou», não «submeteu».
        Notification::assertNotSentTo($this->da, TraineeReprovedNotification::class);
        Notification::assertNotSentTo($this->fd, TestSubmittedNotification::class);
        // O formando nunca recebe o aviso interno.
        Notification::assertNotSentTo($this->trainee->user, TestSubmittedNotification::class);
        Notification::assertNotSentTo($this->trainee->user, TraineeReprovedNotification::class);
    }

    public function test_passed_submission_notifies_da_but_not_financial_director(): void
    {
        Notification::fake();
        $this->submit($this->newAttempt(), $this->right);

        Notification::assertSentToTimes($this->da, TestSubmittedNotification::class, 1);
        Notification::assertNotSentTo($this->fd, TraineeReprovedNotification::class);
    }

    public function test_regrading_a_reproved_attempt_does_not_notify_again(): void
    {
        $attempt = $this->newAttempt();
        $attempt->update(['status' => 'completed', 'completed_at' => now(), 'score' => 0]);
        $answer = AcademyQuizAttemptAnswer::create([
            'attempt_id' => $attempt->id,
            'question_id' => $this->question->id,
            'selected_option_id' => $this->wrong->id,
            'is_correct' => false,
            'pontuacao_obtida' => 0,
        ]);
        $payload = [
            'answers' => [['answer_id' => $answer->id, 'pontuacao_obtida' => 0]],
            'final_score' => 0,
        ];

        Notification::fake();
        $this->actingAs($this->da)->post(route('academy.quiz-attempts.grade', $attempt->id), $payload)->assertRedirect();
        // Segundo POST igual (duplo clique no «Guardar avaliação»).
        $this->actingAs($this->da)->post(route('academy.quiz-attempts.grade', $attempt->id), $payload)->assertRedirect();

        Notification::assertSentToTimes($this->fd, TraineeReprovedNotification::class, 1);
    }

    public function test_bell_count_equals_the_unread_rows_the_notifications_page_lists(): void
    {
        // Sem fake: as linhas `database` são reais.
        $this->submit($this->newAttempt(), $this->right);
        $this->submit($this->newAttempt(), $this->wrong);

        $this->assertSame(2, $this->da->unreadNotifications()->count());

        $shared = $this->actingAs($this->da)->get(route('notifications.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(2, $shared['unreadNotificationsCount']);
        $this->assertSame(2, $shared['notifications']['total']);
        $listedUnread = collect($shared['notifications']['data'])->whereNull('read_at')->count();
        $this->assertSame($shared['unreadNotificationsCount'], $listedUnread);

        // Só a DF vê a reprovação; o formando não tem sininho desta submissão.
        $this->assertSame(1, $this->fd->unreadNotifications()->count());
        $this->assertSame(0, $this->trainee->user->unreadNotifications()->count());
    }

    public function test_marking_read_drops_the_bell_count(): void
    {
        $this->submit($this->newAttempt(), $this->right);
        $id = $this->da->unreadNotifications()->first()->id;

        $this->actingAs($this->da)->post(route('notifications.mark-read', $id))->assertRedirect();

        $this->assertSame(0, $this->da->fresh()->unreadNotifications()->count());
    }

    private function gradePayload(AcademyQuizAttemptAnswer $answer, float $score): array
    {
        return [
            'answers' => [['answer_id' => $answer->id, 'pontuacao_obtida' => $score]],
            'final_score' => $score,
        ];
    }

    public function test_correction_from_passed_to_failed_alerts_once(): void
    {
        $attempt = $this->newAttempt();
        $attempt->update(['status' => 'graded', 'completed_at' => now(), 'score' => 10]);
        $answer = AcademyQuizAttemptAnswer::create([
            'attempt_id' => $attempt->id,
            'question_id' => $this->question->id,
            'selected_option_id' => $this->right->id,
            'is_correct' => true,
            'pontuacao_obtida' => 10,
        ]);

        Notification::fake();
        // Já estava «graded» e aprovado: corrigir para reprovado TEM de avisar,
        // e repetir a mesma gravação não volta a avisar.
        $this->actingAs($this->da)->post(route('academy.quiz-attempts.grade', $attempt->id), $this->gradePayload($answer, 0))->assertRedirect();
        $this->actingAs($this->da)->post(route('academy.quiz-attempts.grade', $attempt->id), $this->gradePayload($answer, 0))->assertRedirect();

        Notification::assertSentToTimes($this->fd, TraineeReprovedNotification::class, 1);
    }

    public function test_second_grade_after_first_committed_sees_the_new_state(): void
    {
        // PHPUnit não corre dois pedidos em paralelo: prova-se a metade que
        // depende do bloqueio — a segunda gravação lê o estado já confirmado
        // pela primeira (lockForUpdate serializa-as em produção).
        $attempt = $this->newAttempt();
        $attempt->update(['status' => 'completed', 'completed_at' => now()]);
        $answer = AcademyQuizAttemptAnswer::create([
            'attempt_id' => $attempt->id,
            'question_id' => $this->question->id,
            'selected_option_id' => $this->wrong->id,
            'is_correct' => false,
            'pontuacao_obtida' => 0,
        ]);

        Notification::fake();
        $this->actingAs($this->da)->post(route('academy.quiz-attempts.grade', $attempt->id), $this->gradePayload($answer, 0));
        $this->assertSame('graded', $attempt->fresh()->status);
        $this->actingAs($this->da)->post(route('academy.quiz-attempts.grade', $attempt->id), $this->gradePayload($answer, 0));

        Notification::assertSentToTimes($this->fd, TraineeReprovedNotification::class, 1);
    }
}
