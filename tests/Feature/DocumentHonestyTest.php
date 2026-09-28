<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100146 — the app must not report something it did not do.
 *
 * Two separate lies had shipped, each with a real consequence:
 *
 *  - The devolução ("Documentação devolvida ao cliente. Cliente foi
 *    notificado.") was printed off a bare `return true`, with the notification
 *    result discarded. When the first holder's address failed validation no
 *    email left the building, yet the GC read that the client had been told —
 *    while reject() had restarted the 30-day window and re-armed the automatic
 *    cancellation. The client sat on a deadline he never heard about.
 *
 *  - A client upload whose bytes never reached the private disk still produced
 *    a Document row. The private disk carries 'throw' => false, so a failed
 *    write comes back as `false` instead of an exception and the upload
 *    controller's try/catch never fired. The phantom row filled its slot,
 *    satisfied the mandatory Cartão de Cidadão gate and let the process be
 *    submitted as complete.
 */
class DocumentHonestyTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    // ——— Fixtures ———

    /**
     * A single-holder funding process. $holderEmail is the lever: an address
     * that fails filter_var is exactly what silences the client notification.
     */
    private function makeProcess(string $holderEmail, bool $submitted = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $this->creditManager->id,
            'stage'                => $submitted ? 'Documentos em validação' : 'Documentos requisitados',
            'priority'             => 'media',
            'docs_request_token'   => Str::random(64),
            // Deliberately old: the assertion about the 30-day clock below is
            // only meaningful if reject() visibly moves this forward.
            'docs_request_sent_at' => now()->subDays(20),
            'docs_submitted_at'    => $submitted ? now()->subDay() : null,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => $holderEmail,
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'  => $proposal->id,
            'client_email' => $holderEmail,
            'client_name'  => 'João Silva',
            'token'        => Str::random(48),
            'sent_at'      => now()->subDays(21),
            'signed_at'    => now()->subDays(21),
        ])->save();

        return $proposal->fresh();
    }

    private function firstHolder(Proposal $proposal): AccountHolder
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()->first();
    }

    private function ccRequirement(): FundingRequiredDocument
    {
        return FundingRequiredDocument::forType('Crédito Pessoal')
            ->where('title', 'Cartão de Cidadão')->firstOrFail();
    }

    /** A submitted file in a slot, so there is something to reject. */
    private function slotUpload(Proposal $proposal, FundingRequiredDocument $req, AccountHolder $holder): Document
    {
        $doc = new Document();
        $doc->forceFill([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder->id,
            'funding_required_document_id' => $req->id,
            'name'                         => $req->title . '.pdf',
            'path'                         => 'proposals/' . $proposal->id . '/req/' . uniqid() . '.pdf',
            'document_type'                => 'funding_required',
            'is_sensitive'                 => true,
            'encrypted'                    => true,
            'submitted_at'                 => now(),
        ])->save();

        return $doc->fresh();
    }

    // ——— ② The devolução must not claim an email that never went out ———

    public function test_a_devolucao_with_an_invalid_holder_email_does_not_claim_the_client_was_notified(): void
    {
        // "joao(at)teste.pt" is the shape a mistyped address really takes; it
        // fails filter_var, which is the branch that silently skips the send.
        $proposal = $this->makeProcess('joao(at)teste.pt');
        $holder = $this->firstHolder($proposal);
        $doc = $this->slotUpload($proposal, $this->ccRequirement(), $holder);
        $doc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();

        $response = $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/finalizar");

        // The devolução itself must still have happened — the documentation is
        // back with the client either way.
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
        $response->assertSessionHasNoErrors();

        $this->assertNull(
            session('success'),
            'Nenhuma mensagem de sucesso pode ser mostrada quando o email ao cliente não saiu.'
        );
        $this->assertNotNull(
            session('warning'),
            'A devolução sem email tem de avisar o gestor, não ficar silenciosa.'
        );
        $this->assertStringNotContainsString(
            'Cliente foi notificado',
            (string) session('warning'),
            'A mensagem não pode afirmar que o cliente foi notificado.'
        );
    }

    public function test_a_devolucao_with_a_valid_holder_email_still_reports_the_client_was_notified(): void
    {
        // The counterpart: the honest path must keep saying what it always said,
        // or the fix would simply have moved the lie to the other branch.
        $proposal = $this->makeProcess('joao@teste.pt');
        $holder = $this->firstHolder($proposal);
        $doc = $this->slotUpload($proposal, $this->ccRequirement(), $holder);
        $doc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/finalizar");

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
        $this->assertNull(session('warning'));
        $this->assertStringContainsString('Cliente foi notificado', (string) session('success'));
    }

    /**
     * Documented on purpose rather than asserted loosely: the devolução DOES
     * restart the 30-day window even when the client could not be told. Not
     * restarting it would leave the old, already 20-day-old timestamp in place
     * and hand the process straight to the auto-cancellation — a harsher
     * outcome for the same client. The window stays; what changes is that the
     * GC is now told the email failed, so a human can act on it.
     */
    /** Desliga um tipo de email em Admin → Definições de Email. */
    private function disableEmailType(string $key): void
    {
        $type = \App\Models\EmailNotificationType::where('key', $key)->firstOrFail();
        \App\Models\EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);
    }

    /**
     * Revisão do merge train (28/09): um endereço VÁLIDO não chega. Com o tipo
     * desligado no painel (ou o relay a falhar) o send() devolve false e nada
     * sai — o ecrã não pode dizer «Cliente foi notificado».
     */
    public function test_a_devolucao_with_the_email_type_disabled_does_not_claim_the_client_was_notified(): void
    {
        $proposal = $this->makeProcess('joao@teste.pt');
        $doc = $this->slotUpload($proposal, $this->ccRequirement(), $this->firstHolder($proposal));
        $doc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();
        $this->disableEmailType('funding_documents_rejected');

        $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/docs/finalizar")
            ->assertSessionHasNoErrors();

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage, 'âncora: a devolução aconteceu');
        $this->assertNull(session('success'));
        $this->assertNotNull(session('warning'));
    }

    /** O mesmo para a aprovação: o $clientNotified vem do resultado do envio. */
    public function test_approve_reports_whether_the_client_email_really_went_out(): void
    {
        $sent = $this->makeProcess('joao@teste.pt');
        $this->assertTrue(\App\Services\FundingDocumentRequestService::approve($sent, $this->creditManager, $notified));
        $this->assertTrue($notified, 'âncora: com o tipo ligado e um endereço válido, o cliente foi avisado');

        $this->disableEmailType('funding_documents_approved');
        $silent = $this->makeProcess('maria@teste.pt');
        $this->assertTrue(\App\Services\FundingDocumentRequestService::approve($silent, $this->creditManager, $notified));
        $this->assertNotNull($silent->fresh()->docs_approved_at);
        $this->assertFalse($notified, 'com o tipo desligado nada saiu, e isso tem de ser dito');
    }

    public function test_the_30_day_window_restarts_even_when_the_client_could_not_be_notified(): void
    {
        $proposal = $this->makeProcess('joao(at)teste.pt');
        $holder = $this->firstHolder($proposal);
        $doc = $this->slotUpload($proposal, $this->ccRequirement(), $holder);
        $doc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/finalizar");

        $this->assertTrue(
            $proposal->fresh()->docs_request_sent_at->greaterThan(now()->subMinute()),
            'O prazo de 30 dias recomeça — a alternativa era cancelar o processo quase de imediato.'
        );
    }

    // ——— ③ A file that never reached disk must not become a document ———

    /**
     * Swaps the private disk for one whose put() fails the way the real disk
     * fails on a full or unwritable volume: returning false, not throwing,
     * because 'throw' => false is set for that disk in config/filesystems.php.
     */
    private function failPrivateDiskWrites(): void
    {
        $real = Storage::disk('private');
        $failing = \Mockery::mock($real)->makePartial();
        $failing->shouldReceive('put')->andReturn(false);

        Storage::set('private', $failing);
    }

    public function test_an_upload_whose_write_fails_creates_no_document_and_reports_the_error(): void
    {
        $proposal = $this->makeProcess('joao@teste.pt', submitted: false);
        $holder = $this->firstHolder($proposal);
        $ccReq = $this->ccRequirement();

        $this->failPrivateDiskWrites();

        $response = $this->post("/publico/docs/{$proposal->docs_request_token}/upload", [
            'required_document_id' => $ccReq->id,
            'account_holder_id'    => $holder->id,
            'cc_side'              => 'front',
            'file'                 => UploadedFile::fake()->create('cc-frente.pdf', 120, 'application/pdf'),
        ]);

        $response->assertSessionHasErrors('file');

        $this->assertSame(
            0,
            Document::where('proposal_id', $proposal->id)->count(),
            'Um ficheiro que não chegou ao disco não pode deixar um documento na base de dados.'
        );
    }

    public function test_a_failed_upload_does_not_satisfy_the_mandatory_cc_gate(): void
    {
        $proposal = $this->makeProcess('joao@teste.pt', submitted: false);
        $holder = $this->firstHolder($proposal);
        $ccReq = $this->ccRequirement();

        $this->failPrivateDiskWrites();

        foreach (['front', 'back'] as $side) {
            $this->post("/publico/docs/{$proposal->docs_request_token}/upload", [
                'required_document_id' => $ccReq->id,
                'account_holder_id'    => $holder->id,
                'cc_side'              => $side,
                'file'                 => UploadedFile::fake()->create("cc-{$side}.pdf", 120, 'application/pdf'),
            ]);
        }

        $this->assertFalse(
            $proposal->fresh()->ccRequirementMet(),
            'O Cartão de Cidadão obrigatório não pode ser dado por entregue com documentos fantasma.'
        );
    }
}
