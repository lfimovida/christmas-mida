<?php

namespace Tests\Feature;

use App\Services\Academy\AcademyConsultantContractService;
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
use App\Notifications\AcademyContractReceivedNotification;
use App\Notifications\AcademyContractRejectedNotification;
use App\Notifications\AcademyContractValidatedNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100170 — Academia → Consultor: fluxo automático.
 *
 *  teste aprovado → minuta gerada → formando devolve contrato assinado + BI/CC
 *  → Academia valida (= conversão em consultor + acesso) ou rejeita com motivo.
 */
class AcademyConsultantContractTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        foreach (['AcademyDirector', 'Trainee', 'Trainer', 'Consultant', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->seed(EmailNotificationTypesSeeder::class);

        // Os tipos nascem desligados; para os testes de envio ligam-se aqui.
        foreach (['academy_contract_ready', 'academy_contract_received', 'academy_contract_validated', 'academy_contract_rejected'] as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => true]);
        }

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function makeTrainee(): AcademyTrainee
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
            'cargo_pretendido' => 'Consultor',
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

    /** Um módulo 'consultor' com um teste de escolha múltipla de 2 perguntas × 5 pontos. */
    private function makeQuiz(): AcademyQuiz
    {
        $module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste final',
            'pontuacao_maxima' => 10,
            'is_active' => true,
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

    private function startAttempt(AcademyTrainee $trainee, AcademyQuiz $quiz): AcademyQuizAttempt
    {
        return AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $trainee->id,
            'started_at' => now(),
            'status' => 'in_progress',
        ]);
    }

    /** Respostas do formando: todas certas ou todas erradas. */
    private function answers(AcademyQuiz $quiz, bool $correct): array
    {
        return $quiz->questions()->with('options')->get()->map(fn ($q) => [
            'question_id' => $q->id,
            'selected_option_id' => $q->options->firstWhere('is_correct', $correct)->id,
        ])->values()->all();
    }

    private function pdf(string $name = 'contrato-assinado.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    /** Contrato já com minuta gerada (sem passar pelo DomPDF) e, opcionalmente, entregue. */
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

    // ------------------------------------------------------------------
    // 1. avaliação positiva → minuta
    // ------------------------------------------------------------------

    public function test_passing_the_multiple_choice_test_generates_the_prefilled_contract(): void
    {
        $trainee = $this->makeTrainee();
        $quiz = $this->makeQuiz();
        $attempt = $this->startAttempt($trainee, $quiz);

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $this->answers($quiz, true)])
            ->assertRedirect(route('academy.trainee.quiz-attempts.show', $attempt->id));

        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->first();
        $this->assertNotNull($contract, 'A minuta devia ter sido gerada');
        $this->assertSame('generated', $contract->status);
        $this->assertSame($attempt->id, $contract->triggered_by_attempt_id);
        $this->assertNotNull($contract->generated_at);

        // PDF real no disco privado, pré-preenchido e marcado como minuta.
        Storage::disk('private')->assertExists($contract->contract_path);
        $bytes = Storage::disk('private')->get($contract->contract_path);
        $this->assertStringStartsWith('%PDF', $bytes);

        // O formando é avisado.
        Notification::assertSentOnDemand(AcademyContractReadyNotification::class);

        // E o registo de formando continua como está: ainda não há conversão.
        $this->assertSame('in_training', $trainee->fresh()->status);
        $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));
    }

    public function test_failing_the_test_does_not_generate_a_contract(): void
    {
        $trainee = $this->makeTrainee();
        $quiz = $this->makeQuiz();
        $attempt = $this->startAttempt($trainee, $quiz);

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $this->answers($quiz, false)])
            ->assertRedirect();

        // LF-100237: um teste só de escolha múltipla fica logo «Avaliado» (graded)
        // — a nota automática é a final, e mesmo assim reprovada não gera contrato.
        $this->assertSame('graded', $attempt->fresh()->status);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee->id]);
        Notification::assertSentTimes(AcademyContractReadyNotification::class, 0);
    }

    /**
     * O limiar é inclusivo (>=): exatamente 50% aprova; um ponto abaixo não.
     * Fixa a fronteira para que trocar `>=` por `>` no serviço rebente aqui.
     */
    public function test_exactly_the_threshold_passes_and_just_below_does_not(): void
    {
        // 5/10 = 50% → contrato.
        $trainee = $this->makeTrainee();
        $quiz = $this->makeQuiz();
        $attempt = $this->startAttempt($trainee, $quiz);
        $questions = $quiz->questions()->with('options')->orderBy('ordem')->get();

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => [
                ['question_id' => $questions[0]->id, 'selected_option_id' => $questions[0]->options->firstWhere('is_correct', true)->id],
                ['question_id' => $questions[1]->id, 'selected_option_id' => $questions[1]->options->firstWhere('is_correct', false)->id],
            ]]);

        $this->assertSame(5.0, (float) $attempt->fresh()->score);
        $this->assertDatabaseHas('academy_consultant_contracts', ['trainee_id' => $trainee->id, 'status' => 'generated']);

        // 5/11 ≈ 45% → sem contrato.
        $trainee2 = $this->makeTrainee();
        $quiz2 = $this->makeQuiz();
        $quiz2->update(['pontuacao_maxima' => 11]);
        $attempt2 = $this->startAttempt($trainee2, $quiz2);
        $questions2 = $quiz2->questions()->with('options')->orderBy('ordem')->get();

        $this->actingAs($trainee2->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt2->id), ['answers' => [
                ['question_id' => $questions2[0]->id, 'selected_option_id' => $questions2[0]->options->firstWhere('is_correct', true)->id],
                ['question_id' => $questions2[1]->id, 'selected_option_id' => $questions2[1]->options->firstWhere('is_correct', false)->id],
            ]]);

        $this->assertSame(5.0, (float) $attempt2->fresh()->score);
        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee2->id]);
    }

    public function test_contract_waits_until_every_module_with_a_test_is_passed(): void
    {
        $trainee = $this->makeTrainee();
        $quiz1 = $this->makeQuiz();
        $quiz2 = $this->makeQuiz(); // segundo módulo com teste

        $attempt1 = $this->startAttempt($trainee, $quiz1);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt1->id), ['answers' => $this->answers($quiz1, true)]);

        $this->assertDatabaseMissing('academy_consultant_contracts', ['trainee_id' => $trainee->id]);

        $attempt2 = $this->startAttempt($trainee, $quiz2);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt2->id), ['answers' => $this->answers($quiz2, true)]);

        $this->assertDatabaseHas('academy_consultant_contracts', ['trainee_id' => $trainee->id, 'status' => 'generated']);
        $this->assertSame(1, AcademyConsultantContract::where('trainee_id', $trainee->id)->count());
    }

    // ------------------------------------------------------------------
    // 2. devolução pelo formando
    // ------------------------------------------------------------------

    public function test_upload_requires_both_files(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee);

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [])
            ->assertSessionHasErrors(['signed_contract', 'id_document']);

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), ['signed_contract' => $this->pdf()])
            ->assertSessionHasErrors(['id_document'])
            ->assertSessionDoesntHaveErrors(['signed_contract']);

        $this->assertDatabaseHas('academy_consultant_contracts', ['trainee_id' => $trainee->id, 'status' => 'generated']);
    }

    public function test_upload_rejects_wrong_file_types_by_content(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee);

        // Extensão .pdf mas conteúdo HTML → rejeitado pelo conteúdo.
        $html = UploadedFile::fake()->createWithContent('contrato.pdf', '<html><body>nada de pdf</body></html>');
        // Extensão .png mas conteúdo de executável.
        $exe = UploadedFile::fake()->createWithContent('bi.png', "MZ\x90\x00\x03\x00\x00\x00");

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), ['signed_contract' => $html, 'id_document' => $exe])
            ->assertSessionHasErrors(['signed_contract', 'id_document']);

        // Um JPG como contrato assinado não serve — só PDF.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => UploadedFile::fake()->image('contrato.jpg'),
                'id_document' => UploadedFile::fake()->image('bi.png'),
            ])
            ->assertSessionHasErrors(['signed_contract'])
            ->assertSessionDoesntHaveErrors(['id_document']);

        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->first();
        $this->assertSame('generated', $contract->status);
        $this->assertNull($contract->signed_contract_path);
        $this->assertNull($contract->id_document_path);
    }

    /**
     * O serviço verifica o tipo pelo conteúdo por si próprio (finfo), sem contar
     * com as regras `mimes`/`mimetypes` do controlador — defesa em profundidade
     * para quem o chamar a partir de outro sítio.
     */
    public function test_service_refuses_wrong_types_by_content_without_the_controller_rules(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee);
        $service = app(\App\Services\Academy\AcademyConsultantContractService::class);

        $html = UploadedFile::fake()->createWithContent('contrato.pdf', '<html><body>nada de pdf</body></html>');
        $png = UploadedFile::fake()->image('bi.png');

        try {
            $service->submit($contract, $html, $png);
            $this->fail('Um HTML com extensão .pdf não pode ser aceite como contrato assinado.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('signed_contract', $e->errors());
        }

        $contract->refresh();
        $this->assertSame('generated', $contract->status);
        $this->assertNull($contract->signed_contract_path);
        $this->assertCount(1, Storage::disk('private')->allFiles("academy/contracts/{$trainee->id}"), 'Só a minuta no disco');
    }

    public function test_valid_upload_stores_both_files_privately_and_notifies_the_academy(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee);

        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi.png'),
            ])
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect(route('academy.trainee.contract'));

        $contract = AcademyConsultantContract::where('trainee_id', $trainee->id)->first();
        $this->assertSame('submitted', $contract->status);
        $this->assertNotNull($contract->submitted_at);
        $this->assertSame('application/pdf', $contract->signed_contract_mime);
        $this->assertSame('image/png', $contract->id_document_mime);
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        Storage::disk('private')->assertExists($contract->id_document_path);
        $this->assertStringEndsWith('.pdf', $contract->signed_contract_path);
        $this->assertStringEndsWith('.png', $contract->id_document_path);

        Notification::assertSentTo($this->director, AcademyContractReceivedNotification::class);

        // O formando vê os seus ficheiros; a Academia também.
        $this->actingAs($trainee->user)->get(route('academy.trainee.contract.file', 'assinado'))->assertOk();
        $this->actingAs($this->director)->get(route('academy.trainees.contract.file', [$trainee->id, 'identificacao']))->assertOk();

        // Um formador não (o middleware de papel manda para a homepage com erro).
        $trainer = User::factory()->create();
        $trainer->assignRole('Trainer');
        $this->actingAs($trainer)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'identificacao']))
            ->assertRedirect(route('homepage'));

        // Nem outro formando: a rota do formando resolve sempre o SEU contrato.
        $other = $this->makeTrainee();
        $this->actingAs($other->user)->get(route('academy.trainee.contract.file', 'identificacao'))->assertNotFound();
    }

    // LF-1507/LF-1508 — ficheiro presente no disco mas ilegível para o processo web
    public function test_unreadable_contract_file_is_logged_and_answers_a_clean_500_not_an_uncaught_exception(): void
    {
        $trainee = $this->makeTrainee();
        // LF-1509: a minuta só sai com os dados confirmados; aqui mede-se o ficheiro.
        $this->makeContract($trainee)->forceFill(['data_confirmed_at' => now()])->save();

        // Como root is_readable() não falha nunca: simula-se o www-data a não ler.
        $this->app->bind(\App\Services\Academy\AcademyConsultantContractService::class, fn ($app) => new class($app->make(\App\Services\Academy\AcademyTraineeConversionService::class)) extends \App\Services\Academy\AcademyConsultantContractService {
            protected function isReadableFile(string $fullPath): bool
            {
                return false;
            }
        });

        \Illuminate\Support\Facades\Log::spy();

        $this->actingAs($trainee->user)
            ->get(route('academy.trainee.contract.file', 'minuta'))
            ->assertStatus(500);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn ($msg, $ctx) => str_contains($msg, 'não é legível')
                && ($ctx['kind'] ?? null) === 'minuta'
                && !isset($ctx['email']))
            ->once();
    }

    public function test_contract_path_in_db_but_file_not_visible_is_logged_and_stays_404(): void
    {
        $trainee = $this->makeTrainee();
        // LF-1509: a minuta só sai com os dados confirmados; aqui mede-se o ficheiro.
        $this->makeContract($trainee)->forceFill(['data_confirmed_at' => now()])->save();

        // Pasta de root 0700: o processo web não a atravessa, exists() dá false.
        $this->app->bind(\App\Services\Academy\AcademyConsultantContractService::class, fn ($app) => new class($app->make(\App\Services\Academy\AcademyTraineeConversionService::class)) extends \App\Services\Academy\AcademyConsultantContractService {
            protected function fileExists(string $path): bool
            {
                return false;
            }
        });

        \Illuminate\Support\Facades\Log::spy();

        $this->actingAs($trainee->user)
            ->get(route('academy.trainee.contract.file', 'minuta'))
            ->assertNotFound();

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn ($msg, $ctx) => str_contains($msg, 'não existe para o processo web')
                && array_key_exists('dir_traversable', $ctx))
            ->once();
    }

    // ------------------------------------------------------------------
    // 3. decisão
    // ------------------------------------------------------------------

    // LF-100652 — o Validar só vale para os ficheiros que o revisor viu.
    public function test_validation_refused_when_files_were_replaced_after_review(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');
        $seen = $contract->reviewToken();

        // O formando volta a entregar depois de o revisor abrir a página.
        Storage::disk('private')->put("academy/contracts/{$trainee->id}/assinado-2.pdf", '%PDF-1.4 outro');
        $contract->update(['signed_contract_path' => "academy/contracts/{$trainee->id}/assinado-2.pdf"]);

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => $seen, 'target_role' => 'Consultant', 'agent_code' => '4242'])
            ->assertSessionHasErrors(['error' => 'Os ficheiros do contrato mudaram depois da revisão; reveja de novo.']);

        $this->assertSame('submitted', $contract->fresh()->status);
        $this->assertSame('in_training', $trainee->fresh()->status);
        $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));
    }

    // LF-100652 (revisão do Vitor, 06/11) — duas entregas no mesmo segundo, com
    // ficheiros diferentes nos mesmos formatos: o token da primeira não valida
    // a segunda. E um token de outro contrato também não.
    public function test_same_second_redelivery_with_other_files_gets_a_new_token(): void
    {
        $this->travelTo(now()->startOfSecond());
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee);

        $this->actingAs($trainee->user)->post(route('academy.trainee.contract.submit'), [
            'signed_contract' => $this->pdf(),
            'id_document' => UploadedFile::fake()->image('bi.png', 10, 10),
        ])->assertSessionDoesntHaveErrors();
        $first = AcademyConsultantContract::where('trainee_id', $trainee->id)->first();
        $firstToken = $first->reviewToken();

        $this->actingAs($trainee->user)->post(route('academy.trainee.contract.submit'), [
            'signed_contract' => UploadedFile::fake()->createWithContent('outro.pdf', "%PDF-1.4\n% outra entrega\n%%EOF\n"),
            'id_document' => UploadedFile::fake()->image('bi.png', 20, 20),
        ])->assertSessionDoesntHaveErrors();
        $second = $first->fresh();

        $this->assertNotSame($firstToken, $second->reviewToken());

        // Token de outro formando, mesmo com o mesmo conteúdo, também não serve.
        $other = $this->makeTrainee();
        $foreign = $this->makeContract($other, 'submitted');

        foreach ([$firstToken, $foreign->reviewToken()] as $stale) {
            $this->actingAs($this->director)
                ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => $stale, 'target_role' => 'Consultant', 'agent_code' => '4242'])
                ->assertSessionHasErrors(['error' => 'Os ficheiros do contrato mudaram depois da revisão; reveja de novo.']);
        }

        $this->assertSame('submitted', $second->fresh()->status);
        $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));

        // O token desta entrega continua a validar.
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => $second->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '4242'])
            ->assertSessionDoesntHaveErrors();
        $this->assertTrue($trainee->user->fresh()->hasRole('Consultant'));
    }

    // LF-100652 — a revisão dentro do bloqueio: os ficheiros mudam entre a
    // verificação do token e o lock (apagar o recheck no serviço faz isto falhar).
    public function test_validation_rechecks_files_inside_the_lock(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');
        $seen = $contract->reviewToken();

        // Instância "velha" (o que o controlador leu) com o token ainda certo...
        $stale = AcademyConsultantContract::find($contract->id);
        // ...e a linha muda na BD antes de o serviço a bloquear.
        Storage::disk('private')->put("academy/contracts/{$trainee->id}/bi-2.png", 'png2');
        AcademyConsultantContract::whereKey($contract->id)->update(['id_document_path' => "academy/contracts/{$trainee->id}/bi-2.png"]);

        $this->expectException(\RuntimeException::class);
        try {
            app(AcademyConsultantContractService::class)->validateSignature($stale, $this->director, 'Consultant', '4242', $seen);
        } finally {
            $this->assertSame('submitted', $contract->fresh()->status);
            $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));
        }
    }

    public function test_second_validation_after_the_first_does_not_convert_again(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');
        $stale = AcademyConsultantContract::find($contract->id);
        $token = $stale->reviewToken();

        AcademyConsultantContract::whereKey($contract->id)->update(['status' => 'validated']);

        $this->expectException(\RuntimeException::class);
        app(AcademyConsultantContractService::class)->validateSignature($stale, $this->director, 'Consultant', '4242', $token);
    }

    public function test_reject_refuses_a_contract_already_validated(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');
        $stale = AcademyConsultantContract::find($contract->id);

        AcademyConsultantContract::whereKey($contract->id)->update(['status' => 'validated']);

        $this->expectException(\RuntimeException::class);
        app(AcademyConsultantContractService::class)->reject($stale, $this->director, 'Motivo qualquer');
    }

    public function test_reject_refused_when_files_were_replaced_after_review(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');
        $seen = $contract->reviewToken();

        Storage::disk('private')->put("academy/contracts/{$trainee->id}/assinado-2.pdf", '%PDF-1.4 outro');
        $contract->update(['signed_contract_path' => "academy/contracts/{$trainee->id}/assinado-2.pdf"]);

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.reject', $trainee->id), ['review_token' => $seen, 'reason' => 'A assinatura não corresponde.'])
            ->assertSessionHasErrors(['error' => 'Os ficheiros do contrato mudaram depois da revisão; reveja de novo.']);

        $this->assertSame('submitted', $contract->fresh()->status);
    }

    public function test_review_page_sends_the_review_token(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');

        $this->actingAs($this->director)
            ->get(route('academy.trainees.show', $trainee->id))
            ->assertInertia(fn ($page) => $page->where('contract.review_token', $contract->reviewToken()));
    }

    public function test_file_link_with_a_stale_review_token_is_refused(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');
        $seen = $contract->reviewToken();

        $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'assinado']) . '?review_token=' . $seen)
            ->assertOk();

        Storage::disk('private')->put("academy/contracts/{$trainee->id}/assinado-2.pdf", '%PDF-1.4 outro');
        $contract->update(['signed_contract_path' => "academy/contracts/{$trainee->id}/assinado-2.pdf"]);

        $this->actingAs($this->director)
            ->get(route('academy.trainees.contract.file', [$trainee->id, 'assinado']) . '?review_token=' . $seen)
            ->assertStatus(409);
    }

    public function test_validation_refused_without_review_token(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['target_role' => 'Consultant', 'agent_code' => '4242'])
            ->assertSessionHasErrors('review_token');

        $this->assertSame('submitted', $contract->fresh()->status);
    }

    public function test_validation_converts_the_trainee_and_grants_platform_access(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '4242'])
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $contract->refresh();
        $this->assertSame('validated', $contract->status);
        $this->assertSame($this->director->id, $contract->validated_by);
        $this->assertNotNull($contract->validated_at);
        $this->assertSame('Consultant', $contract->target_role);

        // Conversão: formando concluído, candidato concluído, papel trocado, código de agente, histórico.
        $trainee->refresh();
        $this->assertSame('completed', $trainee->status);
        $this->assertNotNull($trainee->training_end_date);
        $this->assertSame('completed', $trainee->candidate->status);

        $user = $trainee->user->fresh();
        $this->assertTrue($user->hasRole('Consultant'));
        $this->assertFalse($user->hasRole('Trainee'));
        $this->assertSame('4242', $user->agent_code);

        $this->assertDatabaseHas('role_history', [
            'user_id' => $user->id,
            'role_name' => 'Consultant',
            'end_date' => null,
            'changed_by_user_id' => $this->director->id,
        ]);

        Notification::assertSentOnDemand(AcademyContractValidatedNotification::class);

        // Já não é formando: a área do formando fecha-se-lhe, menos o próprio
        // contrato, que continua a ler (LF-1161) — e só a ler: entregar é do formando.
        $this->actingAs($user)->get(route('academy.trainee.contract'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('readOnly', true));
        $this->actingAs($user)->get(route('academy.trainee.schedule'))->assertRedirect(route('homepage'));
        $this->actingAs($user)->post(route('academy.trainee.contract.submit'))->assertRedirect(route('homepage'));
    }

    public function test_rejection_records_the_reason_and_does_not_convert(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, 'submitted');

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.reject', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'reason' => 'A assinatura não corresponde ao BI.'])
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $contract->refresh();
        $this->assertSame('rejected', $contract->status);
        $this->assertSame($this->director->id, $contract->rejected_by);
        $this->assertNotNull($contract->rejected_at);
        $this->assertSame('A assinatura não corresponde ao BI.', $contract->rejection_reason);
        $this->assertNull($contract->validated_at);

        $this->assertSame('in_training', $trainee->fresh()->status);
        $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));
        $this->assertFalse($trainee->user->fresh()->hasRole('Consultant'));

        Notification::assertSentOnDemand(AcademyContractRejectedNotification::class);

        // O formando pode voltar a entregar.
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => $this->pdf(),
                'id_document' => UploadedFile::fake()->image('bi.png'),
            ])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('submitted', $contract->fresh()->status);

        // Sem motivo não há rejeição.
        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.reject', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'reason' => ''])
            ->assertSessionHasErrors(['reason']);
    }

    public function test_validation_needs_a_complete_submission(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee, 'generated');

        $this->actingAs($this->director)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '4242'])
            ->assertSessionHasErrors(['error']);

        $this->assertSame('in_training', $trainee->fresh()->status);
        $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));
    }

    public function test_unauthorised_roles_cannot_validate_or_reject(): void
    {
        $trainee = $this->makeTrainee();
        $this->makeContract($trainee, 'submitted');

        $trainer = User::factory()->create();
        $trainer->assignRole('Trainer');
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        // O middleware de papel nega com redirect para a homepage (+ flash de erro), não com 403.
        foreach ([$trainer, $consultant, $trainee->user] as $user) {
            $this->actingAs($user)
                ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '4242'])
                ->assertRedirect(route('homepage'));
            $this->actingAs($user)
                ->post(route('academy.trainees.contract.reject', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'reason' => 'tentativa'])
                ->assertRedirect(route('homepage'));
        }

        $this->assertDatabaseHas('academy_consultant_contracts', ['trainee_id' => $trainee->id, 'status' => 'submitted']);
        $this->assertTrue($trainee->user->fresh()->hasRole('Trainee'));

        // O CEO pode.
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $this->actingAs($ceo)
            ->post(route('academy.trainees.contract.validate', $trainee->id), ['review_token' => \App\Models\AcademyConsultantContract::where('trainee_id', $trainee->id)->first()->reviewToken(), 'target_role' => 'Consultant', 'agent_code' => '4243'])
            ->assertSessionDoesntHaveErrors();
        $this->assertTrue($trainee->user->fresh()->hasRole('Consultant'));
    }
}
