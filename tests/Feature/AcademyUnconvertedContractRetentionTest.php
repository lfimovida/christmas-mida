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
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1159 — o contrato de consultor de quem NUNCA chegou a ser consultor.
 *
 * O #289 (LF-100185) passou a apagar a cópia do BI/CC assim que a assinatura é
 * conferida, e deixou de pé o contrato em si: nome, NIF, número de CC, morada e
 * IBAN, guardados sem prazo — a minuta pré-preenchida e o PDF assinado.
 *
 * Num contrato que produziu efeitos há uma finalidade clara (relação
 * contratual, obrigações fiscais) e ele fica para sempre. Num que nunca
 * produziu — o formando não foi convertido — não há: é um documento de
 * identificação completo guardado indefinidamente sem base. Esses ficheiros
 * saem do disco passada a janela de retenção, pelo MESMO comando agendado e com
 * a mesma marca na linha que o BI/CC já usa.
 */
class AcademyUnconvertedContractRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        foreach (['AcademyDirector', 'Trainee', 'Consultant', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->seed(EmailNotificationTypesSeeder::class);

        config([
            'academy.unconverted_contract_retention_days' => 90,
            'academy.contract_id_document_retention_days' => 30,
        ]);
    }

    /**
     * A janela do contrato tem de ser MAIOR do que a do BI/CC — e isso é
     * condição para o comando correr, não uma convenção do config por defeito.
     * Quando o BI/CC expira sem decisão, a entrega fica viva à espera de uma
     * nova, o que só é possível enquanto o contrato existir.
     *
     * A versão anterior deste teste comparava os dois números do
     * config/academy.php entre si: não falhava para nenhum valor que alguém pusesse
     * no env. Provado na revisão de 11/09 — ACADEMY_UNCONVERTED_CONTRACT_RETENTION_DAYS=5
     * apagou um contrato de 10 dias com o BI/CC ainda vivo.
     */
    public function test_a_contract_window_not_longer_than_the_id_window_stops_the_command(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(10));

        foreach ([[30, 5], [30, 30]] as [$idDays, $contractDays]) {
            config([
                'academy.contract_id_document_retention_days' => $idDays,
                'academy.unconverted_contract_retention_days' => $contractDays,
            ]);

            $this->artisan('academy:purge-contract-id-documents')->assertExitCode(1);

            $contract->refresh();
            Storage::disk('private')->assertExists($contract->signed_contract_path);
            Storage::disk('private')->assertExists($contract->id_document_path);
            $this->assertNull($contract->contract_purged_at, "janela do contrato {$contractDays} ≤ BI/CC {$idDays}: nada pode sair");
        }

        // Com a ordem certa o comando corre (e o contrato de 10 dias ainda fica).
        config([
            'academy.contract_id_document_retention_days' => 5,
            'academy.unconverted_contract_retention_days' => 30,
        ]);
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        $this->assertNull($contract->fresh()->contract_purged_at);
    }

    /**
     * E os defeitos respeitam a regra — incluindo com a janela do BI/CC nos 90
     * dias que o próprio cartão LF-100185 propôs. Com o contrato também em 90,
     * adotar essa proposta parava as DUAS purgas (foi o teste do #289,
     * test_the_retention_window_comes_from_config_and_dry_run_deletes_nothing,
     * que o mostrou).
     */
    public function test_the_default_windows_let_the_command_run(): void
    {
        config([
            'academy.contract_id_document_retention_days' => (require base_path('config/academy.php'))['contract_id_document_retention_days'],
            'academy.unconverted_contract_retention_days' => (require base_path('config/academy.php'))['unconverted_contract_retention_days'],
        ]);

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        // A proposta do cartão do BI/CC, com o contrato no defeito.
        config(['academy.contract_id_document_retention_days' => 90]);
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
    }

    /**
     * E a consequência, de ponta a ponta: a entrega cujo BI/CC expirou continua
     * a poder ser refeita — o contrato ainda lá está. É o teste do #289
     * (test_an_expired_delivery_can_no_longer_be_decided...) visto deste lado.
     */
    public function test_an_expired_id_copy_still_leaves_a_contract_to_deliver_against(): void
    {
        config([
            'academy.contract_id_document_retention_days' => 30,
            'academy.unconverted_contract_retention_days' => 90,
        ]);

        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(45));

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $contract->refresh();
        $this->assertNotNull($contract->id_document_purged_at, 'o BI/CC expirou');
        $this->assertNull($contract->contract_purged_at, 'o contrato ainda não');
        $this->assertTrue($contract->acceptsSubmission(), 'o formando tem de poder entregar de novo');
    }

    public function test_the_contract_of_a_trainee_who_never_converted_is_purged_after_the_window(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(120));
        [$minuta, $signed] = [$contract->contract_path, $contract->signed_contract_path];

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        // Os dois ficheiros saem: a minuta é pré-preenchida com os mesmos NIF,
        // CC, morada e IBAN que o assinado.
        Storage::disk('private')->assertMissing($minuta);
        Storage::disk('private')->assertMissing($signed);

        $contract->refresh();
        $this->assertNull($contract->contract_path);
        $this->assertNull($contract->signed_contract_path);
        $this->assertNotNull($contract->contract_purged_at);
        $this->assertSame(AcademyConsultantContract::PURGE_UNCONVERTED, $contract->contract_purge_reason);

        // A linha fica: que houve contrato, que foi entregue, quando.
        $this->assertSame(AcademyConsultantContract::STATUS_SUBMITTED, $contract->status);
        $this->assertNotNull($contract->submitted_at);
    }

    /**
     * Quem foi convertido tem finalidade contratual: o contrato não tem prazo.
     *
     * Dois caminhos, porque são duas guardas diferentes: o contrato validado
     * (validar é converter) e o formando convertido pela via manual de /equipa,
     * cujo contrato pode ter ficado em «submitted» para sempre.
     */
    public function test_the_contract_of_a_converted_trainee_is_never_purged(): void
    {
        $validated = $this->makeTrainee('completed');
        $validatedContract = $this->makeContract($validated, submittedAt: now()->subDays(400), status: AcademyConsultantContract::STATUS_VALIDATED);

        $byRoleChange = $this->makeTrainee('completed');
        $roleChangeContract = $this->makeContract($byRoleChange, submittedAt: now()->subDays(400));

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        foreach ([$validatedContract, $roleChangeContract] as $contract) {
            Storage::disk('private')->assertExists($contract->contract_path);
            Storage::disk('private')->assertExists($contract->signed_contract_path);
            $this->assertNull($contract->fresh()->contract_purged_at);
        }
    }

    /**
     * Validar É converter, mesmo que a linha do formando não o diga: se a
     * conversão tiver falhado a meio (ou o estado do formando tiver sido mexido
     * à mão), um contrato validado continua a ser um contrato com efeitos.
     */
    public function test_a_validated_contract_is_kept_even_if_the_trainee_row_says_otherwise(): void
    {
        $trainee = $this->makeTrainee('in_training');
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400), status: AcademyConsultantContract::STATUS_VALIDATED);

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        Storage::disk('private')->assertExists($contract->signed_contract_path);
        $this->assertNull($contract->fresh()->contract_purged_at);
    }

    /**
     * Não há estado de desistência na Academia (o cartão diz-lo), por isso a
     * janela conta-se da ÚLTIMA coisa que aconteceu no contrato: a rejeição,
     * senão a entrega, senão a geração da minuta.
     */
    public function test_the_window_counts_from_the_last_thing_that_happened_on_the_contract(): void
    {
        $old = $this->makeTrainee();
        $oldContract = $this->makeContract($old, submittedAt: now()->subDays(300), status: AcademyConsultantContract::STATUS_REJECTED, rejectedAt: now()->subDays(120));

        // Entregue há muito, mas rejeitada ONTEM: o processo ainda está vivo.
        $fresh = $this->makeTrainee();
        $freshContract = $this->makeContract($fresh, submittedAt: now()->subDays(300), status: AcademyConsultantContract::STATUS_REJECTED, rejectedAt: now()->subDay());

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        Storage::disk('private')->assertMissing($oldContract->signed_contract_path);
        $this->assertNotNull($oldContract->fresh()->contract_purged_at);

        Storage::disk('private')->assertExists($freshContract->signed_contract_path);
        $this->assertNull($freshContract->fresh()->contract_purged_at);
    }

    /**
     * A2-H1 — o espelho do teste acima, que é onde estava o erro. O submit() não
     * limpa o `rejected_at`; com um COALESCE, uma rejeição antiga ganhava a uma
     * entrega nova e a entrega feita hoje era apagada na corrida dessa noite. A
     * âncora é a data MAIS RECENTE das três.
     */
    public function test_a_redelivery_after_an_old_rejection_is_not_purged(): void
    {
        // Rejeitado há 120 dias, entregue de novo HOJE: vivo.
        $fresh = $this->makeTrainee();
        $freshContract = $this->makeContract($fresh, submittedAt: now(), status: AcademyConsultantContract::STATUS_SUBMITTED, rejectedAt: now()->subDays(120), generatedAt: now()->subDays(200));

        // Rejeitado há 80 dias, entregue de novo há 10: ainda à espera de decisão, vivo.
        $waiting = $this->makeTrainee();
        $waitingContract = $this->makeContract($waiting, submittedAt: now()->subDays(10), status: AcademyConsultantContract::STATUS_SUBMITTED, rejectedAt: now()->subDays(80), generatedAt: now()->subDays(200));

        // Rejeitado há 120 dias, última entrega há 200: aí sim, parado há 120.
        $stale = $this->makeTrainee();
        $staleContract = $this->makeContract($stale, submittedAt: now()->subDays(200), status: AcademyConsultantContract::STATUS_REJECTED, rejectedAt: now()->subDays(120), generatedAt: now()->subDays(250));

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        foreach ([$freshContract, $waitingContract] as $contract) {
            Storage::disk('private')->assertExists($contract->signed_contract_path);
            $this->assertNull($contract->fresh()->contract_purged_at, 'uma entrega recente não pode ser apagada por uma rejeição antiga');
            $this->assertTrue($contract->fresh()->acceptsSubmission());
        }

        $this->assertNotNull($staleContract->fresh()->contract_purged_at);
    }

    /**
     * A2-M1 — um contrato sem data nenhuma: `NULL <= ?` nunca é verdade, e a
     * minuta ficava para sempre sem a varredura (nem o --dry-run) a listar.
     */
    public function test_a_contract_with_no_dates_at_all_is_still_swept(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: null, status: AcademyConsultantContract::STATUS_GENERATED);
        AcademyConsultantContract::whereKey($contract->id)->update(['generated_at' => null, 'submitted_at' => null, 'rejected_at' => null]);

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        Storage::disk('private')->assertMissing($contract->contract_path);
        $this->assertNotNull($contract->fresh()->contract_purged_at);
    }

    /** A minuta gerada e nunca devolvida também caduca — traz os mesmos dados. */
    public function test_a_generated_draft_that_was_never_returned_is_purged_too(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: null, status: AcademyConsultantContract::STATUS_GENERATED, generatedAt: now()->subDays(200));

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        Storage::disk('private')->assertMissing($contract->contract_path);
        $this->assertNotNull($contract->fresh()->contract_purged_at);
    }

    public function test_a_recent_contract_is_left_alone_and_dry_run_deletes_nothing(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(30));

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        Storage::disk('private')->assertExists($contract->signed_contract_path);

        // Fora da janela, mas --dry-run só relata. (A janela do BI/CC desce com
        // ela: o comando recusa-se a correr com a do contrato mais curta.)
        config([
            'academy.contract_id_document_retention_days' => 5,
            'academy.unconverted_contract_retention_days' => 10,
        ]);
        $this->artisan('academy:purge-contract-id-documents', ['--dry-run' => true])->assertExitCode(0);
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        $this->assertNull($contract->fresh()->contract_purged_at);

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        Storage::disk('private')->assertMissing($contract->signed_contract_path);
    }

    /**
     * Mesma regra do #289: uma janela inválida (env vazio, texto, 0, negativo)
     * não pode significar «corre com o defeito» — são documentos de
     * identificação.
     */
    public function test_an_invalid_window_stops_the_command_instead_of_purging_on_the_default(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));

        Log::spy();

        $bad = [0, -1, (int) 'noventa', (int) ''];
        foreach ($bad as $value) {
            config(['academy.unconverted_contract_retention_days' => $value]);

            $this->artisan('academy:purge-contract-id-documents')->assertExitCode(1);

            // Uma janela partida é configuração partida: não se apaga NADA, nem
            // sequer a cópia do BI/CC, que está muito fora do prazo dela.
            Storage::disk('private')->assertExists($contract->signed_contract_path);
            Storage::disk('private')->assertExists($contract->id_document_path);
            $this->assertNull($contract->fresh()->contract_purged_at);
            $this->assertNull($contract->fresh()->id_document_purged_at);

        }

        // E cada recusa fica registada, com as duas janelas e a que está errada.
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'inválida')
                && ($context['invalid'] ?? null) === 'ACADEMY_UNCONVERTED_CONTRACT_RETENTION_DAYS')
            ->times(count($bad));

        config(['academy.unconverted_contract_retention_days' => 90]);
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        Storage::disk('private')->assertMissing($contract->signed_contract_path);
    }

    /**
     * A armadilha do #289, aplicada aqui: marcar a linha sem o ficheiro ter
     * saído do disco é o pior dos dois mundos — o ponteiro desaparece, a varredura
     * nunca mais lhe toca, e o PDF com o NIF e o IBAN fica lá.
     */
    public function test_a_disk_that_refuses_to_delete_never_marks_the_contract_as_purged(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));
        $signed = $contract->signed_contract_path;

        $refuses = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class)->shouldIgnoreMissing();
        $refuses->shouldReceive('delete')->andReturn(false);
        $refuses->shouldReceive('exists')->andReturn(true);
        Storage::set('private', $refuses);
        Log::spy();

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $contract->refresh();
        $this->assertSame($signed, $contract->signed_contract_path, 'o ponteiro não pode desaparecer com o ficheiro no disco');
        $this->assertNull($contract->contract_purged_at);
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'contrato')
                && ($context['contract_id'] ?? null) === $contract->id)
            ->atLeast()->once();
    }

    /** O comando continua a fazer o que já fazia: as duas varreduras numa só corrida. */
    public function test_the_id_document_sweep_still_runs_in_the_same_command(): void
    {
        $trainee = $this->makeTrainee();
        // Entregue há 45 dias: fora da janela dos 30 do BI/CC, dentro da dos 90 do contrato.
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(45));
        $idPath = $contract->id_document_path;

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $contract->refresh();
        Storage::disk('private')->assertMissing($idPath);
        $this->assertSame(AcademyConsultantContract::PURGE_EXPIRED, $contract->id_document_purge_reason);
        // O contrato ainda está dentro do prazo dele.
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        $this->assertNull($contract->contract_purged_at);
    }

    /** Uma segunda corrida não volta a carimbar nem a tropeçar numa linha já expurgada. */
    public function test_a_second_run_leaves_the_already_purged_row_alone(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        $stamp = $contract->fresh()->contract_purged_at;
        $this->assertNotNull($stamp);

        $this->travel(2)->days();
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $this->assertTrue($stamp->equalTo($contract->fresh()->contract_purged_at));
    }

    /**
     * A varredura carrega a lista toda de uma vez. Se, entretanto, o formando
     * entregar de novo, a linha já aponta para OUTRO ficheiro: escrever por cima
     * apagava o ponteiro da entrega nova e deixava-a órfã no disco. Mesma
     * precaução que o #289 pôs no purgeIdDocument().
     */
    public function test_a_purge_over_a_stale_copy_of_the_contract_never_overwrites_a_newer_delivery(): void
    {
        $trainee = $this->makeTrainee();
        $stale = $this->makeContract($trainee, submittedAt: now()->subDays(400));

        // A entrega nova, depois de a varredura ter carregado $stale.
        $newPath = "academy/contracts/{$trainee->id}/assinado-novo.pdf";
        Storage::disk('private')->put($newPath, '%PDF-1.4 entrega nova');
        AcademyConsultantContract::whereKey($stale->id)->update(['signed_contract_path' => $newPath]);

        $purged = app(\App\Services\Academy\AcademyConsultantContractService::class)
            ->purgeContractFiles($stale, AcademyConsultantContract::PURGE_UNCONVERTED);

        $this->assertFalse($purged);

        $fresh = $stale->fresh();
        $this->assertSame($newPath, $fresh->signed_contract_path, 'a entrega nova não pode ficar órfã');
        $this->assertNull($fresh->contract_purged_at);
        Storage::disk('private')->assertExists($newPath);

        // E os FICHEIROS a que a linha ainda aponta também ficam (A2-M2): a
        // minuta não mudou com a entrega nova, e antes era apagada do disco com
        // a linha a continuar a apontar para ela.
        $this->assertSame($stale->contract_path, $fresh->contract_path);
        Storage::disk('private')->assertExists($fresh->contract_path);
    }

    /** O que a Academia e o formando leem: a marca vai nos props, sem caminhos. */
    public function test_the_purge_reaches_the_pages_without_any_path(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $payload = json_encode($contract->fresh()->toArray());
        $this->assertStringContainsString('contract_purged_at', $payload);
        $this->assertStringContainsString(AcademyConsultantContract::PURGE_UNCONVERTED, $payload);
        $this->assertStringNotContainsString('academy/contracts', $payload, 'nenhum caminho do disco pode ir para o frontend');
        $this->assertFalse($contract->fresh()->has_signed_contract);
    }

    /**
     * A2-H2 — o caminho que as duas páginas indicam depois da purga («peça à
     * Academia uma minuta nova») tem de funcionar. A regeneração não limpava a
     * marca: o formando continuava sem poder entregar, e a minuta nova — nome,
     * NIF, CC, morada, IBAN — ficava para sempre, porque a varredura só olha
     * para linhas sem marca.
     */
    public function test_a_new_minuta_after_the_purge_restarts_the_process_and_is_swept_again(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        $this->assertFalse($contract->fresh()->acceptsSubmission(), 'pré-condição: expurgado');

        $service = app(\App\Services\Academy\AcademyConsultantContractService::class);
        $regenerated = $service->generateContract($trainee->fresh());

        $regenerated->refresh();
        Storage::disk('private')->assertExists($regenerated->contract_path);
        $this->assertNull($regenerated->contract_purged_at, 'a marca do ciclo anterior tem de sair');
        $this->assertNull($regenerated->contract_purge_reason);
        $this->assertSame(AcademyConsultantContract::STATUS_GENERATED, $regenerated->status, 'o processo recomeça');
        $this->assertNull($regenerated->submitted_at, 'não há entrega do ciclo novo');
        $this->assertNull($regenerated->id_document_purged_at, 'o aviso do BI/CC era do ciclo anterior');
        $this->assertTrue($regenerated->acceptsSubmission(), 'o formando tem de poder entregar a minuta nova');

        // E a minuta nova não fica para sempre: passada a janela, volta a sair.
        $this->travel(200)->days();
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        Storage::disk('private')->assertMissing($regenerated->contract_path);
        $this->assertNotNull($regenerated->fresh()->contract_purged_at);
    }

    /**
     * A2-H2, pelo caminho real. O generateContract() só é alcançável pelo
     * handleEvaluatedAttempt(), que desistia à primeira linha de contrato que
     * encontrasse — e uma linha expurgada FICA. A «minuta nova» que as duas
     * páginas indicam era, por isso, impossível de produzir: o formando voltava
     * a ser aprovado num teste e não acontecia nada.
     */
    public function test_after_the_purge_passing_a_test_again_produces_a_new_minuta(): void
    {
        [$trainee, $quiz] = $this->makeTraineeWithQuiz();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        $this->assertNotNull($contract->fresh()->contract_purged_at, 'pré-condição: expurgado');

        $attempt = $this->startAttempt($trainee, $quiz);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $this->answers($quiz, true)])
            ->assertRedirect();

        $fresh = $contract->fresh();
        $this->assertNull($fresh->contract_purged_at, 'a marca do ciclo anterior tem de sair');
        $this->assertNotNull($fresh->contract_path, 'tem de haver minuta nova');
        Storage::disk('private')->assertExists($fresh->contract_path);
        $this->assertSame(AcademyConsultantContract::STATUS_GENERATED, $fresh->status);
        $this->assertTrue($fresh->acceptsSubmission(), 'e o formando tem de poder entregá-la');
    }

    /**
     * A ordem errada entre as duas janelas é um erro de POLÍTICA que só diz
     * respeito à purga do contrato: a do BI/CC é segura por si e continua a
     * correr. E a recusa não pode ser muda — a consola de um comando agendado
     * não é lida por ninguém.
     */
    public function test_an_inverted_pair_refuses_only_the_contract_purge_logs_it_and_still_clears_the_id_copy(): void
    {
        config([
            'academy.contract_id_document_retention_days' => 30,
            'academy.unconverted_contract_retention_days' => 5,
        ]);

        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(45));
        $idPath = $contract->id_document_path;
        Log::spy();

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(1);

        $contract->refresh();
        // A varredura do BI/CC correu: a cópia saiu do disco.
        Storage::disk('private')->assertMissing($idPath);
        $this->assertSame(AcademyConsultantContract::PURGE_EXPIRED, $contract->id_document_purge_reason);
        // E o contrato ficou intacto.
        Storage::disk('private')->assertExists($contract->signed_contract_path);
        $this->assertNull($contract->contract_purged_at);

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'janela do contrato')
                && ($context['ACADEMY_UNCONVERTED_CONTRACT_RETENTION_DAYS'] ?? null) === 5
                && ($context['ACADEMY_CONTRACT_ID_RETENTION_DAYS'] ?? null) === 30)
            ->once();
    }

    /**
     * Uma entrega que estava em curso quando a varredura carimbou a linha: o
     * acceptsSubmission() do início do submit() é uma leitura pré-bloqueio, e
     * sem a releitura debaixo do bloqueio a entrega aterrava num contrato já
     * expurgado — o ficheiro ficava no disco e a varredura nunca mais lhe
     * tocava, porque só olha para linhas sem marca.
     */
    public function test_a_delivery_that_lands_on_a_contract_purged_meanwhile_is_refused(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));

        // O modelo que o pedido leu ANTES da varredura.
        $stale = $contract->fresh();

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);
        $this->assertNotNull($contract->fresh()->contract_purged_at);

        $before = Storage::disk('private')->allFiles();

        try {
            app(\App\Services\Academy\AcademyConsultantContractService::class)->submit(
                $stale,
                \Illuminate\Http\UploadedFile::fake()->createWithContent('contrato.pdf', "%PDF-1.4\ntrailer\n%%EOF\n"),
                // PNG a sério: o serviço valida o tipo pelo CONTEÚDO (finfo).
                \Illuminate\Http\UploadedFile::fake()->createWithContent(
                    'bi.png',
                    base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==')
                )
            );
            $this->fail('a entrega tinha de ser recusada');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('já não aceita entregas', $e->getMessage());
        }

        $this->assertSame($before, Storage::disk('private')->allFiles(), 'nenhum ficheiro novo pode ficar no disco');
        $fresh = $contract->fresh();
        $this->assertNull($fresh->signed_contract_path);
        $this->assertNotNull($fresh->contract_purged_at);
    }

    /**
     * A cópia do BI/CC que sobreviva ao ciclo anterior (uma purga do BI/CC que
     * falhou no disco, por exemplo) vai com ele quando a minuta é regenerada: a
     * varredura do BI/CC conta a partir do `submitted_at`, que a regeneração põe
     * a NULL, por isso um ficheiro deixado para trás nunca mais seria alcançado.
     */
    public function test_regenerating_takes_the_id_copy_of_the_dead_cycle_with_it(): void
    {
        [$trainee, $quiz] = $this->makeTraineeWithQuiz();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));
        $idPath = $contract->id_document_path;

        // O estado que a revisão descreve: contrato expurgado, cópia do BI/CC
        // ainda no disco e sem marca (a purga dela falhou).
        AcademyConsultantContract::whereKey($contract->id)->update([
            'contract_path' => null,
            'signed_contract_path' => null,
            'contract_purged_at' => now()->subDay(),
            'contract_purge_reason' => AcademyConsultantContract::PURGE_UNCONVERTED,
            'id_document_purged_at' => null,
            'id_document_purge_reason' => null,
        ]);
        Storage::disk('private')->assertExists($idPath);

        $attempt = $this->startAttempt($trainee, $quiz);
        $this->actingAs($trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $this->answers($quiz, true)])
            ->assertRedirect();

        Storage::disk('private')->assertMissing($idPath);
        $fresh = $contract->fresh();
        $this->assertNull($fresh->id_document_path);
        $this->assertNull($fresh->id_document_mime);
        $this->assertNull($fresh->contract_purged_at);
    }

    /** Controlo: regenerar um contrato NÃO expurgado não mexe na entrega que já existe. */
    public function test_regenerating_a_live_contract_keeps_its_delivery(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(3));

        $service = app(\App\Services\Academy\AcademyConsultantContractService::class);
        $service->generateContract($trainee->fresh());

        $contract->refresh();
        $this->assertSame(AcademyConsultantContract::STATUS_SUBMITTED, $contract->status);
        $this->assertNotNull($contract->submitted_at);
        Storage::disk('private')->assertExists($contract->signed_contract_path);
    }

    /**
     * O beco sem saída do #289, na versão deste cartão: sem contrato no disco
     * não há minuta para assinar. O backend recusa a entrega — e não pode dizer
     * ao formando que o contrato "já foi validado", porque não foi.
     */
    public function test_a_purged_contract_no_longer_accepts_a_new_delivery(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(400));
        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $this->assertFalse($contract->fresh()->acceptsSubmission());

        $response = $this->actingAs($trainee->user)
            ->from(route('academy.trainee.contract'))
            ->post(route('academy.trainee.contract.submit'), [
                'signed_contract' => \Illuminate\Http\UploadedFile::fake()->createWithContent('contrato.pdf', "%PDF-1.4\ntrailer\n%%EOF\n"),
                'id_document' => \Illuminate\Http\UploadedFile::fake()->createWithContent('bi.png', 'png'),
            ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('error');
        $this->assertStringContainsString(
            'minuta nova',
            (string) session('errors')->first('error'),
        );

        $contract->refresh();
        $this->assertNull($contract->signed_contract_path, 'nenhum ficheiro novo pode entrar num contrato expurgado');
        $this->assertNull($contract->contract_path);
    }

    // ------------------------------------------------------------------

    /**
     * O formando com o mundo mínimo de testes da Academia à volta: um módulo
     * ativo do seu perfil com um teste ativo. É o que o traineeCompletedAcademy()
     * olha, e é por aqui que a minuta é gerada.
     *
     * @return array{0: AcademyTrainee, 1: AcademyQuiz}
     */
    private function makeTraineeWithQuiz(): array
    {
        $trainee = $this->makeTrainee();

        AcademyClassEnrollment::create([
            'class_id' => $trainee->class_id,
            'trainee_id' => $trainee->id,
            'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled',
            'attendance_count' => 0,
            'absences_count' => 0,
        ]);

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

        return [$trainee, $quiz];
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

    /** @return array<int, array<string, int>> */
    private function answers(AcademyQuiz $quiz, bool $correct): array
    {
        return $quiz->questions()->with('options')->get()->map(fn ($q) => [
            'question_id' => $q->id,
            'selected_option_id' => $q->options->firstWhere('is_correct', $correct)->id,
        ])->values()->all();
    }

    /**
     * LF-100872 (A17) — a linha com o contrato assinado mas já sem minuta (a
     * minuta saiu do disco por outro caminho) continua a ter o NIF, o CC e o
     * IBAN no PDF assinado: a varredura tem de a apanhar pela coluna do assinado.
     */
    public function test_a_signed_contract_without_its_minuta_is_still_swept(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(120));
        $signed = $contract->signed_contract_path;
        AcademyConsultantContract::whereKey($contract->id)->update(['contract_path' => null]);

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        Storage::disk('private')->assertMissing($signed);
        $fresh = $contract->fresh();
        $this->assertNull($fresh->signed_contract_path);
        $this->assertNotNull($fresh->contract_purged_at);
    }

    /**
     * LF-100872 (A23) — a minuta gerada ONTEM, depois de uma entrega e de uma
     * rejeição antigas, é o processo vivo: a geração conta para «a última coisa
     * que aconteceu» como a entrega e a rejeição.
     */
    public function test_a_minuta_generated_recently_after_an_old_rejection_is_not_purged(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract(
            $trainee,
            submittedAt: now()->subDays(300),
            status: AcademyConsultantContract::STATUS_REJECTED,
            rejectedAt: now()->subDays(120),
            generatedAt: now()->subDay(),
        );

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        Storage::disk('private')->assertExists($contract->contract_path);
        $this->assertNull($contract->fresh()->contract_purged_at);
    }

    /**
     * LF-100872 (A25) — o espelho do teste do assinado: uma minuta NOVA gerada
     * depois de a varredura ter carregado a linha não pode ser apagada nem
     * ficar órfã.
     */
    public function test_a_purge_over_a_stale_copy_never_touches_a_newer_minuta(): void
    {
        $trainee = $this->makeTrainee();
        $stale = $this->makeContract($trainee, submittedAt: now()->subDays(400));

        $newPath = "academy/contracts/{$trainee->id}/minuta-nova.pdf";
        Storage::disk('private')->put($newPath, '%PDF-1.4 minuta nova');
        AcademyConsultantContract::whereKey($stale->id)->update(['contract_path' => $newPath]);

        $purged = app(\App\Services\Academy\AcademyConsultantContractService::class)
            ->purgeContractFiles($stale, AcademyConsultantContract::PURGE_UNCONVERTED);

        $this->assertFalse($purged);
        $fresh = $stale->fresh();
        $this->assertSame($newPath, $fresh->contract_path, 'a minuta nova não pode ficar órfã');
        $this->assertNull($fresh->contract_purged_at);
        Storage::disk('private')->assertExists($newPath);
        Storage::disk('private')->assertExists($fresh->signed_contract_path);
    }

    /**
     * LF-100872 (A27) — sem ficheiro não há tipo de ficheiro: o mime do
     * assinado sai com ele, senão a linha diz que há um PDF que já não existe.
     */
    public function test_the_purge_clears_the_signed_contract_mime(): void
    {
        $trainee = $this->makeTrainee();
        $contract = $this->makeContract($trainee, submittedAt: now()->subDays(120));
        $this->assertSame('application/pdf', $contract->signed_contract_mime);

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $this->assertNull($contract->fresh()->signed_contract_mime);
    }

    /**
     * LF-100872 (A15) — a fronteira da janela do BI/CC: uma entrega feita há
     * EXATAMENTE a janela já está fora dela; um segundo depois do limite, ainda
     * não.
     */
    public function test_the_id_window_includes_its_exact_boundary(): void
    {
        $this->freezeTime();
        $edge = $this->makeContract($this->makeTrainee(), submittedAt: now()->subDays(30));
        $inside = $this->makeContract($this->makeTrainee(), submittedAt: now()->subDays(30)->addSecond());

        $this->artisan('academy:purge-contract-id-documents')->assertExitCode(0);

        $this->assertNull($edge->fresh()->id_document_path, 'exatamente 30 dias: já fora da janela');
        $this->assertNotNull($inside->fresh()->id_document_path, '30 dias menos um segundo: ainda dentro');
    }

    private function makeTrainee(string $status = 'in_training'): AcademyTrainee
    {
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name,
            'email' => $user->email,
            'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor',
            'status' => $status === 'completed' ? 'completed' : 'registered',
        ]);

        $class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'class_id' => $class->id,
            'registration_date' => now()->subMonths(6)->toDateString(),
            'status' => $status,
        ]);
    }

    private function makeContract(
        AcademyTrainee $trainee,
        ?\Illuminate\Support\Carbon $submittedAt = null,
        string $status = AcademyConsultantContract::STATUS_SUBMITTED,
        ?\Illuminate\Support\Carbon $rejectedAt = null,
        ?\Illuminate\Support\Carbon $generatedAt = null,
    ): AcademyConsultantContract {
        $dir = "academy/contracts/{$trainee->id}";

        Storage::disk('private')->put("{$dir}/minuta.pdf", '%PDF-1.4 minuta — NIF 245678913, CC 12345678 9 ZZ0, IBAN PT50…');
        $attributes = [
            'trainee_id' => $trainee->id,
            'status' => $status,
            'contract_path' => "{$dir}/minuta.pdf",
            'generated_at' => $generatedAt ?? $submittedAt ?? now(),
        ];

        if ($submittedAt || $status !== AcademyConsultantContract::STATUS_GENERATED) {
            Storage::disk('private')->put("{$dir}/assinado.pdf", '%PDF-1.4 assinado');
            Storage::disk('private')->put("{$dir}/bi.png", 'png-do-bi');
            $attributes += [
                'signed_contract_path' => "{$dir}/assinado.pdf",
                'signed_contract_mime' => 'application/pdf',
                'id_document_path' => "{$dir}/bi.png",
                'id_document_mime' => 'image/png',
                'submitted_at' => $submittedAt,
            ];
        }

        if ($rejectedAt) {
            $attributes += ['rejected_at' => $rejectedAt, 'rejection_reason' => 'Assinatura ilegível.'];
        }

        return AcademyConsultantContract::create($attributes);
    }
}
