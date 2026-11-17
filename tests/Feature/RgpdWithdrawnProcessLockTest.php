<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\FineExtraction;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalClientReport;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100200 — um processo em «Recusado RGPD» já foi expurgado. Nada pode voltar
 * a meter lá dados do cliente, e o que o expurgo deixou (linhas com
 * `purged_at`) não pode ser apagado em duro por outro caminho.
 *
 * Os endpoints dos Bancos Mutuantes usavam só checkBankManagerAccess() e o
 * âmbito da GC, nunca o estado terminal que o canEditProposal() respeita: depois
 * de o titular retirar o consentimento dava para carregar uma FINE nova — com
 * nome, NIF e taxas — que já nenhum expurgo apanhava.
 */
class RgpdWithdrawnProcessLockTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Endpoints de edição que NÃO escrevem debaixo do bloqueio, e porquê. Cada
     * linha é uma decisão, não um esquecimento.
     */
    private const WRITES_WITHOUT_THE_LOCK = [
        'addProcessNote'       => 'exceção deliberada do canEditProposal: uma nota depois da retirada é o que o produto permite («o cliente quer tentar daqui a 6 meses») — escrito no corpo do PR',
        'deleteDocument'       => 'apaga; não traz dados novos do cliente',
        'showDetail'           => 'leitura',
        'timeline'             => 'LF-100452 (#512): leitura da timeline; o canEditProposal() só decide se a página oferece o upload; a única escrita é markOwnEmailsRead(), que marca como lidos os emails do PRÓPRIO utilizador (read_at: estado da equipa, não dado do titular). Isenção decidida pelo André a 07/10',
        'processBankRecipients' => 'LF-1469 (#575): leitura; só calcula a lista de bancos do processo que o utilizador pode escolher no «Enviar email» (bancos já contactados, com contacto por processo ou que responderam); não escreve. Isenção decidida pelo André a 07/10',
        'quoteLifeInsurance'   => 'simula e devolve o resultado; não escreve no processo',
        'quoteDeedTaxes'       => 'LF-100552 (#697, LF-1163): leitura; calcula o IMT e o Imposto do Selo de uma coluna do mapa com o CreditSimulatorService::deedTaxesQuote() e devolve-os ao ecrã, que só pré-preenche a célula; não escreve no processo (a célula fica gravada pelo guardar do mapa, que tem a sua guarda). Num processo retirado o canEditProposal() já recusa (test_a_withdrawn_process_refuses_the_deed_taxes_quote)',
        'resendDocsRequest'    => 'já recusa pelo rgpdFullyAccepted(), que é falso depois de uma retirada',
        'sendDocsReminder'     => 'sai no rgpdFullyAccepted() antes de qualquer escrita (o consentimento retirado tem rejected_at); se lá chegasse, ESCREVIA — o envio deixa uma linha em proposal_email_logs pelo listener do NotificationSent',
        'finalizeDocsValidation' => 'escreve e a seguir NOTIFICA o cliente: tem a guarda pré-bloqueio, mas não se prende a linha do processo durante o SMTP',
        'updateAssignment'     => 'quem é o responsável — dado da equipa, não do titular',
        'updatePendingSide'    => 'de que lado está a pendência — dado do processo',
        'updatePriority'       => 'prioridade — dado do processo',
        'addAccountHolder'     => 'delega no SecondHolderService::add(), que relê a etapa debaixo do bloqueio e recusa (SecondHolderTest::test_adding_a_titular_to_a_process_withdrawn_mid_request_is_refused)',
        'removeAccountHolder'  => 'delega no SecondHolderService::remove(), que relê o processo debaixo do bloqueio e nunca o tira de uma etapa fechada; apagar o titular não traz dados novos',
        'canWriteToClient'     => 'LF-1459: não é um endpoint, é o predicado de quem pode escrever ao cliente; o envio (ProcessClientEmailController::send) relê o processo com lockForUpdate() e recusa pelo outgoingSendRefusal() antes de gravar (ProcessClientEmailTest::test_closed_or_unconsented_process_refuses_…)',
        'sendPropertyDocsRequest' => 'LF-1460: recusa pelo PropertyDocumentRequestService::requestRefusal() (rgpdWithdrawn() e RGPD por assinar) antes de qualquer escrita, e o dispatch() volta a perguntar; o email/WhatsApp não se mandam com a linha do processo presa (como o resendDocsRequest)',
        'sendPropertyDocsReminder' => 'LF-1460: sai no remindRefusal() (as mesmas guardas do pedido, retirada incluída) antes de qualquer escrita, e o sendReminder() volta a perguntar; como o sendDocsReminder, não se prende a linha durante o SMTP',
        'advanceStaffCompletedDocs' =>'delega no FundingDocumentRequestService::advanceWithoutClientSubmission(), que relê o processo com lockForUpdate() e só escreve em «Documentos requisitados» (a retirada deixa-o em «Recusado RGPD»); o email/WhatsApp saem depois do commit, fora do bloqueio (DocsAdvanceWithoutClientSubmissionTest::test_a_withdrawal_landing_mid_request_writes_nothing)',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        Storage::fake('private');
        Storage::fake('public');
        Mail::fake();
        config(['services.fine.enabled' => true]);
    }

    public function test_a_withdrawn_process_refuses_a_new_fine_upload(): void
    {
        $manager = $this->makeUser('CreditManager');
        $proposal = $this->makeProcess('Recusado RGPD');

        $this->actingAs($manager)
            ->post(route('process.fines.upload', $proposal->id), [
                'bank_name' => 'BPI',
                'file'      => UploadedFile::fake()->create('FINE Joana Martins.pdf', 50, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles(), 'nenhum PDF pode entrar no disco');
    }

    /**
     * A recusa tem de DIZER porquê. Todos os 403 eram reescritos para a genérica
     * «Não tem permissão para aceder a este recurso» (bootstrap/app.php), o que
     * tornava cada guarda do LF-100200 indistinguível de um problema de
     * permissões — e a escolha das palavras inútil.
     */
    public function test_the_refusal_says_why_instead_of_a_generic_permissions_error(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        // LF-100600: «retirou» só com assinatura + retirada.
        \Illuminate\Support\Facades\DB::table('proposal_rgpd_consents')->insert([
            'proposal_id' => $proposal->id, 'client_email' => 'c@x.test', 'token' => 'tok-lock-1',
            'signed_at' => now()->subHour(), 'rejected_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $user = $this->makeUser('CreditManager');

        $this->actingAs($user)
            ->withHeader('Accept', 'application/json')
            ->post(route('process.fines.upload', $proposal->id), [
                'bank_name' => 'BPI',
                'file'      => UploadedFile::fake()->create('FINE.pdf', 20, 'application/pdf'),
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.');

        // E na página de erro, para quem lá chega pelo browser.
        $this->actingAs($user)
            ->post(route('process.fines.upload', $proposal->id), [
                'bank_name' => 'BPI',
                'file'      => UploadedFile::fake()->create('FINE.pdf', 20, 'application/pdf'),
            ])
            ->assertForbidden()
            ->assertSee('retirou o consentimento RGPD', false);
    }

    /** LF-100600: o mesmo 403 diz «expirou ou não foi dado» num processo que nunca assinou. */
    public function test_the_refusal_for_an_expired_process_does_not_say_withdrew(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        \Illuminate\Support\Facades\DB::table('proposal_rgpd_consents')->insert([
            'proposal_id' => $proposal->id, 'client_email' => 'c@x.test', 'token' => 'tok-lock-2',
            'signed_at' => null, 'rejected_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->makeUser('CreditManager'))
            ->withHeader('Accept', 'application/json')
            ->post(route('process.fines.upload', $proposal->id), [
                'bank_name' => 'BPI',
                'file'      => UploadedFile::fake()->create('FINE.pdf', 20, 'application/pdf'),
            ])
            ->assertForbidden()
            ->assertJsonPath('message', Proposal::RGPD_CLOSED_REFUSAL_NOT_GIVEN);
    }

    public function test_the_mida_refusal_whitelist_accepts_the_not_given_and_write_texts(): void
    {
        foreach ([Proposal::RGPD_CLOSED_REFUSAL_NOT_GIVEN, Proposal::RGPD_CLOSED_REFUSAL_WITHDRAWN, Proposal::RGPD_WRITE_REFUSAL_WITHDRAWN, Proposal::RGPD_WRITE_REFUSAL_NOT_GIVEN] as $t) {
            $this->assertTrue(\App\Services\Mida\MidaToolRegistry::isShareableRefusal($t), $t);
        }
        $this->assertFalse(\App\Services\Mida\MidaToolRegistry::isShareableRefusal('qualquer outra coisa'));
    }

    /**
     * A regra, ao nível da CLASSE e não de uma exceção em particular: uma recusa
     * que NÃO adere continua a mostrar a genérica.
     *
     * É o teste que faltava. O do `spatie` abaixo prende um tipo de exceção; não
     * prova nada sobre os `abort(403, …)` da própria aplicação — e era por aí que
     * o inglês chegava a um ecrã pt-PT antes do LF-100226 (hoje estão em pt-PT,
     * com um teste-guarda). Aqui usa-se exatamente a forma que esses têm, com
     * um texto em inglês sintético para provar que não passa.
     */
    public function test_a_refusal_that_does_not_opt_in_keeps_the_generic_message(): void
    {
        \Illuminate\Support\Facades\Route::get('/__teste-403-sem-adesao', function () {
            // A forma literal das chamadas em app/ (texto inglês sintético, LF-100226).
            abort(403, 'Only financial role can mark commissions as paid');
        })->middleware('web');

        $response = $this->actingAs($this->makeUser('Consultant'))
            ->withHeader('Accept', 'application/json')
            ->get('/__teste-403-sem-adesao')
            ->assertForbidden();

        $response->assertJsonPath('message', 'Não tem permissão para aceder a este recurso.');
        $this->assertStringNotContainsString(
            'Only financial role',
            $response->getContent(),
            'uma mensagem em inglês não pode chegar a um ecrã pt-PT só por estar num abort(403, …)',
        );
    }

    /** E a adesão é o que a deixa passar — a mesma recusa, agora marcada. */
    public function test_a_refusal_that_opts_in_shows_its_own_message(): void
    {
        \Illuminate\Support\Facades\Route::get('/__teste-403-com-adesao', function () {
            abort(403, 'Uma razão escrita para ser lida.', ['X-Refusal-Reason' => '1']);
        })->middleware('web');

        $this->actingAs($this->makeUser('Consultant'))
            ->withHeader('Accept', 'application/json')
            ->get('/__teste-403-com-adesao')
            ->assertForbidden()
            ->assertJsonPath('message', 'Uma razão escrita para ser lida.');
    }

    /**
     * Mas só as NOSSAS recusas. O handler apanha todos os 403, incluindo os das
     * bibliotecas: sem distinguir, a recusa do middleware `role:` do
     * spatie/laravel-permission passava a responder em INGLÊS numa página
     * pt-PT. Essas ficam com a genérica.
     */
    public function test_a_vendor_refusal_keeps_the_generic_portuguese_message(): void
    {
        \Illuminate\Support\Facades\Route::get('/__teste-403-vendor', function () {
            throw \Spatie\Permission\Exceptions\UnauthorizedException::forRoles(['CreditManager']);
        })->middleware('web');

        $this->actingAs($this->makeUser('Consultant'))
            ->withHeader('Accept', 'application/json')
            ->get('/__teste-403-vendor')
            ->assertForbidden()
            ->assertJsonPath('message', 'Não tem permissão para aceder a este recurso.');
    }

    /** E um 403 sem mensagem própria continua a mostrar a genérica. */
    public function test_a_refusal_without_its_own_message_keeps_the_generic_one(): void
    {
        $proposal = $this->makeProcess('Simulação banco');

        $this->actingAs($this->makeUser('Consultant'))
            ->withHeader('Accept', 'application/json')
            ->patch(route('process.update-funding-details', $proposal->id), [
                'financing_type' => 'Nova Aquisição',
            ])
            ->assertForbidden();
    }

    /** O controlo: o mesmo pedido num processo vivo passa — o 403 acima é do estado, não do pedido. */
    public function test_the_same_upload_on_a_live_process_still_works(): void
    {
        $manager = $this->makeUser('CreditManager');
        $proposal = $this->makeProcess('Simulação banco');

        $this->actingAs($manager)
            ->post(route('process.fines.upload', $proposal->id), [
                'bank_name' => 'BPI',
                'file'      => UploadedFile::fake()->create('FINE.pdf', 50, 'application/pdf'),
            ])
            ->assertRedirect();

        $this->assertSame(1, BankFine::where('proposal_id', $proposal->id)->count());
    }

    public function test_a_withdrawn_process_refuses_to_analyse_a_fine(): void
    {
        $this->mock(FineExtractionService::class, function ($mock) {
            $mock->shouldReceive('extractFromPdf')->never();
        });

        $proposal = $this->makeProcess('Recusado RGPD');

        $this->actingAs($this->makeUser('CreditManager'))
            ->withHeader('Accept', 'application/json')
            ->post(route('process.analyze-fine', $proposal->id), [
                'fine'      => UploadedFile::fake()->create('FINE Joana Martins.pdf', 50, 'application/pdf'),
                'bank_name' => 'BPI',
            ])
            ->assertForbidden();

        $this->assertSame(0, FineExtraction::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_withdrawn_process_refuses_to_submit_an_analysed_fine(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $extraction = $this->plantCompletedExtraction($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->postJson(route('process.fines.submit-analysed', $proposal->id), [
                'extraction_id' => $extraction->id,
                'bank_name'     => 'BPI',
            ])
            ->assertForbidden();

        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
    }

    /**
     * O relatório ao cliente é o texto mais sensível do processo (LF-1158): o
     * expurgo apaga-o, e reescrevê-lo — à mão, pela Mida, ou anexando outra
     * simulação de seguro — voltava a pô-lo lá, fora de qualquer expurgo.
     */
    public function test_a_withdrawn_process_refuses_to_rewrite_the_client_report(): void
    {
        [$proposal, $report] = $this->makeWithdrawnProcessWithPurgedReport();

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.client-report.save', $proposal->id), [
                'body'   => 'A Joana Martins está desempregada desde março.',
                'action' => 'draft',
            ])
            ->assertForbidden();

        $this->assertSame('Removido', $report->fresh()->body);
    }

    public function test_a_withdrawn_process_refuses_a_new_insurance_simulation_for_the_report(): void
    {
        [$proposal, $report] = $this->makeWithdrawnProcessWithPurgedReport();

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.client-report.insurance.upload', $proposal->id), [
                'file' => UploadedFile::fake()->create('Simulacao Joana.pdf', 50, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertNull($report->fresh()->insurance_pdf_path);
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_withdrawn_process_refuses_to_generate_the_ai_draft_of_the_report(): void
    {
        [$proposal, $report] = $this->makeWithdrawnProcessWithPurgedReport();

        $this->actingAs($this->makeUser('CreditManager'))
            ->postJson(route('process.client-report.ai-draft', $proposal->id), [])
            ->assertForbidden();

        $this->assertNull($report->fresh()->ai_draft);
    }

    /**
     * Achado da validação do #291: o expurgo apaga os rascunhos da nota aos
     * bancos (deleteBankSendDrafts), mas nada impedia que um modal deixado
     * aberto voltasse a gravar um — com o texto da GC sobre o cliente, num
     * processo dado como erradicado, e desta vez sem expurgo nenhum à frente.
     */
    public function test_a_withdrawn_process_refuses_to_save_the_bank_send_draft(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.bank-send-draft', $proposal->id), [
                'note'       => 'A Joana Martins está desempregada desde março; seguem os recibos.',
                'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            ])
            ->assertForbidden();

        $this->assertSame(0, \App\Models\BankSendDraft::where('proposal_id', $proposal->id)->count());
    }

    /**
     * A1-H2 — os dois irmãos do rascunho: o envio imediato e o agendado. Ambos
     * exigem uma nota livre sobre o cliente (5000 caracteres), e o imediato
     * ainda aceita anexos à mão, escritos na mesma pasta que o
     * purgeBankEmailAttachments() existe para esvaziar.
     */
    public function test_a_withdrawn_process_refuses_to_send_documents_to_the_banks(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $payload = [
            'note'       => 'A Joana Martins está desempregada desde março; seguem os recibos.',
            'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
        ];

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.send-documents-to-banks', $proposal->id), $payload + [
                'attachments' => [UploadedFile::fake()->create('Recibo Joana.pdf', 40, 'application/pdf')],
            ])
            ->assertForbidden();

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.schedule-bank-send', $proposal->id), $payload + [
                'scheduled_at' => now()->addDay()->toDateTimeString(),
            ])
            ->assertForbidden();

        $this->assertSame(0, \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles(), 'nenhum anexo pode entrar no disco');
    }

    /** Controlo: num processo vivo os mesmos pedidos não são recusados pelo estado. */
    public function test_the_same_bank_sends_are_not_state_blocked_on_a_live_process(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $payload = [
            'note'       => 'Seguem os documentos.',
            'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
        ];

        $scheduled = $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.schedule-bank-send', $proposal->id), $payload + [
                'scheduled_at' => now()->addDay()->toDateTimeString(),
            ]);

        $this->assertNotSame(403, $scheduled->status(), 'o 403 do teste acima tem de vir do estado, não do pedido');
        $this->assertSame(1, \App\Models\ScheduledBankSend::where('proposal_id', $proposal->id)->count());
    }

    /**
     * A1-L2 — a segunda metade da verificação («a pasta saiu MESMO do disco»)
     * não estava presa por teste nenhum: trocá-la por `if (! $deleted)` deixava
     * a suite verde, porque o mock só exercitava a primeira metade. Aqui o disco
     * MENTE — diz que apagou e a pasta continua lá.
     */
    public function test_a_disk_that_claims_success_but_keeps_the_directory_is_logged_as_an_error(): void
    {
        $proposal = $this->makeProcess('Simulação banco');

        $lying = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class)->shouldIgnoreMissing();
        $lying->shouldReceive('deleteDirectory')->andReturn(true);
        $lying->shouldReceive('directoryMissing')->andReturn(false);
        Storage::set('private', $lying);
        Log::spy();

        ProcessManagementController::purgeBankEmailAttachments($proposal);
        ProcessManagementController::purgeClientReportInsurance($proposal);

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'anexos')
                && ($context['proposal_id'] ?? null) === $proposal->id)
            ->once();
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'simulação de seguro')
                && ($context['proposal_id'] ?? null) === $proposal->id)
            ->once();
    }

    /**
     * A1-H1 visto do lado dos DADOS HISTÓRICOS. O expurgo deste PR apaga o
     * token do link público — mas todos os processos retirados ANTES dele
     * continuam com o token no email do cliente. Para esses, a única coisa entre
     * o link e o disco é a guarda do DocumentUploadController. (Sem este teste a
     * guarda estava por defender: o teste da retirada completa passa com ela
     * removida, porque o próprio expurgo já tira o token.)
     */
    public function test_a_withdrawn_process_that_still_has_its_token_refuses_the_public_link(): void
    {
        $withdrawn = $this->makeProcess('Recusado RGPD');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $withdrawn->id)->update(['docs_request_token' => 'tok-antigo-1']);

        $this->get(route('public.docs.show', 'tok-antigo-1'))->assertNotFound();
        $this->post(route('public.docs.upload', 'tok-antigo-1'), [
            'file' => UploadedFile::fake()->create('CC Joana Martins.pdf', 40, 'application/pdf'),
        ])->assertNotFound();
        $this->post(route('public.docs.submit', 'tok-antigo-1'))->assertNotFound();

        $this->assertSame([], Storage::disk('private')->allFiles(), 'nenhum ficheiro pode entrar pelo link antigo');
    }

    /**
     * O GÉMEO por guardar do link dos documentos (revisão de 11/09): a página
     * pública da escolha do banco. O `viewFine()` não tinha guarda nenhuma, e
     * num processo retirado ANTES deste PR — o expurgo antigo não apagava o
     * token nem tocava nas FINEs — o link servia o PDF com o nome, o NIF e as
     * taxas a quem tivesse o URL. Sem autenticação. Um teste por porta, para
     * cada guarda ficar presa pela sua.
     */
    public function test_a_withdrawn_process_refuses_the_public_bank_choice_page(): void
    {
        [$proposal] = $this->makeWithdrawnProcessWithBankChoiceLink();

        $this->get(route('public.bank-choice.show', 'btok-antigo-1'))->assertNotFound();
    }

    public function test_a_withdrawn_process_does_not_serve_the_fine_pdf_through_the_public_link(): void
    {
        [$proposal, $fine] = $this->makeWithdrawnProcessWithBankChoiceLink();

        $pdf = $this->get(route('public.bank-choice.fine', ['token' => 'btok-antigo-1', 'fineId' => $fine->id]));

        $pdf->assertNotFound();
        // 404 não é uma resposta em streaming: o corpo é a página de erro, e o
        // que interessa é que os bytes da FINE não estão lá.
        $this->assertStringNotContainsString('245678913', $pdf->getContent(), 'o NIF não pode sair nos bytes');
        $this->assertStringNotContainsString('%PDF', $pdf->getContent());
    }

    public function test_a_withdrawn_process_refuses_the_public_bank_choice_confirmation(): void
    {
        [$proposal] = $this->makeWithdrawnProcessWithBankChoiceLink();

        $this->post(route('public.bank-choice.choose', 'btok-antigo-1'), ['bank_name' => 'BPI'])->assertNotFound();

        $row = \Illuminate\Support\Facades\DB::table('proposals')->find($proposal->id);
        $this->assertNull($row->selected_bank_name);
        $this->assertNull($row->bank_selected_confirmed_ip, 'o IP do titular não pode voltar a ser gravado');
    }

    /** @return array{0: Proposal, 1: BankFine} */
    private function makeWithdrawnProcessWithBankChoiceLink(): array
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['bank_choice_token' => 'btok-antigo-1']);
        $this->plantPublishableScenario($proposal);

        return [$proposal, $this->plantFineWithClientData($proposal)];
    }

    /**
     * Um cenário publicável com um banco escolhível. Sem isto o choose() recusa
     * a escolha ANTES de chegar à escrita («escolhe um dos bancos apresentados»)
     * e um teste de corrida passaria sem provar nada — foi o que uma mutação
     * mostrou.
     */
    private function plantPublishableScenario(Proposal $proposal): void
    {
        \App\Models\FundingSimulationMap::create([
            'proposal_id'    => $proposal->id,
            'scenario_index' => 0,
            'scenario_name'  => 'Cenário 1',
            'bank_name'      => 'BPI',
            'prestacao'      => '750,00€',
            'duracao'        => '30',
            'seguro_vida'    => '40,00€',
            'multirriscos'   => '20,00€',
        ]);
    }

    /**
     * Uma FINE EXPURGADA não se serve pelo link público, mesmo num processo
     * vivo e com um token válido — é aí que se vê que a guarda é a marca da
     * linha e não a etapa. (Uma purga que falhe a apagar o ficheiro, ou uma
     * linha marcada antes de o disco responder, deixava o PDF a sair.)
     */
    public function test_a_purged_fine_is_not_served_through_the_public_link(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['bank_choice_token' => 'btok-vivo-3']);
        $fine = $this->plantFineWithClientData($proposal);
        $fine->update(['purged_at' => now()]);

        $pdf = $this->get(route('public.bank-choice.fine', ['token' => 'btok-vivo-3', 'fineId' => $fine->id]));

        $pdf->assertNotFound();
        $this->assertStringNotContainsString('245678913', $pdf->getContent(), 'o NIF não pode sair nos bytes');
        $this->assertStringNotContainsString('%PDF', $pdf->getContent());
    }

    /** E o mesmo pela rota autenticada da equipa. */
    public function test_a_purged_fine_is_not_served_to_staff_either(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $fine = $this->plantFineWithClientData($proposal);
        $fine->update(['purged_at' => now()]);

        $response = $this->actingAs($this->makeUser('CreditManager'))
            ->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]));

        $response->assertNotFound();
        $this->assertStringNotContainsString('245678913', $response->getContent());
    }

    /**
     * O reopenBankChoice não limpa apenas: escreve uma linha de histórico a
     * NOMEAR o banco que o cliente escolheu — um registo novo da escolha dele,
     * criado depois de o processo ter sido erradicado a pedido do próprio.
     */
    public function test_a_withdrawn_process_refuses_to_reopen_the_bank_choice(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update([
            'selected_bank_name' => 'BPI',
            'bank_selected_at'   => now()->subDay(),
        ]);
        $historyBefore = \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->count();

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.bank-choice.reopen', $proposal->id))
            ->assertForbidden();

        $row = \Illuminate\Support\Facades\DB::table('proposals')->find($proposal->id);
        $this->assertSame('BPI', $row->selected_bank_name);
        $this->assertSame(
            $historyBefore,
            \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->count(),
            'nenhuma linha de histórico nova pode nomear o banco que o cliente escolheu',
        );
    }

    /**
     * E a guarda de cima é uma leitura PRÉ-bloqueio: se a retirada terminar
     * entre ela e a escrita, a linha de histórico com o nome do banco passava
     * à mesma. A escrita tem de reler a etapa debaixo do bloqueio da linha.
     */
    public function test_a_withdrawal_that_lands_mid_request_still_stops_the_reopen_history(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update([
            'selected_bank_name' => 'BPI',
            'bank_selected_at'   => now()->subDay(),
        ]);
        $historyBefore = \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->count();

        $this->withdrawRightAfterTheControllerReads($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.bank-choice.reopen', $proposal->id))
            ->assertForbidden();

        $this->assertSame(
            $historyBefore,
            \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->count(),
            'a retirada aterrou a meio do pedido: nenhuma linha nova pode nomear o banco do cliente',
        );
        $this->assertSame(
            'BPI',
            \Illuminate\Support\Facades\DB::table('proposals')->find($proposal->id)->selected_bank_name,
            'a transação tem de reverter inteira — nem o histórico nem a limpeza',
        );
    }

    /** Controlo vivo: sem retirada nenhuma, o reabrir faz mesmo o seu trabalho. */
    public function test_reopening_the_bank_choice_of_a_live_process_still_works(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update([
            'selected_bank_name' => 'BPI',
            'bank_selected_at'   => now()->subDay(),
        ]);
        $historyBefore = \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->count();

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.bank-choice.reopen', $proposal->id))
            ->assertRedirect();

        $this->assertNull(\Illuminate\Support\Facades\DB::table('proposals')->find($proposal->id)->selected_bank_name);
        $this->assertSame(
            $historyBefore + 1,
            \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->count(),
        );
    }

    /** Controlo: num processo vivo o mesmo link abre e serve a FINE — o 404 acima é do estado. */
    public function test_the_public_bank_choice_link_of_a_live_process_still_serves_the_fine(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['bank_choice_token' => 'btok-vivo-1']);
        $fine = $this->plantFineWithClientData($proposal);
        // LF-100480: só se serve a FINE de um banco que o Mapa oferece.
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['bank_choice_scenario_index' => 0]);
        \App\Models\FundingSimulationMap::create([
            'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1', 'scenario_type' => 'variavel_6m',
            'bank_name' => 'BPI', 'prestacao' => '350,00€', 'duracao' => '30', 'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
        ]);

        $this->get(route('public.bank-choice.show', 'btok-vivo-1'))->assertOk();

        $pdf = $this->get(route('public.bank-choice.fine', ['token' => 'btok-vivo-1', 'fineId' => $fine->id]));
        $pdf->assertOk();
        $this->assertStringContainsString('245678913', $pdf->streamedContent(), 'o controlo tem de servir mesmo o PDF');
    }

    /** E a corrida: a retirada termina entre a leitura do processo e a gravação da escolha. */
    public function test_a_withdrawal_that_lands_before_the_bank_choice_is_written_writes_nothing(): void
    {
        $proposal = $this->makeLiveProcessWithBankChoiceLink();
        $this->withdrawRightAfterTheControllerReads($proposal, \App\Http\Controllers\BankChoiceController::class);

        $this->post(route('public.bank-choice.choose', 'btok-vivo-2'), ['bank_name' => 'BPI']);

        $row = \Illuminate\Support\Facades\DB::table('proposals')->find($proposal->id);
        $this->assertNull($row->selected_bank_name);
        $this->assertNull($row->bank_selected_confirmed_ip);
        // A etapa é a que a retirada deixou; o que não pode é ter avançado.
        $this->assertNotSame('Banco Selecionado', $row->stage);
    }

    /**
     * Controlo do teste acima, e é ele que o torna verdadeiro: no mesmo processo
     * vivo, sem retirada nenhuma, a escolha É gravada. Sem este controlo, um
     * choose() recusado por qualquer outra razão faria o teste da corrida passar
     * sozinho.
     */
    public function test_the_bank_choice_of_a_live_process_is_recorded(): void
    {
        $proposal = $this->makeLiveProcessWithBankChoiceLink();

        $this->post(route('public.bank-choice.choose', 'btok-vivo-2'), ['bank_name' => 'BPI'])
            ->assertSessionHasNoErrors();

        $row = \Illuminate\Support\Facades\DB::table('proposals')->find($proposal->id);
        $this->assertSame('BPI', $row->selected_bank_name);
        $this->assertNotNull($row->bank_selected_confirmed_ip);
        $this->assertSame('Banco Selecionado', $row->stage);
    }

    private function makeLiveProcessWithBankChoiceLink(): Proposal
    {
        $proposal = $this->makeProcess('Simulação banco');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['bank_choice_token' => 'btok-vivo-2']);
        $this->plantPublishableScenario($proposal);
        // LF-100234 (main): um banco sem FINE deixou de ser uma opção selecionável.
        BankFine::create(['proposal_id' => $proposal->id, 'bank_name' => 'BPI', 'path' => "fines/{$proposal->id}/fine-bpi.pdf"]);

        return $proposal;
    }

    /** Uma FINE com os dados do cliente nos bytes, como as que ficaram em produção. */
    private function plantFineWithClientData(Proposal $proposal): BankFine
    {
        $path = "fines/{$proposal->id}/fine-joana.pdf";
        Storage::disk('private')->put($path, '%PDF-1.4 FINE BPI — Joana Martins, NIF 245678913, spread 0,9%');

        return BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'scenario_type' => 'variavel_6m',
            'path'          => $path,
            'original_name' => 'FINE BPI - Joana Martins.pdf',
        ]);
    }

    /** Controlo: o mesmo link num processo vivo abre — o 404 acima é do estado. */
    public function test_the_public_link_of_a_live_process_still_opens(): void
    {
        $live = $this->makeProcess('Documentos requisitados');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $live->id)->update([
            'docs_request_token'         => 'tok-vivo-1',
            'rgpd_consent_flow_exempt'   => true,
        ]);

        $this->get(route('public.docs.show', 'tok-vivo-1'))->assertOk();
    }

    /** Controlo: num processo vivo o mesmo rascunho grava-se. */
    public function test_the_same_draft_on_a_live_process_is_still_saved(): void
    {
        $proposal = $this->makeProcess('Simulação banco');

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.bank-send-draft', $proposal->id), [
                'note'       => 'Seguem os documentos.',
                'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            ])
            ->assertRedirect();

        $this->assertSame(1, \App\Models\BankSendDraft::where('proposal_id', $proposal->id)->count());
    }

    public function test_a_withdrawn_process_refuses_to_reassign_a_fines_bank(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'path'          => null,
            'original_name' => 'Removido',
            'purged_at'     => now(),
        ]);

        $this->actingAs($this->makeUser('CreditManager'))
            ->patch(route('process.fines.assign-bank', [$proposal->id, $fine->id]), ['scenario_type' => 'fixa'])
            ->assertForbidden();

        $this->assertNull($fine->fresh()->scenario_type);
    }

    /**
     * A1-M4 — o assignFineBank só tinha o portão de papéis: a FINE era procurada
     * dentro do processo do URL (o que trava um id de FINE de outro processo),
     * mas nada travava um id de PROCESSO de outra equipa. Uma Gestora de Crédito
     * fora do âmbito corrigia o banco de uma FINE de qualquer processo.
     */
    public function test_a_credit_team_manager_cannot_reassign_a_fine_outside_her_processes(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'path'          => "fines/{$proposal->id}/x.pdf",
            'original_name' => 'FINE.pdf',
        ]);

        $this->actingAs($this->makeUser('CreditTeamManager'))
            ->patch(route('process.fines.assign-bank', [$proposal->id, $fine->id]), ['scenario_type' => 'fixa'])
            ->assertForbidden();

        $this->assertNull($fine->fresh()->scenario_type);
    }

    /**
     * Uma FINE expurgada é o rasto de auditoria de que o banco apresentou uma
     * oferta e que ela foi apagada por RGPD. Apagar a linha desfaz esse rasto.
     */
    public function test_a_purged_fine_row_cannot_be_hard_deleted(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'path'          => null,
            'original_name' => 'Removido',
            'purged_at'     => now(),
        ]);

        $this->actingAs($this->makeUser('CreditManager'))
            ->delete(route('process.fines.delete', $fine->id))
            ->assertNotFound();

        $this->assertNotNull(BankFine::find($fine->id), 'a linha expurgada tem de ficar');
    }

    /**
     * ...mas uma FINE que entrou num processo já retirado ANTES desta correção
     * (e que nenhum expurgo apanhou) tem de continuar a poder ser apagada.
     */
    public function test_a_fine_that_slipped_into_a_withdrawn_process_can_still_be_removed(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $path = "fines/{$proposal->id}/tardia.pdf";
        Storage::disk('private')->put($path, '%PDF-1.4 FINE Joana Martins NIF 245678913');
        $fine = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'path'          => $path,
            'original_name' => 'FINE Joana Martins.pdf',
        ]);

        $this->actingAs($this->makeUser('CreditManager'))
            ->delete(route('process.fines.delete', $fine->id))
            ->assertRedirect();

        $this->assertNull(BankFine::find($fine->id));
        Storage::disk('private')->assertMissing($path);
    }

    /**
     * submitAnalysedFine substitui a FINE anterior do mesmo banco e cenário,
     * apagando-a em duro. Uma linha expurgada não é «a FINE anterior»: é o
     * registo de uma que já foi apagada, e fica.
     */
    public function test_submitting_an_analysed_fine_leaves_purged_rows_of_the_same_bank_alone(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $purged = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'scenario_type' => 'variavel_6m',
            'path'          => null,
            'original_name' => 'Removido',
            'purged_at'     => now()->subMonth(),
        ]);
        $extraction = $this->plantCompletedExtraction($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->postJson(route('process.fines.submit-analysed', $proposal->id), [
                'extraction_id' => $extraction->id,
                'bank_name'     => 'BPI',
                'scenario_type' => 'variavel_6m',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull(BankFine::find($purged->id), 'a linha expurgada não pode ser apagada pela substituição');
        $this->assertSame(2, BankFine::where('proposal_id', $proposal->id)->count());
    }

    /** Controlo do teste acima: a FINE anterior VIVA do mesmo banco e cenário continua a ser substituída. */
    public function test_submitting_an_analysed_fine_still_replaces_the_live_one(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $old = BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'scenario_type' => 'variavel_6m',
            'path'          => "fines/{$proposal->id}/antiga.pdf",
            'original_name' => 'FINE antiga.pdf',
        ]);
        Storage::disk('private')->put($old->path, '%PDF-1.4');
        $extraction = $this->plantCompletedExtraction($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->postJson(route('process.fines.submit-analysed', $proposal->id), [
                'extraction_id' => $extraction->id,
                'bank_name'     => 'BPI',
                'scenario_type' => 'variavel_6m',
                // LF-100380: substituir é uma escolha explícita da GC.
                'fine_action'     => 'replace',
                'replace_fine_id' => $old->id,
            ])
            ->assertOk();

        $this->assertNull(BankFine::find($old->id));
    }

    /**
     * Os discos locais têm `throw => false`: um deleteDirectory que falha
     * devolve `false` sem lançar. O purgeFines() do #291 já olha para isso; os
     * dois irmãos não olhavam, e um expurgo falhado era mudo.
     */
    public function test_a_failed_delete_of_the_bank_email_attachments_is_logged_as_an_error(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $this->refusingPrivateDisk();
        Log::spy();

        ProcessManagementController::purgeBankEmailAttachments($proposal);

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'anexos')
                && ($context['proposal_id'] ?? null) === $proposal->id)
            ->once();
    }

    public function test_a_failed_delete_of_the_client_report_insurance_is_logged_as_an_error(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $this->refusingPrivateDisk();
        Log::spy();

        ProcessManagementController::purgeClientReportInsurance($proposal);

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'simulação de seguro')
                && ($context['proposal_id'] ?? null) === $proposal->id)
            ->once();
    }

    /** Controlo: um apagamento bem-sucedido não grita. */
    public function test_a_successful_sibling_purge_logs_no_error(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        Storage::disk('private')->put("bank-attachments/{$proposal->id}/cc.pdf", '%PDF');
        Log::spy();

        ProcessManagementController::purgeBankEmailAttachments($proposal);
        ProcessManagementController::purgeClientReportInsurance($proposal);

        Log::shouldNotHaveReceived('error');
        Storage::disk('private')->assertMissing("bank-attachments/{$proposal->id}/cc.pdf");
    }

    /** @return array{0: Proposal, 1: ProposalClientReport} */
    private function makeWithdrawnProcessWithPurgedReport(): array
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $report = ProposalClientReport::create([
            'proposal_id' => $proposal->id,
            'body'        => 'Removido',
            'status'      => 'draft',
            'purged_at'   => now(),
        ]);

        return [$proposal, $report];
    }

    // ------------------------------------------------------------------
    // A corrida (revisão de 11/09): o pedido lê o processo VIVO, a guarda do
    // início passa, e a retirada termina antes de o pedido escrever. O
    // withdraw() é uma transação que expurga primeiro e só no fim põe a etapa
    // em «Recusado RGPD»: uma linha escrita depois disso nasce sem purged_at,
    // num processo erradicado. A escrita tem de reler a etapa debaixo do
    // bloqueio da linha do processo.
    // ------------------------------------------------------------------

    /**
     * A retirada termina enquanto o modelo escreve o rascunho do relatório. A
     * recusa de dentro do bloqueio é um abort(403) — uma HttpException, que é
     * RuntimeException — e o catch dos erros de domínio devolvia-a como 422
     * (revisão do #309, 28/09). Tem de sair 403, sem gravar nada.
     */
    public function test_a_withdrawal_that_lands_while_the_ai_draft_is_written_is_a_403_and_writes_nothing(): void
    {
        $proposal = $this->makeProcess('Simulação banco');

        $this->mock(\App\Services\Fine\FineReportWriter::class, function ($mock) use ($proposal) {
            $mock->shouldReceive('writeFor')->once()->andReturnUsing(function () use ($proposal) {
                \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);

                return ['draft' => 'Rascunho sobre a Joana Martins, NIF 245678913', 'model' => 'teste'];
            });
        });

        $this->actingAs($this->makeUser('CreditManager'))
            ->postJson(route('process.client-report.ai-draft', $proposal->id), [])
            ->assertForbidden();

        $this->assertSame(0, ProposalClientReport::where('proposal_id', $proposal->id)->whereNotNull('ai_draft')->count());
    }

    public function test_a_withdrawal_that_lands_between_the_read_and_the_fine_upload_writes_nothing(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $this->withdrawRightAfterTheControllerReads($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.fines.upload', $proposal->id), [
                'bank_name' => 'BPI',
                'file'      => UploadedFile::fake()->create('FINE Joana Martins.pdf', 50, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertSame(0, BankFine::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles(), 'o PDF não pode entrar no disco');
    }

    public function test_a_withdrawal_that_lands_before_the_fine_analysis_row_is_created_writes_nothing(): void
    {
        $this->mock(FineExtractionService::class, fn ($mock) => $mock->shouldReceive('extractFromPdf')->never());
        $proposal = $this->makeProcess('Simulação banco');
        $this->withdrawRightAfterTheControllerReads($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->withHeader('Accept', 'application/json')
            ->post(route('process.analyze-fine', $proposal->id), [
                'fine'      => UploadedFile::fake()->create('FINE Joana Martins.pdf', 50, 'application/pdf'),
                'bank_name' => 'BPI',
            ])
            ->assertForbidden();

        $this->assertSame(0, FineExtraction::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    /**
     * O cenário exato da revisão: a linha da análise nasceu antes da retirada,
     * a retirada termina ENQUANTO o modelo lê o PDF, e a linha não tem purged_at
     * (a varredura nunca a viu). A verificação de purged_at do #291 passa; só a
     * etapa relida debaixo do bloqueio do processo trava a escrita do nome, do
     * NIF e das taxas.
     */
    public function test_a_withdrawal_that_lands_during_the_fine_analysis_never_writes_the_result(): void
    {
        $proposal = $this->makeProcess('Simulação banco');

        $this->mock(FineExtractionService::class, function ($mock) use ($proposal) {
            $mock->shouldReceive('extractFromPdf')->andReturnUsing(function () use ($proposal) {
                \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);

                return [
                    'extracted'    => ['client_name' => 'Joana Martins', 'client_nif' => '245678913'],
                    'confidence'   => ['client_name' => 0.99],
                    'mapped'       => ['mensalidade' => '712,45 €'],
                    'scenarios'    => [],
                    'raw_response' => '{"nome":"Joana Martins","nif":"245678913"}',
                ];
            });
        });

        $this->actingAs($this->makeUser('CreditManager'))
            ->withHeader('Accept', 'application/json')
            ->post(route('process.analyze-fine', $proposal->id), [
                'fine'      => UploadedFile::fake()->create('FINE Joana Martins.pdf', 50, 'application/pdf'),
                'bank_name' => 'BPI',
            ])
            ->assertStatus(422);

        $extraction = FineExtraction::where('proposal_id', $proposal->id)->first();
        $this->assertNotNull($extraction, 'a linha nasceu antes da retirada');
        $this->assertNull($extraction->purged_at, 'e a varredura nunca a viu — é esse o buraco');
        $this->assertNull($extraction->extracted, 'o que o modelo leu não pode ser gravado');
        $this->assertNull($extraction->raw_response);
        $this->assertSame([], Storage::disk('private')->allFiles(), 'o PDF analisado sai do disco');
    }

    public function test_a_withdrawal_that_lands_before_the_draft_is_saved_writes_nothing(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $this->withdrawRightAfterTheControllerReads($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.bank-send-draft', $proposal->id), [
                'note'       => 'A Joana Martins está desempregada desde março.',
                'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            ])
            ->assertForbidden();

        $this->assertSame(0, \App\Models\BankSendDraft::where('proposal_id', $proposal->id)->count());
    }

    public function test_a_withdrawal_that_lands_before_a_public_upload_is_stored_writes_nothing(): void
    {
        $proposal = $this->makeProcess('Documentos requisitados');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update([
            'docs_request_token'       => 'tok-corrida-1',
            'rgpd_consent_flow_exempt' => true,
        ]);
        $required = \App\Models\FundingRequiredDocument::create([
            'financing_type' => 'Crédito Habitação',
            'title'          => 'Recibos de vencimento',
            'order'          => 1,
            'is_required'    => true,
            'is_per_holder'  => false,
        ]);
        $this->withdrawRightAfterTheControllerReads($proposal, \App\Http\Controllers\DocumentUploadController::class);

        $this->post(route('public.docs.upload', 'tok-corrida-1'), [
            'required_document_id' => $required->id,
            'file'                 => UploadedFile::fake()->create('Recibo Joana Martins.pdf', 40, 'application/pdf'),
        ])->assertNotFound();

        $this->assertSame(0, \App\Models\Document::where('proposal_id', $proposal->id)->count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    /**
     * RVF-A1-1: o painel da documentação tem portão próprio e nunca soube da
     * retirada. O `rejectSelectedDocs` escrevia o `documents.review_note` — a
     * coluna que este PR passou a expurgar — num processo já erradicado, com a
     * justificação da GC a nomear o titular.
     */
    public function test_a_withdrawn_process_refuses_to_reject_documents(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $document = $this->plantReviewableDocument($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.docs.reject-selected', $proposal->id), [
                'document_ids' => [$document->id],
                'notes'        => [$document->id => 'CC da Joana Martins caducado; falta o IRS de 2025.'],
            ])
            ->assertForbidden();

        $row = \Illuminate\Support\Facades\DB::table('documents')->find($document->id);
        $this->assertNull($row->review_note, 'a justificação repõe o texto que o expurgo apaga');
        $this->assertNotSame('rejected', $row->review_status);
    }

    /** E a corrida: a retirada a aterrar entre a leitura do processo e a escrita. */
    public function test_a_withdrawal_that_lands_before_the_documents_are_rejected_writes_nothing(): void
    {
        $proposal = $this->makeProcess('Documentos submetidos');
        $document = $this->plantReviewableDocument($proposal);
        $this->withdrawRightAfterTheControllerReads($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.docs.reject-selected', $proposal->id), [
                'document_ids' => [$document->id],
                'notes'        => [$document->id => 'CC da Joana Martins caducado; falta o IRS de 2025.'],
            ])
            ->assertForbidden();

        $this->assertNull(
            \Illuminate\Support\Facades\DB::table('documents')->find($document->id)->review_note,
            'a retirada aterrou a meio: a justificação não pode ficar gravada',
        );
    }

    /** O irmão que aprova também marca documentos de um processo erradicado. */
    public function test_a_withdrawn_process_refuses_to_approve_documents(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        $document = $this->plantReviewableDocument($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->post(route('process.docs.approve-selected', $proposal->id), [
                'document_ids' => [$document->id],
            ])
            ->assertForbidden();

        $this->assertNotSame(
            'approved',
            \Illuminate\Support\Facades\DB::table('documents')->find($document->id)->review_status,
        );
    }

    /**
     * E os dois que NOTIFICAM o titular. O reenvio da devolução manda-lhe o
     * `docs_last_rejection_note`, que num processo expurgado é o «Removido»
     * que o LF-1158 lá deixa — e que passa o teste do campo preenchido.
     */
    public function test_a_withdrawn_process_refuses_to_finalise_or_resend_the_documents_decision(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update([
            'docs_submitted_at'        => now()->subDay(),
            'docs_last_rejection_at'   => now()->subDay(),
            'docs_last_rejection_note' => 'Removido',
        ]);
        $user = $this->makeUser('CreditManager');

        $this->actingAs($user)
            ->post(route('process.docs.finalize', $proposal->id))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('process.docs.resend-rejection', $proposal->id))
            ->assertForbidden();
    }

    /** Controlo: num processo vivo, o painel da documentação continua a funcionar. */
    public function test_a_live_process_still_rejects_and_approves_documents(): void
    {
        $proposal = $this->makeProcess('Documentos submetidos');
        $document = $this->plantReviewableDocument($proposal);
        $user = $this->makeUser('CreditManager');

        $this->actingAs($user)
            ->post(route('process.docs.reject-selected', $proposal->id), [
                'document_ids' => [$document->id],
                'notes'        => [$document->id => 'Recibo ilegível, envie de novo por favor.'],
            ])
            ->assertRedirect();

        $row = \Illuminate\Support\Facades\DB::table('documents')->find($document->id);
        $this->assertSame('rejected', $row->review_status);
        $this->assertSame('Recibo ilegível, envie de novo por favor.', $row->review_note);

        $this->actingAs($user)
            ->post(route('process.docs.approve-selected', $proposal->id), [
                'document_ids' => [$document->id],
            ])
            ->assertRedirect();

        $row = \Illuminate\Support\Facades\DB::table('documents')->find($document->id);
        $this->assertSame('approved', $row->review_status);
        $this->assertNull($row->review_note);
    }

    /**
     * O envio aos bancos que já ia a caminho quando a retirada terminou deixa um
     * registo DURÁVEL no histórico de emails — escrito depois de o
     * purgeLateNotificationLogs() já ter corrido, com o assunto (nome + NIF
     * desde o LF-100095), a nota da GC e os nomes dos ficheiros do cliente.
     * A linha fica (o envio aconteceu, e é o que a cadência de lembretes lê),
     * mas com o mesmo que o anonymiseEmailLogs() deixaria de pé.
     */
    public function test_a_bank_email_logged_after_the_withdrawal_is_written_anonymised(): void
    {
        $proposal = $this->makeProcess('Recusado RGPD');

        ProcessManagementController::logBankEmail($proposal, [
            'recipient_email' => 'gestor@bpi-teste.pt',
            'recipient_name'  => 'BPI',
            'subject'         => '[LFS.09.901] Joana Martins (NIF 245678913) — Documentação',
            'context'         => [
                'bank_name'        => 'BPI',
                'has_documents'    => true,
                'body_preview'     => 'A Joana Martins está desempregada desde março…',
                'document_labels'  => ['CC Joana Martins.pdf'],
                'attachment_names' => ['Recibo Joana Martins.pdf'],
            ],
        ]);

        $row = \Illuminate\Support\Facades\DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->first();
        $this->assertNotNull($row, 'a linha fica: o email saiu mesmo');
        $this->assertSame('Removido', $row->subject);

        $context = json_decode((string) $row->context, true);
        $this->assertSame(['bank_name' => 'BPI', 'has_documents' => true], $context);

        // O que é do PROCESSO fica: que banco, quando.
        $this->assertSame('BPI', $row->recipient_name);
        $this->assertSame('gestor@bpi-teste.pt', $row->recipient_email);
        $this->assertNotNull($row->sent_at);

        $raw = json_encode((array) $row);
        $this->assertStringNotContainsString('Joana', $raw);
        $this->assertStringNotContainsString('245678913', $raw);
    }

    /** Controlo: num processo vivo o histórico continua a guardar tudo. */
    public function test_a_bank_email_of_a_live_process_keeps_its_subject_and_context(): void
    {
        $proposal = $this->makeProcess('Simulação banco');

        ProcessManagementController::logBankEmail($proposal, [
            'recipient_email' => 'gestor@bpi-teste.pt',
            'recipient_name'  => 'BPI',
            'subject'         => '[LFS.09.901] Joana Martins (NIF 245678913) — Documentação',
            'context'         => ['bank_name' => 'BPI', 'body_preview' => 'Seguem os documentos.'],
        ]);

        $row = \Illuminate\Support\Facades\DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->first();
        $this->assertStringContainsString('Joana Martins', $row->subject);
        $this->assertStringContainsString('body_preview', (string) $row->context);
    }

    /**
     * A corrida provada pela revisão: o `updateFundingDetails` escrevia
     * `funding_proposals.notes` — uma das três colunas que o LF-1158 fecha —
     * depois de a retirada ter terminado, porque o `canEditProposal()` é uma
     * leitura feita no início do pedido.
     */
    public function test_a_withdrawal_that_lands_before_the_funding_details_are_saved_writes_nothing(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $this->withdrawRightAfterTheControllerReads($proposal);

        $this->actingAs($this->makeUser('CreditManager'))
            ->patch(route('process.update-funding-details', $proposal->id), [
                'financing_type' => 'Nova Aquisição',
                'notes'          => 'Joana Martins: divórcio em curso, desempregada desde março.',
            ])
            ->assertForbidden();

        $this->assertNull(
            \Illuminate\Support\Facades\DB::table('funding_proposals')->where('proposal_id', $proposal->id)->value('notes'),
            'a nota sobre a cliente não pode ficar gravada num processo já erradicado',
        );
    }

    /**
     * LF-100552: o cálculo dos impostos de escritura (#697) está dispensado do
     * bloqueio por ser uma leitura — mas a dispensa não é uma porta aberta: num
     * processo retirado o mapa não se edita, e o cálculo que só serve para o
     * pré-preencher também recusa, com o motivo dito. No processo vivo, a mesma
     * coluna calcula.
     */
    public function test_a_withdrawn_process_refuses_the_deed_taxes_quote(): void
    {
        $manager = $this->makeUser('CreditManager');
        $cells = ['valor_aquisicao' => '250.000,00', 'loan_amount' => '200.000,00', 'duracao' => '30'];

        $withdrawn = $this->makeProcess('Recusado RGPD');
        $this->actingAs($manager)
            ->postJson(route('process.deed-taxes', ['id' => $withdrawn->id]), $cells)
            ->assertForbidden();

        $live = $this->makeProcess('Simulação banco');
        $this->actingAs($manager)
            ->postJson(route('process.deed-taxes', ['id' => $live->id]), $cells)
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    /**
     * E a varredura, para não se fechar só as portas que a revisão nomeou: todo
     * o endpoint de edição do processo (os que consultam o `canEditProposal()`,
     * cuja verificação de etapa é uma leitura pré-bloqueio) tem de escrever
     * debaixo do bloqueio — ou estar na lista abaixo, com um motivo escrito.
     */
    public function test_every_process_editing_endpoint_writes_under_the_lock(): void
    {
        $unlocked = [];

        foreach ($this->controllerMethods() as $name => $body) {
            // Dois sinais de que o método sabe da retirada: consultar o
            // `canEditProposal()` (cuja leitura de etapa é pré-bloqueio) OU
            // declarar a guarda terminal. O `reopenBankChoice` só tinha o
            // segundo — não consulta o `canEditProposal()` — e por isso escapou
            // a esta varredura enquanto escrevia a linha de histórico fora do
            // bloqueio. Quem declara que a retirada lhe importa escreve
            // debaixo do bloqueio, venha por onde vier.
            // E o terceiro sinal: o painel da documentação tem o seu próprio
            // portão (`canManageDocsValidation`) e nunca passou pelos outros
            // dois — foi por aí que o `rejectSelectedDocs` escreveu o
            // `review_note`, a coluna que este PR expurga, fora do bloqueio.
            // Um predicado por DECLARAÇÃO é cego a quem nunca soube da
            // retirada; cada portão de edição tem de entrar nesta rede.
            // E o quarto: acrescentar/remover titulares tem portão próprio
            // (`canAddAccountHolder`) — a revisão do #309 encontrou lá a mesma
            // corrida.
            $caresAboutWithdrawal = str_contains($body, 'canEditProposal(')
                || str_contains($body, 'assertNotRgpdWithdrawn(')
                || str_contains($body, 'canManageDocsValidation(')
                || str_contains($body, 'canAddAccountHolder(');

            if (! $caresAboutWithdrawal || array_key_exists($name, self::WRITES_WITHOUT_THE_LOCK)) {
                continue;
            }

            $locked = str_contains($body, 'writeUnlessRgpdWithdrawn(')
                || str_contains($body, "lockForUpdate()->value('stage')");

            if (! $locked) {
                $unlocked[] = $name;
            }
        }

        $this->assertSame([], $unlocked, "Endpoints de edição que escrevem sem reler a etapa debaixo do bloqueio: " . implode(', ', $unlocked));
    }

    /** E a lista de dispensas não pode apodrecer. */
    public function test_the_lock_exemptions_still_exist_and_still_edit(): void
    {
        $methods = $this->controllerMethods();

        foreach (self::WRITES_WITHOUT_THE_LOCK as $name => $reason) {
            $this->assertArrayHasKey($name, $methods, "`{$name}` já não existe no controlador.");
            $this->assertTrue(
                str_contains($methods[$name], 'canEditProposal(')
                    || str_contains($methods[$name], 'assertNotRgpdWithdrawn(')
                    || str_contains($methods[$name], 'canManageDocsValidation(')
                    || str_contains($methods[$name], 'canAddAccountHolder('),
                "`{$name}` já não é um endpoint de edição — tire-o da lista.",
            );
            $this->assertNotSame('', trim($reason), "`{$name}` está dispensado sem motivo.");
        }
    }

    /** @return array<string, string> nome do método público => corpo */
    private function controllerMethods(): array
    {
        $source = file_get_contents(app_path('Http/Controllers/ProcessManagementController.php'));
        preg_match_all('/\n    public function (\w+)\(/', $source, $matches, PREG_OFFSET_CAPTURE);

        $methods = [];
        foreach ($matches[1] as $i => [$name, $_]) {
            $start = $matches[0][$i][1];
            $end = $matches[0][$i + 1][1] ?? strlen($source);
            $methods[$name] = substr($source, $start, $end - $start);
        }

        return $methods;
    }

    /**
     * O processo é lido vivo pelo controlador — a guarda do início passa — e,
     * logo a seguir a essa leitura, a retirada termina: a etapa na base de
     * dados passa a «Recusado RGPD» enquanto o modelo em memória continua a
     * dizer que o processo está vivo.
     */
    private function withdrawRightAfterTheControllerReads(Proposal $proposal, string $controller = ProcessManagementController::class): void
    {
        $done = false;

        Proposal::retrieved(function (Proposal $read) use (&$done, $proposal, $controller) {
            if ($done || $read->id !== $proposal->id) {
                return;
            }

            $fromController = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80))
                ->contains(fn ($frame) => ($frame['class'] ?? null) === $controller);

            if (! $fromController) {
                return;
            }

            $done = true;
            \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);
        });
    }

    private function refusingPrivateDisk(): void
    {
        $refuses = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class)->shouldIgnoreMissing();
        $refuses->shouldReceive('deleteDirectory')->andReturn(false);
        Storage::set('private', $refuses);
    }

    /** Um documento submetido pelo cliente, à espera de validação. */
    private function plantReviewableDocument(Proposal $proposal): \App\Models\Document
    {
        return \App\Models\Document::create([
            'proposal_id'   => $proposal->id,
            'name'          => 'CC Joana Martins.pdf',
            'review_status' => 'pending',
        ]);
    }

    private function plantCompletedExtraction(Proposal $proposal): FineExtraction
    {
        $path = "fines/{$proposal->id}/" . bin2hex(random_bytes(8)) . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 FINE analisada');

        return FineExtraction::create([
            'proposal_id'       => $proposal->id,
            'scenario_index'    => 0,
            'bank_name'         => 'BPI',
            'original_filename' => 'FINE BPI.pdf',
            'stored_path'       => $path,
            'status'            => 'completed',
            'extracted'         => ['mutuante_nome' => 'BPI'],
            'mapped'            => ['tipo_cenario' => 'variavel_6m'],
        ]);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProcess(string $stage): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage'              => $stage,
            // Fixture anterior ao fluxo de consentimento (o RGPD tem o seu teste: OutgoingSendGuardsTest).
            'rgpd_consent_flow_exempt' => true,
            'priority'           => 'media',
        ]);

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Habitação',
            'requested_capital' => 150000,
        ]);

        return $proposal;
    }
}
