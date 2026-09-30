<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\FundingDocumentRequestService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100442 — when the credit team filed every required document itself, the
 * credit manager closes the documentation phase without waiting for the
 * client's "Submeter documentos" (L&F, 30/09/2026).
 *
 * The shortcut must not become a way around validation: anything the CLIENT
 * sent and the team never saw — uploads still waiting for his "Submeter",
 * documents returned or left unjudged in an earlier round — keeps it shut.
 */
class DocsAdvanceWithoutClientSubmissionTest extends TestCase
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

        $this->creditManager = User::factory()->create(['name' => 'Liliana Meireles']);
        $this->creditManager->assignRole('CreditManager');
    }

    // ——— Fixtures ———

    private function makeProcess(bool $rgpdSigned = true): Proposal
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
            'stage'                => 'Documentos requisitados',
            'priority'             => 'media',
            'docs_request_token'   => Str::random(64),
            'docs_request_sent_at' => now()->subDays(3),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 10000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => $holder->email,
            'client_name'       => $holder->name,
            'token'             => Str::random(48),
            'sent_at'           => now()->subDays(4),
            'signed_at'         => $rgpdSigned ? now()->subDays(4) : null,
        ])->save();

        return $proposal->fresh();
    }

    private function holder(Proposal $proposal): AccountHolder
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()->firstOrFail();
    }

    /**
     * The CC as the back office stores it: an identity document, whoever
     * uploaded it (the consultant at creation, or the credit manager later).
     */
    private function giveIdentityCc(Proposal $proposal, ?int $createdBy = null, string $reviewStatus = 'pending'): void
    {
        foreach (['front', 'back'] as $side) {
            (new Document())->forceFill([
                'proposal_id'            => $proposal->id,
                'account_holder_id'      => $this->holder($proposal)->id,
                'name'                   => "cc-{$side}.pdf",
                'path'                   => 'identity/' . uniqid() . '.pdf',
                'document_type'          => 'cc',
                'identity_document_type' => 'cc',
                'document_side'          => $side,
                'is_sensitive'           => true,
                'encrypted'              => true,
                'created_by'             => $createdBy,
                'review_status'          => $reviewStatus,
            ])->save();
        }
    }

    private function slotUpload(
        Proposal $proposal,
        FundingRequiredDocument $req,
        ?int $createdBy,
        bool $submitted = true,
        string $reviewStatus = 'pending'
    ): Document {
        $doc = new Document();
        $doc->forceFill([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $req->is_per_holder ? $this->holder($proposal)->id : null,
            'funding_required_document_id' => $req->id,
            'name'                         => $req->title . '.pdf',
            'path'                         => 'proposals/' . $proposal->id . '/req/' . uniqid() . '.pdf',
            'document_type'                => 'funding_required',
            'is_sensitive'                 => true,
            'encrypted'                    => true,
            'submitted_at'                 => $submitted ? now() : null,
            'created_by'                   => $createdBy,
            'review_status'                => $reviewStatus,
        ])->save();

        return $doc->fresh();
    }

    /** Every required document other than the CC, filed by the credit manager. */
    private function staffFillsTheRest(Proposal $proposal, ?string $skipTitle = null): void
    {
        FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)
            ->where('title', '!=', 'Cartão de Cidadão')
            ->when($skipTitle, fn ($q) => $q->where('title', '!=', $skipTitle))
            ->get()
            ->each(fn ($req) => $this->slotUpload($proposal, $req, $this->creditManager->id));
    }

    private function requirement(string $title): FundingRequiredDocument
    {
        return FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('title', $title)->firstOrFail();
    }

    private function advance(Proposal $proposal, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->creditManager)
            ->post("/processos/{$proposal->id}/docs/avancar");
    }

    // ——— Happy path ———

    public function test_the_credit_manager_advances_a_process_the_team_completed(): void
    {
        $proposal = $this->makeProcess();
        // CC collected by the consultant at creation — never judged yet.
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);

        $this->assertSame(['blocker' => null], FundingDocumentRequestService::staffAdvanceState($proposal));

        $this->advance($proposal)->assertSessionHasNoErrors()->assertSessionHas('success');

        $proposal = $proposal->fresh();
        $this->assertSame('Documentos Aprovados', $proposal->stage);
        $this->assertNotNull($proposal->docs_submitted_at, 'The submission is stamped too — invalidation and the panel read it.');
        $this->assertNotNull($proposal->docs_approved_at);

        // The credit manager confirmed the CC with the action.
        $cc = Document::where('document_type', 'cc')->where('account_holder_id', $this->holder($proposal)->id)->get();
        $this->assertCount(2, $cc);
        foreach ($cc as $side) {
            $this->assertSame('approved', $side->review_status);
            $this->assertSame($this->creditManager->id, $side->reviewed_by);
        }

        // The history says who advanced it — and does not pretend the client
        // submitted (the panel's submission history reads that prefix).
        $history = ProposalStatusHistory::where('proposal_id', $proposal->id)->pluck('description');
        $this->assertTrue($history->contains(fn ($d) => str_contains($d, 'Liliana Meireles avançou sem submissão do cliente')));
        $this->assertFalse($history->contains(fn ($d) => str_starts_with($d, 'Cliente submeteu')));
        // …and the detail page stops calling it "submitted by the client".
        $this->assertTrue(FundingDocumentRequestService::advancedByTeam($proposal));

        // The client gets the usual "documentação validada" email.
        $this->assertSame(
            1,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_approved')->count()
        );
    }

    public function test_a_cc_the_credit_manager_uploaded_herself_is_enough(): void
    {
        // The 30/09 reproduction on process 236: no CC at creation, the credit
        // manager filed both sides and every other document.
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal, createdBy: $this->creditManager->id);
        $this->staffFillsTheRest($proposal);

        $this->advance($proposal)->assertSessionHasNoErrors();

        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
    }

    public function test_a_document_can_still_be_invalidated_afterwards(): void
    {
        // invalidateApproved() refuses without docs_submitted_at: stamping only
        // the approval would leave "Invalidar" broken on these processes.
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        $this->advance($proposal)->assertSessionHasNoErrors();

        $cc = Document::where('document_type', 'cc')->where('document_side', 'front')->firstOrFail();

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/invalidar", [
                'document_id' => $cc->id,
                'note'        => 'A frente do Cartão de Cidadão está ilegível.',
            ])
            ->assertSessionHasNoErrors();

        $proposal = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $proposal->stage);
        $this->assertNull($proposal->docs_approved_at);
    }

    public function test_a_returned_process_advances_once_the_team_replaced_what_was_rejected(): void
    {
        // The documentation went back to the client (reject() nulls the
        // submission); the client then emailed the corrected file and the credit
        // manager filed it, deleting the rejected one. Documents of his that
        // were approved in the first round stay approved.
        $proposal = $this->makeProcess();
        $proposal->forceFill(['docs_last_rejection_at' => now()->subDay(), 'docs_last_rejection_note' => 'Extratos ilegíveis.'])->save();
        $this->giveIdentityCc($proposal, reviewStatus: 'approved');
        $this->staffFillsTheRest($proposal, skipTitle: 'Recibos de vencimento');
        $this->slotUpload($proposal, $this->requirement('Recibos de vencimento'), createdBy: null, reviewStatus: 'approved');

        $this->assertSame(['blocker' => null], FundingDocumentRequestService::staffAdvanceState($proposal->fresh()));

        $this->advance($proposal)->assertSessionHasNoErrors();

        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
    }

    // ——— Not on offer ———

    public function test_not_on_offer_while_a_required_document_is_missing(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal, skipTitle: 'Extratos bancários');

        $this->assertNull(FundingDocumentRequestService::staffAdvanceState($proposal));

        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $proposal = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $proposal->stage);
        $this->assertNull($proposal->docs_submitted_at);
    }

    public function test_not_on_offer_once_the_client_submitted(): void
    {
        // A submission is validated document by document, as always.
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        $proposal->forceFill(['docs_submitted_at' => now(), 'stage' => 'Documentos em validação'])->save();

        $this->assertNull(FundingDocumentRequestService::staffAdvanceState($proposal->fresh()));
        $this->assertFalse(FundingDocumentRequestService::advancedByTeam($proposal->fresh()));

        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $this->assertNull($proposal->fresh()->docs_approved_at);
    }

    // ——— Blocked: something of the client's was never seen ———

    public function test_blocked_while_the_client_has_uploads_waiting_for_submeter(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        // The client added a newer payslip on the link but never pressed "Submeter".
        $this->slotUpload($proposal, $this->requirement('Recibos de vencimento'), createdBy: null, submitted: false);

        $state = FundingDocumentRequestService::staffAdvanceState($proposal);
        $this->assertStringContainsString('1 documento carregado no link por submeter', (string) $state['blocker']);

        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    public function test_blocked_by_a_client_document_returned_in_an_earlier_round(): void
    {
        // After a devolution reject() nulls docs_submitted_at, so the process is
        // back in "Documentos requisitados" with the rejected file still there.
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        $this->slotUpload($proposal, $this->requirement('Extratos bancários'), createdBy: null, reviewStatus: 'rejected');

        $state = FundingDocumentRequestService::staffAdvanceState($proposal);
        $this->assertStringContainsString('devolvidos ou ficaram por validar', (string) $state['blocker']);

        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $this->assertNull($proposal->fresh()->docs_approved_at);
    }

    public function test_blocked_by_a_rejected_cc(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal, reviewStatus: 'rejected');
        $this->staffFillsTheRest($proposal);

        $this->assertNotNull(FundingDocumentRequestService::staffAdvanceState($proposal)['blocker']);

        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $this->assertNull($proposal->fresh()->docs_approved_at);
    }

    public function test_blocked_without_the_holders_rgpd(): void
    {
        $proposal = $this->makeProcess(rgpdSigned: false);
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);

        $state = FundingDocumentRequestService::staffAdvanceState($proposal);
        $this->assertStringContainsString('RGPD', (string) $state['blocker']);

        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $this->assertNull($proposal->fresh()->docs_approved_at);
    }

    // ——— Who ———

    public function test_a_gestora_de_credito_advances_only_the_processes_assigned_to_her(): void
    {
        // Same authority as validating documentation (canManageDocsValidation):
        // CreditManager and CEO everywhere, CreditTeamManager on her processes.
        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');

        $notHers = $this->makeProcess();
        $this->giveIdentityCc($notHers);
        $this->staffFillsTheRest($notHers);
        $this->advance($notHers, $gc)->assertForbidden();
        $this->assertNull($notHers->fresh()->docs_approved_at);

        $hers = $this->makeProcess();
        $hers->forceFill(['credit_manager_id' => $gc->id])->save();
        $this->giveIdentityCc($hers);
        $this->staffFillsTheRest($hers);
        $this->advance($hers, $gc)->assertSessionHasNoErrors();
        $this->assertSame('Documentos Aprovados', $hers->fresh()->stage);
    }

    public function test_the_ceo_can_advance(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);

        $this->advance($proposal, $ceo)->assertSessionHasNoErrors();
        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
    }

    public function test_a_consultant_cannot_advance(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->advance($proposal, $consultant)->assertForbidden();
        $this->assertNull($proposal->fresh()->docs_approved_at);
    }
}
