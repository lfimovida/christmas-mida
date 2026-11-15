<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyConsultantContract;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\AcademyContractReadyNotification;
use Carbon\Carbon;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100170 — revisão adversarial do PR #266.
 *
 * Cobre o que o AcademyConsultantContractTest não cobre: a fronteira de papéis
 * do LF-100083 (diretores recrutam, não convertem), o gatilho (pontuação
 * inflacionada, correção manual, formando sem módulos com teste), os limites
 * dos uploads, a substituição sem órfãos, os emails semeados desligados e a
 * ausência de caminhos de ficheiros nas props Inertia.
 */
class AcademyConsultantContractReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        // LF-100511 — a minuta é gerada com o DomPDF, e AcademyQuizAttemptsController
        // engole qualquer falha dessa geração (Log::warning, «best-effort»). Com um
        // vendor/ desatualizado (sem barryvdh/laravel-dompdf) o teste de submissão
        // chegava ao fim sem contrato e falhava longe da causa, em
        // assertDatabaseHas(academy_consultant_contracts), como se fosse estado da BD.
        $this->assertTrue(class_exists(\Barryvdh\DomPDF\Facade\Pdf::class),
            'barryvdh/laravel-dompdf não está em vendor/ (vendor desatualizado): corra «composer install». '
            .'Sem ele a minuta nunca é gerada e os testes que esperam o contrato falham em silêncio.');

        Storage::fake('private');
        Notification::fake();

        foreach ([
            'AcademyDirector', 'Trainee', 'Trainer', 'Consultant', 'CEO', 'SuperAdmin',
            'TeamDirector', 'JuniorDistrictDirector', 'OperationsDirector', 'NationalCoordinator',
            'Coordinator', 'AdministrativeCoordinator', 'FinancialDirector',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->seed(EmailNotificationTypesSeeder::class);

        foreach (['academy_contract_ready', 'academy_contract_received', 'academy_contract_validated', 'academy_contract_rejected'] as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => true]);
        }

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    // ------------------------------------------------------------------
    // helpers (espelham os do AcademyConsultantContractTest)
    // ------------------------------------------------------------------

    private function makeTrainee(string $cargo = 'Consultor'): AcademyTrainee
    {
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name,
            'email' => $user->email,
            'contacto' => '910000000',
            'nif' => '123456789',
            'morada' => 'Rua das Flores, 1',
            'codigo_postal' => '1000-001',
            'localidade' => 'Lisboa',
            'numero_cc' => '12345678',
            'cargo_pretendido' => $cargo,
            'status' => 'registered',
        ]);

        $class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        $trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'class_id' => $class->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);

        AcademyClassEnrollment::create([
            'class_id' => $class->id,
            'trainee_id' => $trainee->id,
            'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled',
            'attendance_count' => 0,
            'absences_count' => 0,
        ]);

        return $trainee;
    }

    /** Módulo com teste de escolha múltipla: 2 perguntas × 5 pontos, máximo 10. */
    private function makeQuiz(string $tipo = 'consultor', bool $moduleActive = true, bool $quizActive = true): AcademyQuiz
    {
        $module = AcademyModule::create(['nome' => 'Módulo', 'tipo' => $tipo, 'ordem' => 0, 'is_active' => $moduleActive]);

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste final',
            'pontuacao_maxima' => 10,
            'is_active' => $quizActive,
        ]);

        foreach ([1, 2] as $i) {
            $question = AcademyQuizQuestion::create([
                'quiz_id' => $quiz->id,
                'pergunta' => "Pergunta {$i}",
                'tipo' => 'multiple_choice',
                'ordem' => $i,
                'pontuacao' => 5,
            ]);
            AcademyQuizQuestionOption::create(['question_id' => $question->id, 'opcao' => 'Certa', 'is_correct' => true, 'ordem' => 1]);
            AcademyQuizQuestionOption::create(['question_id' => $question->id, 'opcao' => 'Errada', 'is_correct' => false, 'ordem' => 2]);
        }

        return $quiz;
    }

    /** Módulo com teste misto: 1 escolha múltipla (4 pts) + 1 pergunta de texto (6 pts), máximo 10. */
    private function makeMixedQuiz(): AcademyQuiz
    {
        $module = AcademyModule::create(['nome' => 'Módulo misto', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste misto',
            'pontuacao_maxima' => 10,
            'is_active' => true,
        ]);

        $mc = AcademyQuizQuestion::create([
            'quiz_id' => $quiz->id,
            'pergunta' => 'Escolha',
            'tipo' => 'multiple_choice',
            'ordem' => 1,
            'pontuacao' => 4,
        ]);
        AcademyQuizQuestionOption::create(['question_id' => $mc->id, 'opcao' => 'Certa', 'is_correct' => true, 'ordem' => 1]);
        AcademyQuizQuestionOption::create(['question_id' => $mc->id, 'opcao' => 'Errada', 'is_correct' => false, 'ordem' => 2]);

        AcademyQuizQuestion::create([
            'quiz_id' => $quiz->id,
            'pergunta' => 'Desenvolva',
            'tipo' => 'text',
            'ordem' => 2,
            'pontuacao' => 6,
        ]);

        return $quiz;
    }

    private function startAttempt(AcademyTrainee $trainee, AcademyQuiz $quiz): AcademyQuizAttempt
    {
        return AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $trainee->id,
            'started_at' => now(),
            'status' => 'in_progress',
        ]);
    }

    private function answers(AcademyQuiz $quiz, bool $correct): array
    {
        return $quiz->questions()->with('options')->get()->map(fn ($q) => [
            'question_id' => $q->id,
            'selected_option_id' => $q->options->firstWhere('is_correct', $correct)->id,
        ])->values()->all();
    }

    private function pdf(string $name = 'contrato-assinado.pdf', string $tail = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n" . $tail);
    }

    private function makeContract(AcademyTrainee $trainee, string $status = 'generated'): AcademyConsultantContract
    {
        Storage::disk('private')->put("academy/contracts/{$trainee->id}/minuta.pdf", '%PDF-1.4 minuta');

        $data = [
            'trainee_id' => $trainee->id,
            'status' => $status,
            'contract_path' => "academy/contracts/{$trainee->id}/minuta.pdf",
            'generated_at' => now(),
        ];

        if ($status === 'submitted') {
            Storage::disk('private')->put("academy/contracts/{$trainee->id}/assinado.pdf", '%PDF-1.4 assinado');
            Storage::disk('private')->put("academy/contracts/{$trainee->id}/bi.png", 'png');
            $data += [
                'signed_contract_path' => "academy/contracts/{$trainee->id}/assinado.pdf",
                'signed_contract_mime' => 'application/pdf',
                'id_document_path' => "academy/contracts/{$trainee->id}/bi.png",
                'id_document_mime' => 'image/png',
                'submitted_at' => now(),
            ];
        }

        return AcademyConsultantContract::create($data);
    }

    private function userWithRole(string $role): User
    {
        $u = User::factory()->create();
        $u->assignRole($role);

        return $u;
    }

    // ------------------------------------------------------------------
    // 1. Autorização — fronteira do LF-100083 (diretores recrutam, não convertem)
    // ------------------------------------------------------------------

    public function test_director_level_roles_cannot_validate_reject_or_read_the_files(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee, 'submitted');

        $roles = ['TeamDirector', 'JuniorDistrictDirector', 'OperationsDirector', 'NationalCoordinator',
            'Coordinator', 'AdministrativeCoordinator', 'FinancialDirector', 'Trainer', 'Consultant'];

        foreach ($roles as $role) {
            $user = $this->userWithRole($role);

            foreach (['minuta', 'assinado', 'identificacao'] as $kind) {
                $this->actingAs($user)
                    ->get(route('academy.trainees.contract.file', [$trainee->id, $kind]))
                    ->assertRedirect(route('homepage'));
            }

            $this->actingAs($user)
                ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '9001'])
                ->assertRedirect(route('homepage'));
            $this->actingAs($user)
                ->post(route('academy.trainees.contract.reject', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'reason' => 'tentativa de fora'])
                ->assertRedirect(route('homepage'));
        }

        // Nada mudou.
        $this->assertDatabaseHas('academy_consultant_contracts', [
            'trainee_id' => $trainee->id, 'status' => 'submitted', 'validated_by' => null, 'rejected_by' => null,
        ]);
        $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));
        $this->assertNull($trainee->user->fresh()->agent_code);
    }

    public function test_a_trainee_cannot_reach_another_trainees_files_through_the_management_routes(): void
    {
        $victim = $this->makeTrainee();
        $this->makeContract($victim, 'submitted');
        $attacker = $this->makeTrainee();

        foreach (['minuta', 'assinado', 'identificacao'] as $kind) {
            $this->actingAs($attacker->user)
                ->get(route('academy.trainees.contract.file', [$victim->id, $kind]))
                ->assertRedirect(route('homepage'));
        }

        // E a rota própria nunca aceita um id: só resolve o contrato do próprio.
        foreach (['minuta', 'assinado', 'identificacao'] as $kind) {
            $this->actingAs($attacker->user)
                ->get(route('academy.trainee.contract.file', $kind))
                ->assertNotFound();
        }
    }

    public function test_file_routes_reject_unknown_kinds_and_serve_verified_mime_with_nosniff(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee, 'submitted');

        $this->actingAs($this->director)
            ->get("/academia/formandos/{$trainee->id}/contrato/../../../.env")
            ->assertNotFound();
        $this->actingAs($trainee->user)
            ->get('/academia/contrato/ficheiro/outro')
            ->assertNotFound();

        $resp = $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'identificacao']))
            ->assertOk();
        $this->assertSame('image/png', $resp->headers->get('Content-Type'));
        $this->assertSame('nosniff', $resp->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('identificacao.png', $resp->headers->get('Content-Disposition'));
    }

    // ------------------------------------------------------------------
    // 2. O gatilho
    // ------------------------------------------------------------------

    /**
     * submit() soma a pontuação de cada entrada do array `answers` sem
     * desduplicar por pergunta. Um formando que repete a mesma pergunta certa N
     * vezes tentaria inflacionar a pontuação — e, com o PR #266, uma pontuação
     * inflacionada geraria a minuta do contrato. Hoje o que o trava é o índice
     * único (attempt_id, question_id) das respostas: a segunda inserção rebenta
     * (QueryException → 500) ANTES de a pontuação ser gravada. Este teste fixa a
     * garantia que interessa ao contrato — nunca mais de 5/10 e sem contrato —
     * independentemente de como submit() vier a tratar duplicados.
     */
    public function test_duplicate_answers_cannot_inflate_the_score_into_a_contract(): void
    {
        $trainee = $this->makeTrainee();
        $quiz = $this->makeQuiz();
        $attempt = $this->startAttempt($trainee, $quiz);

        $q1 = $quiz->questions()->with('options')->orderBy('ordem')->first();
        $right = $q1->options->firstWhere('is_correct', true)->id;

        // Só a pergunta 1, certa, repetida 4 vezes (a pergunta 2 nem é respondida).
        $payload = array_fill(0, 4, ['question_id' => $q1->id, 'selected_option_id' => $right]);

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $payload]);

        $attempt->refresh();
        $this->assertLessThanOrEqual(5, (float) $attempt->score, 'A mesma pergunta não pode contar mais do que uma vez');
        // LF-100564 — a gravação é agora uma só transação: a inserção repetida
        // desfaz também a primeira resposta (antes ficava 1, a meio), por isso a
        // tentativa continua «em curso», sem respostas nem nota, e pode ser
        // entregue de novo. Nunca mais do que uma resposta por pergunta.
        $this->assertSame(0, $attempt->answers()->count(), 'A entrega falhada não deixa respostas a meio');
        $this->assertSame('in_progress', $attempt->status);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee->id]);
        Notification::assertSentTimes(AcademyContractReadyNotification::class, 0);
    }

    public function test_no_contract_when_the_profile_has_no_active_module_with_an_active_test(): void
    {
        // Formando 'consultor' cujo único teste está num módulo INATIVO: passa-o
        // (100%) mas a Academia não tem nada ativo que aprove → sem contrato.
        $trainee = $this->makeTrainee();
        $quiz = $this->makeQuiz('consultor', moduleActive: false);
        $attempt = $this->startAttempt($trainee, $quiz);

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $this->answers($quiz, true)])
            ->assertRedirect();

        $this->assertSame(10.0, (float) $attempt->fresh()->score);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee->id]);

        // Módulo ativo mas teste inativo → idem.
        $trainee2 = $this->makeTrainee();
        $quiz2 = $this->makeQuiz('consultor', moduleActive: true, quizActive: false);
        $attempt2 = $this->startAttempt($trainee2, $quiz2);
        $this->actingAs($trainee2->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt2->id), ['answers' => $this->answers($quiz2, true)]);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee2->id]);

        // Teste de OUTRO perfil (diretor_equipa) passado por um formando 'consultor'
        // sem módulos 'consultor' com teste → sem contrato.
        $trainee3 = $this->makeTrainee();
        $quiz3 = $this->makeQuiz('diretor_equipa');
        $attempt3 = $this->startAttempt($trainee3, $quiz3);
        $this->actingAs($trainee3->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt3->id), ['answers' => $this->answers($quiz3, true)]);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee3->id]);
    }

    public function test_manual_grading_generates_the_contract_only_at_or_above_the_threshold(): void
    {
        $trainee = $this->makeTrainee();
        $quiz = $this->makeMixedQuiz();
        $attempt = $this->startAttempt($trainee, $quiz);

        $questions = $quiz->questions()->with('options')->orderBy('ordem')->get();
        $mc = $questions[0];
        $text = $questions[1];

        // Escolha múltipla certa (4/10) + texto por corrigir → tentativa fica pendente.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => [
                ['question_id' => $mc->id, 'selected_option_id' => $mc->options->firstWhere('is_correct', true)->id],
                ['question_id' => $text->id, 'selected_option_id' => null, 'text_answer' => 'resposta longa'],
            ]]);

        $attempt->refresh();
        $this->assertSame('completed', $attempt->status);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee->id]);

        $textAnswer = $attempt->answers()->where('question_id', $text->id)->firstOrFail();

        // Formador dá 0 ao texto → 4/10 = 40% → sem contrato.
        $this->actingAs($this->director)
            ->post(route('academy.trainer.quiz-attempts.grade', $attempt->id), [
                'answers' => [['answer_id' => $textAnswer->id, 'pontuacao_obtida' => 0]],
                'final_score' => 4,
            ])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('graded', $attempt->fresh()->status);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee->id]);

        // Formador corrige para 1 ponto → 5/10 = 50% → contrato gerado (limiar é >=).
        $this->actingAs($this->director)
            ->post(route('academy.trainer.quiz-attempts.grade', $attempt->id), [
                'answers' => [['answer_id' => $textAnswer->id, 'pontuacao_obtida' => 1]],
                'final_score' => 5,
            ])
            ->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('academy_consultant_contracts', ['trainee_id' => $trainee->id, 'status' => 'generated']);
        $this->assertSame(1, AcademyConsultantContract::where('trainee_id', $trainee->id)->count());

        // Nova correção para baixo NÃO apaga o contrato (comportamento atual —
        // documentado na revisão como decisão em aberto), mas também não duplica.
        $this->actingAs($this->director)
            ->post(route('academy.trainer.quiz-attempts.grade', $attempt->id), [
                'answers' => [['answer_id' => $textAnswer->id, 'pontuacao_obtida' => 0]],
                'final_score' => 4,
            ]);
        $this->assertSame(1, AcademyConsultantContract::where('trainee_id', $trainee->id)->count());
    }

    public function test_contract_is_generated_once_even_when_the_test_is_passed_again(): void
    {
        $trainee = $this->makeTrainee();
        $quiz = $this->makeQuiz();

        $first = $this->startAttempt($trainee, $quiz);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $first->id), ['answers' => $this->answers($quiz, true)]);

        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail();
        $minutaPath = $contract->contract_path;

        // Formando entrega; depois volta a passar o teste noutra tentativa.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi.png'),
            ])->assertSessionDoesntHaveErrors();

        $second = $this->startAttempt($trainee, $quiz);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $second->id), ['answers' => $this->answers($quiz, true)]);

        $contract->refresh();
        $this->assertSame(1, AcademyConsultantContract::where('trainee_id', $trainee->id)->count());
        $this->assertSame('submitted', $contract->status, 'A entrega não pode ser reposta a "generated"');
        $this->assertSame($minutaPath, $contract->contract_path, 'A minuta não é regenerada');
        $this->assertSame($first->id, $contract->triggered_by_attempt_id);
        Notification::assertSentTimes(AcademyContractReadyNotification::class, 1);
    }

    // ------------------------------------------------------------------
    // 3. Ficheiros
    // ------------------------------------------------------------------

    public function test_upload_rejects_empty_oversized_and_disguised_files(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee);
        $okImage = fn () => UploadedFile::fake()->image('bi.png');

        // 0 bytes.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => UploadedFile::fake()->createWithContent('vazio.pdf', ''),
                'id_document' => $okImage(),
            ])->assertSessionHasErrors(['signed_contract']);

        // 21 MB (limite 16 MB) — rejeitado pelo tamanho antes de qualquer outra regra.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => UploadedFile::fake()->create('grande.pdf', 21 * 1024, 'application/pdf'),
                'id_document' => $okImage(),
            ])->assertSessionHasErrors(['signed_contract']);

        // Imagem renomeada para .pdf, e Content-Type do cliente a dizer PDF.
        $png = UploadedFile::fake()->image('bi.png');
        $renamed = new UploadedFile($png->getRealPath(), 'contrato.pdf', 'application/pdf', null, true);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $renamed,
                'id_document' => $okImage(),
            ])->assertSessionHasErrors(['signed_contract']);

        // SVG (XML com script) como BI/CC — não é PDF/JPG/PNG.
        $svg = UploadedFile::fake()->createWithContent('bi.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => $svg,
            ])->assertSessionHasErrors(['id_document']);

        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail();
        $this->assertSame('generated', $contract->status);
        $this->assertNull($contract->signed_contract_path);
        $this->assertNull($contract->id_document_path);
        $this->assertCount(1, Storage::disk('private')->allFiles("academy/contracts/{$trainee->id}"), 'Só a minuta no disco');
    }

    public function test_pdf_with_html_tail_is_still_served_as_pdf_and_never_as_html(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee);

        // Cabeçalho %PDF seguido de HTML/JS: finfo diz application/pdf, e é assim
        // que fica gravado e servido — com nosniff, nunca como text/html.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf('c.pdf', '<html><script>alert(1)</script></html>'),
                'id_document' => UploadedFile::fake()->image('bi.jpg'),
            ])->assertSessionDoesntHaveErrors();

        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail();
        $this->assertSame('application/pdf', $contract->signed_contract_mime);
        $this->assertStringEndsWith('.pdf', $contract->signed_contract_path);
        $this->assertSame('image/jpeg', $contract->id_document_mime);
        $this->assertStringEndsWith('.jpg', $contract->id_document_path);

        $resp = $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'assinado']))
            ->assertOk();
        $this->assertSame('application/pdf', $resp->headers->get('Content-Type'));
        $this->assertSame('nosniff', $resp->headers->get('X-Content-Type-Options'));
    }

    public function test_resubmission_replaces_the_previous_files_without_orphans_even_within_the_same_second(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee);
        $dir = "academy/contracts/{$trainee->id}";

        Carbon::setTestNow('2026-09-04 10:00:00');

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi.png'),
            ])->assertSessionDoesntHaveErrors();

        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail();
        $firstSigned = $contract->signed_contract_path;
        $firstId = $contract->id_document_path;
        $this->assertCount(3, Storage::disk('private')->allFiles($dir));

        // Segunda entrega no MESMO segundo (duplo clique / dois separadores):
        // o novo ficheiro tem o mesmo nome do anterior — não pode ser apagado.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi2.jpg'),
            ])->assertSessionDoesntHaveErrors();

        $contract->refresh();
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        Storage::disk('private')->assertExists($contract->id_document_path);
        $this->assertSame('image/jpeg', $contract->id_document_mime);
        Storage::disk('private')->assertMissing($firstId); // .png anterior apagado
        $this->assertCount(3, Storage::disk('private')->allFiles($dir), 'minuta + assinado + BI, sem órfãos');

        // Terceira entrega noutro segundo: os anteriores desaparecem.
        Carbon::setTestNow('2026-09-04 10:00:07');
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi3.png'),
            ])->assertSessionDoesntHaveErrors();

        $prevSigned = $contract->signed_contract_path;
        $prevId = $contract->id_document_path;
        $contract->refresh();
        $this->assertNotSame($prevSigned, $contract->signed_contract_path);
        Storage::disk('private')->assertMissing($prevSigned);
        Storage::disk('private')->assertMissing($prevId);
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        Storage::disk('private')->assertExists($contract->id_document_path);
        $this->assertCount(3, Storage::disk('private')->allFiles($dir));

        // Os ficheiros que o formando vê são os atuais.
        $this->actingAs($trainee->user)->get(route('academy.trainee.contract.file', 'assinado'))->assertOk();
        $this->actingAs($trainee->user)->get(route('academy.trainee.contract.file', 'identificacao'))->assertOk();

        Carbon::setTestNow();
    }

    public function test_trainee_cannot_resubmit_after_validation(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee, 'submitted');

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '7777'])
            ->assertSessionDoesntHaveErrors();

        // Já não é Trainee → a área do formando fecha-se (redirect do middleware), e
        // o registo continua validado, sem ficheiros novos.
        $this->actingAs($trainee->user->fresh())
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi.png'),
            ])->assertRedirect(route('homepage'));

        $this->assertDatabaseHas('academy_consultant_contracts', ['trainee_id' => $trainee->id, 'status' => 'validated']);
        // Dois ficheiros, não três: a validação apaga a cópia do BI/CC (LF-100185).
        $this->assertCount(2, Storage::disk('private')->allFiles("academy/contracts/{$trainee->id}"));

        // E a Academia não consegue validar duas vezes nem rejeitar depois de validar.
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'TeamDirector', 'agent_code' => '7778'])
            ->assertSessionHasErrors(['error']);
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.reject', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'reason' => 'tarde demais'])
            ->assertSessionHasErrors(['error']);
        $this->assertTrue($trainee->user->fresh()->hasRole('Consultant'));
        $this->assertSame('7777', $trainee->user->fresh()->agent_code);
    }

    // ------------------------------------------------------------------
    // 4. RGPD / exposição
    // ------------------------------------------------------------------

    public function test_file_paths_never_reach_the_inertia_props(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee, 'submitted');

        $props = $this->actingAs($this->director)
            ->get(route('academy.trainees.show', $trainee->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($props['canReviewContract']);
        $this->assertSame('submitted', $props['contract']['status']);
        $this->assertTrue($props['contract']['has_id_document']);
        foreach (['contract_path', 'signed_contract_path', 'id_document_path'] as $key) {
            $this->assertArrayNotHasKey($key, $props['contract']);
        }
        $this->assertStringNotContainsString('academy/contracts', json_encode($props));

        // Um diretor de nível recrutador (LF-100083) vê a ficha mas sem contrato
        // nenhum: nem estado, nem flags, nem caminhos.
        $ops = $this->userWithRole('OperationsDirector');
        $props = $this->actingAs($ops)
            ->get(route('academy.trainees.show', $trainee->id))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertFalse($props['canReviewContract']);
        $this->assertNull($props['contract']);
        $this->assertStringNotContainsString('academy/contracts', json_encode($props));

        // E o próprio formando também não recebe caminhos.
        $props = $this->actingAs($trainee->user)
            ->get(route('academy.trainee.contract'))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertStringNotContainsString('academy/contracts', json_encode($props));
    }

    // ------------------------------------------------------------------
    // 5. Emails
    // ------------------------------------------------------------------

    public function test_the_four_contract_email_types_are_seeded_disabled(): void
    {
        // O setUp ligou-os; volta a semear e confirma que o seeder NÃO os liga
        // (firstOrCreate mantém o que existe) e que uma base nova os cria desligados.
        foreach (['academy_contract_ready', 'academy_contract_received', 'academy_contract_validated', 'academy_contract_rejected'] as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
        }

        $this->seed(EmailNotificationTypesSeeder::class);

        foreach (['academy_contract_ready', 'academy_contract_received', 'academy_contract_validated', 'academy_contract_rejected'] as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();
            $setting = EmailNotificationSetting::where('email_notification_type_id', $type->id)->firstOrFail();
            $this->assertFalse((bool) $setting->is_enabled, "{$key} devia nascer desligado");
        }

        // Desligados, o fluxo corre na mesma e não sai nenhum email.
        $trainee = $this->makeTrainee();
        $quiz = $this->makeQuiz();
        $attempt = $this->startAttempt($trainee, $quiz);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $this->answers($quiz, true)]);
        $this->assertDatabaseHas('academy_consultant_contracts', ['trainee_id' => $trainee->id]);
        Notification::assertNotSentTo($trainee->user, AcademyContractReadyNotification::class);
        Notification::assertSentTimes(AcademyContractReadyNotification::class, 0);
    }
}
