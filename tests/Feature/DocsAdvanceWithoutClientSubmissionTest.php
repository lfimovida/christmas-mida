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

    private function makeProcess(bool $rgpdSigned = true, string $financingType = 'Crédito Pessoal', bool $secondHolder = false): Proposal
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
            'financing_type'    => $financingType,
            'requested_capital' => 10000,
        ]);

        $holders = [['João Silva', 'joao@teste.pt', '912345678', true]];
        if ($secondHolder) {
            $holders[] = ['Marta Silva', 'marta@teste.pt', '913456789', false];
        }

        foreach ($holders as [$name, $email, $phone, $first]) {
            $holder = new AccountHolder();
            $holder->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $name,
                'email'               => $email,
                'phone_number'        => $phone,
                'first_holder'        => $first,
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
        }

        return $proposal->fresh();
    }

    private function holder(Proposal $proposal, bool $second = false): AccountHolder
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()->where('first_holder', !$second)->firstOrFail();
    }

    /**
     * The CC as the back office stores it: an identity document, whoever
     * uploaded it (the consultant at creation, or the credit manager later).
     */
    private function giveIdentityCc(Proposal $proposal, ?int $createdBy = null, string $reviewStatus = 'pending', bool $secondHolder = false): void
    {
        foreach (['front', 'back'] as $side) {
            (new Document())->forceFill([
                'proposal_id'            => $proposal->id,
                'account_holder_id'      => $this->holder($proposal, $secondHolder)->id,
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
        string $reviewStatus = 'pending',
        bool $secondHolder = false
    ): Document {
        $doc = new Document();
        $doc->forceFill([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $req->is_per_holder ? $this->holder($proposal, $secondHolder)->id : null,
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
    private function staffFillsTheRest(
        Proposal $proposal,
        ?string $skipTitle = null,
        string $financingType = 'Crédito Pessoal',
        bool $secondHolder = false
    ): void {
        FundingRequiredDocument::where('financing_type', $financingType)
            ->where('is_required', true)
            ->where('title', '!=', 'Cartão de Cidadão')
            ->when($skipTitle, fn ($q) => $q->where('title', '!=', $skipTitle))
            ->get()
            ->each(fn ($req) => $this->slotUpload($proposal, $req, $this->creditManager->id, secondHolder: $secondHolder));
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

    // ——— Blocked: a required document is missing (LF-1516) ———

    // The action used to vanish here (null), and the credit manager who had
    // filed everything she had could not tell why. It now stays on screen,
    // disabled, with what is still missing grouped by holder.

    public function test_blocked_while_a_required_document_is_missing(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal, skipTitle: 'Extratos bancários');

        $this->assertSame([
            'blocker' => 'Falta 1 documento obrigatório para avançar.',
            'missing' => [['holder' => '1º Titular', 'name' => 'João Silva', 'documents' => ['Extratos bancários']]],
            'multi_holder' => false,
        ], FundingDocumentRequestService::staffAdvanceState($proposal));

        $this->advance($proposal)->assertSessionHasErrors(['docs_validate' => 'Falta 1 documento obrigatório para avançar.']);
        $proposal = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $proposal->stage);
        $this->assertNull($proposal->docs_submitted_at);
    }

    public function test_a_process_with_nothing_delivered_lists_every_document(): void
    {
        $proposal = $this->makeProcess();

        $titles = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->pluck('title')->all();
        $state = FundingDocumentRequestService::staffAdvanceState($proposal);

        $this->assertSame('Faltam ' . count($titles) . ' documentos obrigatórios para avançar.', $state['blocker']);
        // The panel hides empty categories before submission: the whole list
        // has to come with the blocker, a missing CC included.
        $this->assertSame($titles, $state['missing'][0]['documents']);
        $this->assertSame('Cartão de Cidadão', $state['missing'][0]['documents'][0]);
    }

    public function test_two_holders_get_one_group_each_in_the_panels_order(): void
    {
        $proposal = $this->makeProcess(secondHolder: true);
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal, skipTitle: 'Extratos bancários');
        // The 2nd holder has only her CC on file.
        $this->giveIdentityCc($proposal, secondHolder: true);

        $state = FundingDocumentRequestService::staffAdvanceState($proposal->fresh());
        $marta = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->where('title', '!=', 'Cartão de Cidadão')
            ->orderBy('order')->pluck('title')->all();

        $this->assertSame('Faltam ' . (1 + count($marta)) . ' documentos obrigatórios para avançar.', $state['blocker']);
        $this->assertSame([
            ['holder' => '1º Titular', 'name' => 'João Silva', 'documents' => ['Extratos bancários']],
            ['holder' => '2º Titular', 'name' => 'Marta Silva', 'documents' => $marta],
        ], $state['missing']);
    }

    public function test_managing_partners_are_grouped_and_shared_documents_come_last(): void
    {
        // «Crédito Empresarial»: every holder is a managing partner, and the
        // company's own papers are shared by the process (no holder).
        $type = 'Crédito Empresarial';
        \App\Support\FundingDocumentsMode::setMode($type, 'own');
        foreach ([
            ['Cartão de Cidadão', true, FundingRequiredDocument::KIND_CC],
            ['Declaração de IRS', true, null],
            ['Certidão Permanente da empresa', false, null],
        ] as $order => [$title, $perHolder, $kind]) {
            (new FundingRequiredDocument())->forceFill([
                'financing_type' => $type, 'title' => $title, 'is_per_holder' => $perHolder,
                'is_required' => true, 'order' => $order, 'kind' => $kind,
            ])->save();
        }
        $proposal = $this->makeProcess(financingType: $type, secondHolder: true);
        $this->giveIdentityCc($proposal);
        $this->giveIdentityCc($proposal, secondHolder: true);
        $irs = FundingRequiredDocument::where('financing_type', $type)->where('title', 'Declaração de IRS')->firstOrFail();
        $this->slotUpload($proposal, $irs, $this->creditManager->id);

        $state = FundingDocumentRequestService::staffAdvanceState($proposal->fresh());

        $this->assertSame('Faltam 2 documentos obrigatórios para avançar.', $state['blocker']);
        $this->assertSame([
            ['holder' => 'Sócio-gerente 2', 'name' => 'Marta Silva', 'documents' => ['Declaração de IRS']],
            ['holder' => null, 'name' => null, 'documents' => ['Certidão Permanente da empresa']],
        ], $state['missing']);
    }

    public function test_a_file_in_outros_documentos_without_a_category_fills_nothing(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal, skipTitle: 'Extratos bancários');
        // Filed by the credit manager under «Outros Documentos», no category.
        (new Document())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $this->holder($proposal)->id,
            'name'              => 'extratos.pdf',
            'path'              => 'proposals/' . $proposal->id . '/' . uniqid() . '.pdf',
            'document_type'     => 'other',
            'created_by'        => $this->creditManager->id,
        ])->save();

        $this->assertSame(
            [['holder' => '1º Titular', 'name' => 'João Silva', 'documents' => ['Extratos bancários']]],
            FundingDocumentRequestService::staffAdvanceState($proposal)['missing']
        );
    }

    public function test_a_client_upload_waiting_for_submeter_is_not_reported_as_missing(): void
    {
        // The slot is empty for the team only because the client has not
        // pressed «Submeter» yet: asking for the document again would be wrong.
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal, skipTitle: 'Extratos bancários');
        $this->slotUpload($proposal, $this->requirement('Extratos bancários'), createdBy: null, submitted: false);

        $state = FundingDocumentRequestService::staffAdvanceState($proposal);
        $this->assertStringContainsString('1 documento carregado no link por submeter', (string) $state['blocker']);
        $this->assertArrayNotHasKey('missing', $state);
    }

    public function test_a_pending_client_upload_does_not_hide_the_other_missing_documents(): void
    {
        // One file waits for «Submeter», two other slots hold nothing: the
        // credit manager must still be told about those two.
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)
            ->whereNotIn('title', ['Cartão de Cidadão', 'Extratos bancários', 'Recibos de vencimento', 'Declaração de efetividade'])
            ->get()
            ->each(fn ($req) => $this->slotUpload($proposal, $req, $this->creditManager->id));
        $this->slotUpload($proposal, $this->requirement('Extratos bancários'), createdBy: null, submitted: false);

        $state = FundingDocumentRequestService::staffAdvanceState($proposal);
        $this->assertSame('Faltam 2 documentos obrigatórios para avançar.', $state['blocker']);
        $this->assertSame(['Recibos de vencimento', 'Declaração de efetividade'], $state['missing'][0]['documents']);
    }

    public function test_the_detail_page_hands_the_disabled_action_to_the_panel(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal, skipTitle: 'Extratos bancários');

        $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('proposal.docsRequest.staff_advance.blocker', 'Falta 1 documento obrigatório para avançar.')
                ->where('proposal.docsRequest.staff_advance.missing.0.documents', ['Extratos bancários']));
    }

    public function test_still_not_on_offer_outside_documentos_requisitados(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['stage' => 'RGPD Submetido'])->save();

        $this->assertNull(FundingDocumentRequestService::staffAdvanceState($proposal->fresh()));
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

    // ——— Revisão pós-merge do #497 (30/09) ———

    public function test_a_second_holder_needs_his_own_documents_too(): void
    {
        $proposal = $this->makeProcess(secondHolder: true);
        $this->giveIdentityCc($proposal);
        $this->giveIdentityCc($proposal, secondHolder: true);
        $this->staffFillsTheRest($proposal);
        // Da 2.ª titular falta só um documento: os recibos de vencimento.
        $this->staffFillsTheRest($proposal, skipTitle: 'Recibos de vencimento', secondHolder: true);

        // LF-1516: the document sits under the holder who owes it, and the
        // heading stays although she is the only one still owing anything.
        $state = FundingDocumentRequestService::staffAdvanceState($proposal->fresh());
        $this->assertSame(
            [['holder' => '2º Titular', 'name' => 'Marta Silva', 'documents' => ['Recibos de vencimento']]],
            $state['missing']
        );
        $this->assertTrue($state['multi_holder']);
        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $this->assertNull($proposal->fresh()->docs_approved_at);

        // Controlo: é mesmo esse documento — com ele, o processo avança e o CC
        // de AMBOS os titulares fica validado pela gestora.
        $this->slotUpload($proposal, $this->requirement('Recibos de vencimento'), $this->creditManager->id, secondHolder: true);

        $this->advance($proposal)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
        foreach ([false, true] as $second) {
            $cc = Document::where('document_type', 'cc')->where('account_holder_id', $this->holder($proposal, $second)->id)->get();
            $this->assertCount(2, $cc);
            $this->assertSame(['approved'], $cc->pluck('review_status')->unique()->values()->all());
        }
    }

    public function test_another_financing_type_is_checked_against_its_own_list(): void
    {
        // «Financiamento a 100%» pede, além da base, as 3 certidões da AT/SS.
        $type = 'Financiamento a 100%';
        $proposal = $this->makeProcess(financingType: $type);
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal, skipTitle: 'Certidão de Domicílio Fiscal – AT', financingType: $type);

        $this->assertSame(
            ['Certidão de Domicílio Fiscal – AT'],
            FundingDocumentRequestService::staffAdvanceState($proposal->fresh())['missing'][0]['documents']
        );
        $this->advance($proposal)->assertSessionHasErrors('docs_validate');
        $this->assertNull($proposal->fresh()->docs_approved_at);

        // Controlo: com a certidão em falta, avança.
        $certidao = FundingRequiredDocument::where('financing_type', $type)
            ->where('title', 'Certidão de Domicílio Fiscal – AT')->firstOrFail();
        $this->slotUpload($proposal, $certidao, $this->creditManager->id);

        $this->advance($proposal)->assertSessionHasNoErrors();
        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
    }

    public function test_a_process_withdrawn_from_rgpd_is_refused_with_403(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();
        \Illuminate\Support\Facades\DB::table('proposal_rgpd_consents')->insert([
            'proposal_id' => $proposal->id, 'client_email' => 'c@x.test', 'token' => 'tok-docs-1',
            'signed_at' => now()->subHour(), 'rejected_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->advance($proposal)
            ->assertForbidden()
            ->assertSee('retirou o consentimento RGPD', false);

        $proposal = $proposal->fresh();
        $this->assertSame('Recusado RGPD', $proposal->stage);
        $this->assertNull($proposal->docs_approved_at);
        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $proposal->id)->count());
    }

    /**
     * A retirada chega DEPOIS de o controlador ler o processo (o 403 acima já
     * não a vê). O serviço relê a etapa debaixo do bloqueio e não escreve nada
     * — é por isso que o advanceStaffCompletedDocs está nas exceções do
     * RgpdWithdrawnProcessLockTest.
     */
    public function test_a_withdrawal_landing_mid_request_writes_nothing(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        $this->withdrawRightAfterTheControllerReads($proposal);

        $this->advance($proposal)->assertSessionHasErrors('docs_validate');

        $proposal = $proposal->fresh();
        $this->assertSame('Recusado RGPD', $proposal->stage, 'a retirada aterrou a meio do pedido');
        $this->assertNull($proposal->docs_submitted_at);
        $this->assertNull($proposal->docs_approved_at);
        $this->assertSame(0, Document::where('document_type', 'cc')->where('review_status', 'approved')->count());
        $this->assertSame(0, ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', FundingDocumentRequestService::ADVANCED_BY_TEAM_HISTORY . '%')->count());
        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $proposal->id)->count());
    }

    public function test_a_double_click_sends_one_email_and_one_whatsapp(): void
    {
        $this->enableWhatsAppFor('funding_documents_approved');

        $proposal = $this->makeProcess();
        $this->holder($proposal)->forceFill(['whatsapp_opt_in' => true])->save();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);

        $this->advance($proposal)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->advance($proposal)->assertSessionHasErrors('docs_validate');

        $this->assertSame(1, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_documents_approved')->count());
        $this->assertSame(1, \App\Models\WhatsAppMessage::where('proposal_id', $proposal->id)
            ->where('type_key', 'funding_documents_approved')->count());
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        $this->assertSame(1, ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', FundingDocumentRequestService::ADVANCED_BY_TEAM_HISTORY . '%')->count());
    }

    public function test_with_the_email_type_disabled_the_manager_is_told_the_client_was_not_notified(): void
    {
        $type = \App\Models\EmailNotificationType::where('key', 'funding_documents_approved')->firstOrFail();
        \App\Models\EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);

        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);

        $this->advance($proposal)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn ($w) => str_contains($w, 'NÃO foi possível enviar o email'))
            ->assertSessionMissing('success');

        // A aprovação fica; só o aviso muda.
        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
        $this->assertSame(0, ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_documents_approved')->count());
    }

    /**
     * O cliente carrega em «Submeter» no mesmo instante: o pedido dele leu o
     * processo antes de a gestora avançar e só apanha o bloqueio depois do
     * commit. Tem de decidir sobre a cópia bloqueada — com a cópia antiga via
     * docs_approved_at vazio e punha o processo aprovado de volta em
     * «Documentos em validação», com uma linha «Cliente submeteu».
     */
    public function test_a_client_submeter_racing_the_advance_does_not_reopen_the_approved_documentation(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        $this->staffAdvancesRightAfterTheClientReads($proposal);

        $response = $this->post(route('public.docs.submit', $proposal->docs_request_token));

        $proposal = $proposal->fresh();
        $this->assertNotNull($proposal->docs_approved_at, 'a gestora avançou mesmo a meio do pedido');
        $this->assertSame('Documentos Aprovados', $proposal->stage, 'o «Submeter» do cliente reabriu a documentação aprovada');
        $history = ProposalStatusHistory::where('proposal_id', $proposal->id)->pluck('description');
        $this->assertTrue($history->contains(fn ($d) => str_starts_with($d, FundingDocumentRequestService::ADVANCED_BY_TEAM_HISTORY)));
        $this->assertFalse($history->contains(fn ($d) => str_starts_with($d, 'Cliente')));
        $response->assertSessionHasErrors('submit');
    }

    /** O mesmo para um carregamento: não entra num processo que acabou de ser aprovado. */
    public function test_a_client_upload_racing_the_advance_is_refused(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('local');

        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $this->staffFillsTheRest($proposal);
        $payslips = $this->requirement('Recibos de vencimento');
        $this->staffAdvancesRightAfterTheClientReads($proposal);

        $response = $this->post(route('public.docs.upload', $proposal->docs_request_token), [
            'required_document_id' => $payslips->id,
            'account_holder_id'    => $this->holder($proposal)->id,
            'file'                 => \Illuminate\Http\UploadedFile::fake()->create('recibo-setembro.pdf', 40, 'application/pdf'),
        ]);

        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage, 'a gestora avançou mesmo a meio do pedido');
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)
            ->where('funding_required_document_id', $payslips->id)
            ->whereNull('created_by')->count(), 'nenhum ficheiro do cliente entra depois da aprovação');
        $response->assertSessionHasErrors('file');
    }

    // ——— Pedidos públicos do cliente: decidem sobre o processo bloqueado ———

    /**
     * O cliente apaga o CC no mesmo instante em que a gestora avança: o pedido
     * dele leu o documento ainda «pendente». Debaixo do bloqueio relê processo e
     * documento — um CC que a gestora acabou de validar, num processo já
     * aprovado, não pode desaparecer.
     */
    public function test_a_client_delete_racing_the_advance_keeps_the_approved_cc(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('local');

        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal); // CC antigo: created_by null, pendente — o cliente pode apagá-lo
        $this->staffFillsTheRest($proposal);
        $cc = Document::where('document_type', 'cc')->where('document_side', 'front')->firstOrFail();

        $done = false;
        Document::retrieved(function (Document $read) use (&$done, $cc, $proposal) {
            if ($done || $read->id !== $cc->id || ! $this->calledFrom(\App\Http\Controllers\DocumentUploadController::class)) {
                return;
            }

            $done = true;
            $this->assertNull(FundingDocumentRequestService::advanceWithoutClientSubmission(
                Proposal::findOrFail($proposal->id),
                $this->creditManager
            ));
        });

        $response = $this->delete(route('public.docs.delete', $proposal->docs_request_token), ['document_id' => $cc->id]);

        $this->assertTrue($done, 'a gestora avançou a meio do pedido');
        $this->assertNotNull($proposal->fresh()->docs_approved_at);
        $this->assertSame('approved', $cc->fresh()?->review_status, 'o CC validado pela gestora foi apagado de um processo aprovado');
        $response->assertSessionHasErrors('file');
    }

    /**
     * O mesmo com a validação de UM documento (sem aprovar a documentação
     * toda): o processo continua em aberto, por isso é a releitura do próprio
     * documento debaixo do bloqueio que recusa.
     */
    public function test_a_client_delete_racing_the_validation_of_that_document_is_refused(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('local');

        $proposal = $this->makeProcess();
        $statement = $this->slotUpload($proposal, $this->requirement('Extratos bancários'), createdBy: null);

        $done = false;
        Document::retrieved(function (Document $read) use (&$done, $statement) {
            if ($done || $read->id !== $statement->id || ! $this->calledFrom(\App\Http\Controllers\DocumentUploadController::class)) {
                return;
            }

            $done = true;
            \Illuminate\Support\Facades\DB::table('documents')->where('id', $statement->id)->update([
                'review_status' => 'approved',
                'reviewed_by'   => $this->creditManager->id,
                'reviewed_at'   => now(),
            ]);
        });

        $response = $this->delete(route('public.docs.delete', $proposal->docs_request_token), ['document_id' => $statement->id]);

        $this->assertTrue($done, 'a gestora validou o extrato a meio do pedido');
        $this->assertNull($proposal->fresh()->docs_approved_at);
        $this->assertSame('approved', $statement->fresh()?->review_status, 'o extrato validado foi apagado');
        $response->assertSessionHasErrors('file');
    }

    /** Controlo: sem corrida, o cliente apaga o CC pendente que carregou. */
    public function test_the_client_still_deletes_a_pending_cc(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('local');

        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $cc = Document::where('document_type', 'cc')->where('document_side', 'front')->firstOrFail();

        $this->delete(route('public.docs.delete', $proposal->docs_request_token), ['document_id' => $cc->id])
            ->assertSessionHasNoErrors();

        $this->assertNull($cc->fresh());
        $this->assertSame(1, Document::where('document_type', 'cc')->count(), 'só o lado apagado sai');
    }

    /**
     * Re-submissão parcial: já há uma submissão em validação, o cliente junta
     * mais um ficheiro e volta a carregar em «Submeter». O ficheiro é
     * publicado, a submissão é re-carimbada e o histórico diz «Cliente
     * adicionou mais documentos».
     */
    public function test_a_partial_resubmission_publishes_the_new_file(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $first = $this->slotUpload($proposal, $this->requirement('Extratos bancários'), createdBy: null);
        $earlier = now()->subDays(2)->startOfSecond();
        $proposal->forceFill(['docs_submitted_at' => $earlier, 'stage' => 'Documentos em validação'])->save();
        $added = $this->slotUpload($proposal, $this->requirement('Recibos de vencimento'), createdBy: null, submitted: false);

        $this->post(route('public.docs.submit', $proposal->docs_request_token))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($added->fresh()->submitted_at, 'o ficheiro novo chegou à equipa');
        $proposal = $proposal->fresh();
        $this->assertTrue($proposal->docs_submitted_at->gt($earlier), 'a submissão foi re-carimbada');
        $this->assertSame('Documentos em validação', $proposal->stage);
        $history = ProposalStatusHistory::where('proposal_id', $proposal->id)->pluck('description');
        $this->assertTrue($history->contains(fn ($d) => str_starts_with($d, 'Cliente adicionou mais documentos')));
        $this->assertFalse($history->contains(fn ($d) => str_starts_with($d, 'Cliente submeteu')), 'não é uma primeira submissão');
        $this->assertNotNull($first->fresh()->submitted_at);
    }

    /**
     * Um 2.º titular é acrescentado a meio do pedido do cliente (ainda sem
     * RGPD), depois das verificações iniciais: o «Submeter» volta a verificar
     * debaixo do bloqueio e recusa.
     */
    public function test_a_submit_racing_a_new_holder_without_rgpd_is_refused(): void
    {
        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $pending = $this->slotUpload($proposal, $this->requirement('Extratos bancários'), createdBy: null, submitted: false);
        $this->holderAddedRightAfterTheClientReads($proposal);

        $response = $this->post(route('public.docs.submit', $proposal->docs_request_token));

        $this->assertTrue($proposal->fresh()->documentsBlockedByPendingRgpd(), 'o 2.º titular entrou a meio do pedido');
        $this->assertNull($pending->fresh()->submitted_at, 'nada é publicado sem o RGPD da Marta');
        $proposal = $proposal->fresh();
        $this->assertNull($proposal->docs_submitted_at);
        $this->assertSame('Documentos requisitados', $proposal->stage);
        $response->assertSessionHasErrors(['submit' => 'Ainda falta a assinatura do RGPD de Marta Silva. Assim que estiver assinada, podes submeter a documentação.']);
    }

    /** O mesmo para um carregamento. */
    public function test_an_upload_racing_a_new_holder_without_rgpd_is_refused(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('local');

        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $payslips = $this->requirement('Recibos de vencimento');
        $this->holderAddedRightAfterTheClientReads($proposal);

        $response = $this->post(route('public.docs.upload', $proposal->docs_request_token), [
            'required_document_id' => $payslips->id,
            'account_holder_id'    => $this->holder($proposal)->id,
            'file'                 => \Illuminate\Http\UploadedFile::fake()->create('recibo-setembro.pdf', 40, 'application/pdf'),
        ]);

        $this->assertTrue($proposal->fresh()->documentsBlockedByPendingRgpd(), 'o 2.º titular entrou a meio do pedido');
        $this->assertSame(0, Document::where('proposal_id', $proposal->id)
            ->where('funding_required_document_id', $payslips->id)->count(), 'nenhum ficheiro entra sem o RGPD da Marta');
        $response->assertSessionHasErrors(['file' => 'Ainda falta a assinatura do RGPD de Marta Silva. Assim que estiver assinada, podes voltar a carregar documentos.']);
    }

    /** Controlo dos dois acima: sem o titular novo, o mesmo carregamento entra. */
    public function test_the_same_upload_without_the_race_is_stored(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('local');

        $proposal = $this->makeProcess();
        $this->giveIdentityCc($proposal);
        $payslips = $this->requirement('Recibos de vencimento');

        $this->post(route('public.docs.upload', $proposal->docs_request_token), [
            'required_document_id' => $payslips->id,
            'account_holder_id'    => $this->holder($proposal)->id,
            'file'                 => \Illuminate\Http\UploadedFile::fake()->create('recibo-setembro.pdf', 40, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Document::where('proposal_id', $proposal->id)
            ->where('funding_required_document_id', $payslips->id)->count());
    }

    // ——— Helpers das corridas ———

    /**
     * Um 2.º titular, ainda sem RGPD assinado, entra depois das verificações
     * do pedido público e antes da escrita: comita mesmo antes de o pedido
     * obter o bloqueio (o gancho corre na leitura bloqueada, que é quando a
     * cópia do cliente o passa a ver).
     */
    private function holderAddedRightAfterTheClientReads(Proposal $proposal): void
    {
        $done = false;

        Proposal::retrieved(function (Proposal $read) use (&$done, $proposal) {
            $underTheLock = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80))
                ->contains(fn ($frame) => ($frame['function'] ?? null) === 'underRgpdLock');
            if ($done || $read->id !== $proposal->id || ! $underTheLock) {
                return;
            }

            $done = true;
            $holder = new AccountHolder();
            $holder->forceFill([
                'funding_proposal_id' => FundingProposal::where('proposal_id', $proposal->id)->value('id'),
                'name'                => 'Marta Silva',
                'email'               => 'marta@teste.pt',
                'phone_number'        => '913456789',
                'first_holder'        => false,
            ])->save();
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'client_email'      => $holder->email,
                'client_name'       => $holder->name,
                'token'             => Str::random(48),
                'sent_at'           => now(),
            ])->save();
        });
    }


    /** A retirada comita logo a seguir à leitura do controlador (padrão do RgpdWithdrawnProcessLockTest). */
    private function withdrawRightAfterTheControllerReads(Proposal $proposal): void
    {
        $done = false;

        Proposal::retrieved(function (Proposal $read) use (&$done, $proposal) {
            if ($done || $read->id !== $proposal->id || ! $this->calledFrom(\App\Http\Controllers\ProcessManagementController::class)) {
                return;
            }

            $done = true;
            \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);
        });
    }

    /** A gestora avança logo a seguir à leitura do pedido público do cliente. */
    private function staffAdvancesRightAfterTheClientReads(Proposal $proposal): void
    {
        $done = false;

        Proposal::retrieved(function (Proposal $read) use (&$done, $proposal) {
            if ($done || $read->id !== $proposal->id || ! $this->calledFrom(\App\Http\Controllers\DocumentUploadController::class)) {
                return;
            }

            $done = true;
            $this->assertNull(FundingDocumentRequestService::advanceWithoutClientSubmission(
                Proposal::findOrFail($proposal->id),
                $this->creditManager
            ));
        });
    }

    private function calledFrom(string $class): bool
    {
        return collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80))
            ->contains(fn ($frame) => ($frame['class'] ?? null) === $class);
    }

    private function enableWhatsAppFor(string $key): void
    {
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.ADV']]], 200)]);
        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.language'        => 'pt_PT',
        ]);

        $type = \App\Models\EmailNotificationType::where('key', $key)->firstOrFail();
        \App\Models\EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'roles']
        );
    }
}
