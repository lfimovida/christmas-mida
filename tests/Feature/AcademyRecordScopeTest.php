<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizDraft;
use App\Models\AcademyQuizDraftQuestion;
use App\Models\AcademyQuizDraftQuestionOption;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademySchedule;
use App\Models\AcademyScheduleAttendance;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100495 PR-2 — âmbito dos registos da Academia (auditoria run 2: #12 #13
 * #39 #41 #42; decisão Q9 a do André, 05/11, mudada a 07/11: o formador vê
 * a chave dos testes do diretor da academia).
 *
 * As rotas da Academia só dizem «é formador» ou «é formando». Estes testes
 * fixam o que o controlador decide por cima disso: o formador mexe nas sessões,
 * testes e rascunhos dele; o formando só vê os documentos para todos ou para
 * ele. Cada recusa tem ao lado o caso do dono ou do diretor a passar, para que
 * uma recusa geral não ponha o teste verde.
 */
class AcademyRecordScopeTest extends TestCase
{
    use RefreshDatabase;

    private const RIGHT = 'Opção certa LF-100495';

    private AcademyTrainer $trainerA;

    private AcademyTrainer $trainerB;

    private AcademyClass $classA;

    private AcademyClass $classB;

    private AcademyModule $module;

    private AcademyTrainee $traineeB;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        Storage::fake('private');
        Storage::fake('public');

        foreach (['AcademyDirector', 'CEO', 'SuperAdmin', 'Trainer', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->trainerA = $this->trainerRecord();
        $this->trainerB = $this->trainerRecord();
        $this->classA = $this->makeClass($this->trainerA->id);
        $this->classB = $this->makeClass($this->trainerB->id);
        $this->module = AcademyModule::create(['nome' => 'Módulo LF-100495', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $this->traineeB = $this->trainee('Bruna Formanda');
        $this->enroll($this->classB, $this->traineeB);
        $this->director = $this->userWithRole('AcademyDirector');
    }

    // ------------------------------------------------ #12 documentos atribuídos

    public function test_a_document_ticked_for_one_trainee_is_hidden_from_the_others(): void
    {
        $owner = $this->trainee('Ana Escolhida');
        $other = $this->trainee('Rui Outro');
        $diploma = $this->libraryDocument(null, 'Diploma da Ana');
        $diploma->assignedUsers()->sync([$owner->user_id]);
        $forAll = $this->libraryDocument(null, 'Regulamento para todos');

        $listed = $this->ids($this->actingAs($other->user)->get(route('academy.trainee.documents'))->assertOk(), 'documents');
        $this->assertNotContains($diploma->id, $listed);
        $this->assertContains($forAll->id, $listed);

        $this->get(route('academy.trainee.documents.view', $diploma->id))->assertForbidden();
        $this->get(route('academy.trainee.documents.download', $diploma->id))->assertForbidden();
        $this->get(route('academy.trainee.documents.download', $forAll->id))->assertOk();

        // O dono continua a ver e a abrir o seu.
        $this->assertContains($diploma->id, $this->ids($this->actingAs($owner->user)->get(route('academy.trainee.documents')), 'documents'));
        $this->get(route('academy.trainee.documents.view', $diploma->id))->assertOk();
    }

    public function test_a_trainer_does_not_list_a_document_ticked_for_a_trainee_outside_their_classes(): void
    {
        $outsider = $this->trainee('Filipe Fora');
        $diploma = $this->libraryDocument(null, 'Diploma do Filipe');
        $diploma->assignedUsers()->sync([$outsider->user_id]);
        $forAll = $this->libraryDocument(null, 'Regulamento para todos');
        $lonely = $this->trainerRecord();

        $listed = $this->ids($this->actingAs($lonely->user)->get(route('academy.trainer.documents.index'))->assertOk(), 'documents');

        $this->assertNotContains($diploma->id, $listed);
        $this->assertContains($forAll->id, $listed);
    }

    // ------------------------------------------------ #39 esquema dos links

    public function test_an_academy_link_must_be_http_or_https(): void
    {
        // A regra `url` sozinha já recusa javascript:, mas aceita data:, file:…
        // (a lista de esquemas do Laravel); só http(s) vai para o href do formando.
        $this->actingAs($this->trainerA->user);
        foreach (['javascript://example.test/%0aalert(document.domain)', 'data://example.test/x', 'file://example.test/x'] as $url) {
            $this->post(route('academy.trainer.documents.store'), [
                'url' => $url,
                'name' => 'Link LF-100495',
                'category' => 'Diverso',
            ])->assertSessionHasErrors('url');
        }
        $this->assertDatabaseMissing('documents', ['name' => 'Link LF-100495']);

        $this->post(route('academy.trainer.documents.store'), [
            'url' => 'https://example.test/manual',
            'name' => 'Link LF-100495',
            'category' => 'Diverso',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('documents', ['name' => 'Link LF-100495', 'url' => 'https://example.test/manual']);
    }

    public function test_a_stored_non_web_link_is_never_redirected_to(): void
    {
        $trainee = $this->trainee('Ana Formanda');
        $legacy = Document::create([
            'name' => 'Link antigo', 'path' => null, 'url' => 'javascript:alert(1)',
            'academy_specific' => true, 'assigned_role' => 'Trainee', 'candidate_id' => null,
        ]);
        $web = Document::create([
            'name' => 'Link bom', 'path' => null, 'url' => 'https://example.test/x',
            'academy_specific' => true, 'assigned_role' => 'Trainee', 'candidate_id' => null,
        ]);

        $this->actingAs($trainee->user);
        $this->get(route('academy.trainee.documents.download', $legacy->id))->assertNotFound();
        $this->get(route('academy.trainee.documents.view', $legacy->id))->assertNotFound();
        $this->get(route('academy.trainee.documents.download', $web->id))->assertRedirect('https://example.test/x');
    }

    // ------------------------------------------------ #13 sessões de outra turma

    public function test_a_trainer_cannot_change_another_classs_schedule(): void
    {
        [$schedule, $session] = $this->scheduleFor($this->classB);
        $attendance = AcademyScheduleAttendance::create([
            'schedule_id' => $schedule->id, 'session_id' => $session->id,
            'trainee_id' => $this->traineeB->id, 'status' => 'present',
        ]);

        $this->actingAs($this->trainerA->user);
        $this->get(route('academy.trainer.schedule.show', $schedule->id))->assertForbidden();
        $this->patch(route('academy.trainer.schedule.update', $schedule->id), $this->schedulePayload($this->classB, 'Reescrita'))->assertForbidden();
        $this->patch(route('academy.trainer.schedule.update-status', $schedule->id), ['status' => 'cancelled'])->assertForbidden();
        $this->post(route('academy.trainer.schedule.complete', $schedule->id))->assertForbidden();
        $this->post(route('academy.trainer.schedule.attendance', $schedule->id), [
            'session_id' => $session->id,
            'attendances' => [['trainee_id' => $this->traineeB->id, 'status' => 'absent', 'justified' => true]],
        ])->assertForbidden();
        $this->delete(route('academy.trainer.schedule.destroy', $schedule->id))->assertForbidden();

        $schedule->refresh();
        $this->assertSame('Aula LF-100495', $schedule->title);
        $this->assertSame('scheduled', $schedule->status);
        $this->assertSame('present', $attendance->fresh()->status);
        $this->assertFalse((bool) $attendance->fresh()->justified);

        // O formador da turma continua a poder.
        $this->actingAs($this->trainerB->user);
        $this->get(route('academy.trainer.schedule.show', $schedule->id))->assertOk();
        $this->delete(route('academy.trainer.schedule.destroy', $schedule->id))->assertRedirect();
        $this->assertModelMissing($schedule);
    }

    public function test_a_trainer_cannot_schedule_a_class_that_is_not_theirs(): void
    {
        $this->actingAs($this->trainerA->user)
            ->post(route('academy.trainer.schedule.store'), $this->schedulePayload($this->classB, 'Intrusa'))
            ->assertSessionHasErrors('class_id');
        $this->assertDatabaseMissing('academy_schedules', ['title' => 'Intrusa']);

        $this->post(route('academy.trainer.schedule.store'), $this->schedulePayload($this->classA, 'Minha'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('academy_schedules', ['title' => 'Minha', 'class_id' => $this->classA->id]);
    }

    /**
     * LF-101009 — the day's document is Academy library material only. The
     * form lists only those; a crafted id of a client's process file (or of a
     * candidate's own file) is refused for the trainer and the director, on
     * store and on update.
     */
    public function test_the_days_document_must_be_academy_library_material(): void
    {
        $clientFile = Document::create(['name' => 'Recibo de vencimento do cliente.pdf', 'academy_specific' => false]);
        $candidateFile = Document::create(['name' => 'CC do candidato.pdf', 'academy_specific' => true, 'candidate_id' => $this->traineeB->candidate_id]);
        $manual = $this->libraryDocument(null, 'Manual do dia');
        [$schedule] = $this->scheduleFor($this->classA);

        foreach ([$clientFile, $candidateFile] as $bad) {
            $this->actingAs($this->trainerA->user)
                ->post(route('academy.trainer.schedule.store'), $this->schedulePayload($this->classA, 'Com ficheiro '.$bad->id) + ['document_id' => $bad->id])
                ->assertSessionHasErrors('document_id');
            $this->patch(route('academy.trainer.schedule.update', $schedule->id), $this->schedulePayload($this->classA, 'Editada') + ['document_id' => $bad->id])
                ->assertSessionHasErrors('document_id');
            $this->actingAs($this->director)
                ->post(route('academy.schedule.store'), $this->schedulePayload($this->classA, 'Diretor '.$bad->id) + ['document_id' => $bad->id])
                ->assertSessionHasErrors('document_id');
        }
        $this->assertSame(0, AcademySchedule::whereIn('document_id', [$clientFile->id, $candidateFile->id])->count());

        // Not vacuous: library material is accepted on both routes.
        $this->actingAs($this->trainerA->user)
            ->post(route('academy.trainer.schedule.store'), $this->schedulePayload($this->classA, 'Com manual') + ['document_id' => $manual->id])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('academy_schedules', ['title' => 'Com manual', 'document_id' => $manual->id]);
        $this->patch(route('academy.trainer.schedule.update', $schedule->id), $this->schedulePayload($this->classA, 'Editada') + ['document_id' => $manual->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($manual->id, (int) $schedule->fresh()->document_id);
    }

    public function test_a_global_class_schedule_stays_reachable_and_the_director_bypasses_the_scope(): void
    {
        $global = AcademyClass::create(['nome' => 'Turma global', 'tipo' => 'consultor', 'formador_id' => null, 'status' => 'scheduled']);
        [$globalSchedule] = $this->scheduleFor($global);
        [$scheduleB] = $this->scheduleFor($this->classB);

        $this->actingAs($this->trainerA->user)->get(route('academy.trainer.schedule.show', $globalSchedule->id))->assertOk();
        $this->actingAs($this->director)->get(route('academy.trainer.schedule.show', $scheduleB->id))->assertOk();
    }

    // ------------------------------------------------ #41 testes de outro formador

    public function test_a_trainer_cannot_assign_open_or_edit_another_trainers_quiz(): void
    {
        $quizB = $this->quiz($this->trainerB->id);

        $this->actingAs($this->trainerA->user);
        $this->post(route('academy.trainer.quizzes.assign', $quizB->id), ['class_id' => $this->classB->id])->assertForbidden();
        $this->post(route('academy.trainer.quizzes.assign', $quizB->id), ['trainee_ids' => [$this->traineeB->id]])->assertForbidden();
        $this->assertSame(0, AcademyQuizAssignment::count());

        $this->get(route('academy.trainer.quizzes.show', $quizB->id))->assertForbidden();
        $this->get(route('academy.trainer.quizzes.assign-form', $quizB->id))->assertForbidden();
        $this->get(route('academy.trainer.quizzes.edit', $quizB->id))->assertForbidden();

        // O dono e o diretor continuam a abrir, com a chave.
        $this->assertTrue($this->answerKeyShown($this->actingAs($this->trainerB->user)->get(route('academy.trainer.quizzes.show', $quizB->id))->assertOk()));
        $this->actingAs($this->trainerB->user)->get(route('academy.trainer.quizzes.assign-form', $quizB->id))->assertOk();
        $this->assertTrue($this->answerKeyShown($this->actingAs($this->director)->get(route('academy.trainer.quizzes.show', $quizB->id))->assertOk()));
    }

    public function test_a_trainer_assigns_their_own_quiz_only_to_their_classes_and_trainees(): void
    {
        $quizA = $this->quiz($this->trainerA->id);
        $this->actingAs($this->trainerA->user);

        $this->post(route('academy.trainer.quizzes.assign', $quizA->id), ['class_id' => $this->classB->id])->assertSessionHasErrors('class_id');
        $this->post(route('academy.trainer.quizzes.assign', $quizA->id), ['trainee_ids' => [$this->traineeB->id]])->assertSessionHasErrors('trainee_ids');
        $this->assertSame(0, AcademyQuizAssignment::count());

        $this->post(route('academy.trainer.quizzes.assign', $quizA->id), ['class_id' => $this->classA->id])->assertSessionHasNoErrors();
        $this->assertSame(1, AcademyQuizAssignment::where('class_id', $this->classA->id)->count());
    }

    public function test_a_trainer_sees_the_directors_quiz_with_the_answer_key(): void
    {
        // Decisão do André (07/11): os testes do diretor são atribuídos às turmas
        // do formador e é ele quem os corrige, por isso vê a chave. Com secção, a
        // chave tem de vir também em sections.questions.
        $directorQuiz = $this->quiz(null, withSection: true);

        $response = $this->actingAs($this->trainerA->user)->get(route('academy.trainer.quizzes.show', $directorQuiz->id))->assertOk();
        $quiz = json_decode(json_encode($response->viewData('page')['props']['quiz']), true);
        $this->assertTrue($quiz['questions'][0]['options'][0]['is_correct']);
        $this->assertTrue($quiz['sections'][0]['questions'][0]['options'][0]['is_correct']);

        $this->assertTrue($this->answerKeyShown($this->actingAs($this->director)->get(route('academy.trainer.quizzes.show', $directorQuiz->id))->assertOk()));
    }

    public function test_a_trainer_without_a_trainer_row_lists_no_quizzes(): void
    {
        $quizB = $this->quiz($this->trainerB->id);
        $noRow = $this->userWithRole('Trainer');
        AcademyTrainer::where('user_id', $noRow->id)->delete();

        $this->assertSame([], $this->ids($this->actingAs($noRow)->get(route('academy.trainer.quizzes.index'))->assertOk(), 'quizzes'));
        $this->assertContains($quizB->id, $this->ids($this->actingAs($this->director)->get(route('academy.trainer.quizzes.index'))->assertOk(), 'quizzes'));
    }

    public function test_a_trainer_cannot_open_another_trainers_draft(): void
    {
        $draftB = $this->draft($this->trainerB->id);

        $this->actingAs($this->trainerA->user)->get(route('academy.trainer.drafts.edit', $draftB->id))->assertForbidden();

        $this->actingAs($this->trainerB->user)->get(route('academy.trainer.drafts.edit', $draftB->id))->assertOk();
        $this->actingAs($this->director)->get(route('academy.trainer.drafts.edit', $draftB->id))->assertOk();
    }

    public function test_a_trainer_without_a_trainer_row_lists_no_drafts(): void
    {
        $draftB = $this->draft($this->trainerB->id);
        $noRow = $this->userWithRole('Trainer');
        // O papel cria a ficha; um Trainer sem ficha existe (ficha apagada, dados antigos).
        AcademyTrainer::where('user_id', $noRow->id)->delete();
        $this->assertNull(AcademyTrainer::where('user_id', $noRow->id)->first());

        $this->assertSame([], $this->ids($this->actingAs($noRow)->get(route('academy.trainer.drafts.index'))->assertOk(), 'drafts'));
        $this->assertContains($draftB->id, $this->ids($this->actingAs($this->director)->get(route('academy.trainer.drafts.index'))->assertOk(), 'drafts'));
    }

    // ------------------------------------------------ ajudantes

    private function ids(TestResponse $response, string $prop): array
    {
        $items = json_decode(json_encode($response->viewData('page')['props'][$prop]), true);

        return array_map(fn ($item) => (int) $item['id'], array_values($items));
    }

    /** A chave de respostas (is_correct) aparece em alguma opção das props. */
    private function answerKeyShown(TestResponse $response): bool
    {
        return str_contains(json_encode($response->viewData('page')['props']['quiz']), '"is_correct"');
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function trainerRecord(): AcademyTrainer
    {
        // Dar o papel Trainer já cria a ficha (observer): firstOrCreate.
        return AcademyTrainer::firstOrCreate(['user_id' => $this->userWithRole('Trainer')->id], ['is_active' => true]);
    }

    private function makeClass(int $formadorId): AcademyClass
    {
        return AcademyClass::create(['nome' => 'Turma '.$formadorId, 'tipo' => 'consultor', 'formador_id' => $formadorId, 'status' => 'scheduled']);
    }

    private function trainee(string $name): AcademyTrainee
    {
        $user = $this->userWithRole('Trainee', ['name' => $name]);
        $candidate = AcademyCandidate::create([
            'nome_completo' => $name, 'email' => $user->email, 'contacto' => '910000000', 'status' => 'registered',
        ]);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id, 'status' => 'registered', 'registration_date' => now()->toDateString(),
        ]);
    }

    private function enroll(AcademyClass $class, AcademyTrainee $trainee): void
    {
        AcademyClassEnrollment::create([
            'class_id' => $class->id, 'trainee_id' => $trainee->id, 'enrollment_date' => now(),
            'attendance_count' => 0, 'absences_count' => 0, 'status' => 'enrolled',
        ]);
    }

    private function libraryDocument(?string $assignedRole, string $name): Document
    {
        $path = 'academy/documents/'.Str::random(12).'.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 teste');

        return Document::create([
            'name' => $name, 'path' => $path, 'size' => 14, 'url' => null,
            'academy_specific' => true, 'assigned_role' => $assignedRole, 'candidate_id' => null,
        ]);
    }

    /** @return array{0: AcademySchedule, 1: \App\Models\AcademyScheduleSession} */
    private function scheduleFor(AcademyClass $class): array
    {
        $schedule = AcademySchedule::create([
            'schedule_type' => 'aula', 'class_id' => $class->id, 'module_id' => $this->module->id,
            'title' => 'Aula LF-100495', 'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(),
            'status' => 'scheduled',
        ]);
        $session = $schedule->sessions()->create([
            'start_time' => now()->addDay(), 'end_time' => now()->addDay()->addHour(), 'ordem' => 0,
        ]);

        return [$schedule, $session];
    }

    private function schedulePayload(AcademyClass $class, string $title): array
    {
        $day = now()->addDays(3)->setTime(9, 0);

        return [
            'schedule_type' => 'aula',
            'class_id' => $class->id,
            'module_id' => $this->module->id,
            'title' => $title,
            'sessions' => [['start_time' => $day->toDateTimeString(), 'end_time' => $day->copy()->addHour()->toDateTimeString()]],
        ];
    }

    private function quiz(?int $formadorId, bool $withSection = false): AcademyQuiz
    {
        $quiz = AcademyQuiz::create([
            'module_id' => $this->module->id, 'formador_id' => $formadorId,
            'titulo' => 'Teste LF-100495', 'pontuacao_maxima' => 10, 'is_active' => true,
        ]);
        $sectionId = $withSection
            ? \App\Models\AcademyQuizSection::create(['quiz_id' => $quiz->id, 'titulo' => 'Secção 1', 'ordem' => 0])->id
            : null;
        $question = AcademyQuizQuestion::create([
            'quiz_id' => $quiz->id, 'section_id' => $sectionId, 'pergunta' => 'Qual a opção certa?', 'tipo' => 'multiple_choice', 'ordem' => 0, 'pontuacao' => 10,
        ]);
        AcademyQuizQuestionOption::create(['question_id' => $question->id, 'opcao' => self::RIGHT, 'is_correct' => true, 'ordem' => 0]);
        AcademyQuizQuestionOption::create(['question_id' => $question->id, 'opcao' => 'Opção errada', 'is_correct' => false, 'ordem' => 1]);

        return $quiz;
    }

    private function draft(int $formadorId): AcademyQuizDraft
    {
        $draft = AcademyQuizDraft::create([
            'formador_id' => $formadorId, 'module_id' => $this->module->id, 'titulo' => 'Rascunho LF-100495', 'pontuacao_maxima' => 10,
        ]);
        $question = AcademyQuizDraftQuestion::create([
            'draft_id' => $draft->id, 'pergunta' => 'Qual a opção certa?', 'tipo' => 'multiple_choice', 'pontuacao' => 10, 'ordem' => 0,
        ]);
        AcademyQuizDraftQuestionOption::create(['draft_question_id' => $question->id, 'opcao' => self::RIGHT, 'is_correct' => true, 'ordem' => 0]);

        return $draft;
    }
}
