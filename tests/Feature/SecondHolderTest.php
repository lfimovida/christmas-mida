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
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Adding a 2.º titular to a credit process already running (LF-100084).
 *
 * The behaviour under test is the stage rule in SecondHolderService: the
 * process goes back to the step the NEW titular still owes, without undoing
 * anything already done for the 1st — and it must come forward again on its
 * own once he signs.
 */
class SecondHolderTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');

        $this->consultant = User::factory()->create();
        $this->consultant->assignRole('Consultant');
    }

    private function proposalStatus(string $slug = 'funding-pending-validation'): ProposalStatus
    {
        $status = ProposalStatus::where('slug', $slug)->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => $slug,
                'name'               => $slug,
                'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    /**
     * A single-titular credit process, positioned at `$stage`. When `$stage` is
     * past the RGPD phase the fixture carries the state that goes with it: a
     * signed consent, a docs request token and a submission.
     */
    private function makeProcess(string $stage = 'Documentos Aprovados'): Proposal
    {
        $pastRgpd = !in_array($stage, ['Novo', 'RGPD enviado'], true);

        $proposal = Proposal::create([
            'business_sector_id'   => 2,
            'proposal_status_id'   => $this->proposalStatus()->id,
            'creator_id'           => $this->consultant->id,
            'stage'                => $stage,
            'priority'             => 'media',
            'docs_request_token'   => $pastRgpd ? 'tok' . uniqid() : null,
            'docs_request_sent_at' => $pastRgpd ? now()->subDays(12) : null,
            'docs_submitted_at'    => $stage === 'Documentos Aprovados' || $stage === 'Documentos em validação'
                ? now()->subDays(3) : null,
            'docs_approved_at'     => $stage === 'Documentos Aprovados' ? now()->subDay() : null,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 150000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'birth_date'          => '1990-01-01',
            'first_holder'        => true,
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $details->accountHolders()->first()->id,
            'client_email'      => 'joao@teste.pt',
            'client_name'       => 'João Silva',
            'token'             => 'rgpd' . uniqid(),
            'sent_at'           => now()->subDays(20),
            'signed_at'         => $pastRgpd ? now()->subDays(15) : null,
        ])->save();

        return $proposal->fresh();
    }

    /** One approved document for the 1st titular, in his first required slot. */
    private function approveOneDocumentFor(Proposal $proposal): Document
    {
        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->first();
        $req = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->first();

        return Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder->id,
            'funding_required_document_id' => $req->id,
            'name'                         => 'recibo.pdf',
            'path'                         => 'documents/recibo.pdf',
            'submitted_at'                 => now()->subDays(3),
            'review_status'                => 'approved',
        ]);
    }

    private function addHolder(User $as, Proposal $proposal, array $overrides = [])
    {
        return $this->actingAs($as)->post(route('process.add-holder', ['proposalId' => $proposal->id]), array_merge([
            'name'       => 'Maria Santos',
            'email'      => 'maria@teste.pt',
            'phone'      => '913333333',
            'birth_date' => '1992-05-04',
        ], $overrides));
    }

    // -- Creating the titular ---------------------------------------------

    public function test_credit_manager_adds_a_second_titular_with_his_own_rgpd_request(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');

        $this->addHolder($this->creditManager, $proposal)->assertRedirect();

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->where('first_holder', false)->first();

        $this->assertNotNull($holder, 'the 2.º titular was not created');
        $this->assertSame('Maria Santos', $holder->name);
        $this->assertNotNull($holder->added_at, 'added_at marks a titular who joined mid-process');
        $this->assertSame($this->creditManager->id, $holder->added_by_user_id);

        $consent = ProposalRgpdConsent::where('account_holder_id', $holder->id)->first();
        $this->assertNotNull($consent, 'the new titular got no consent record');
        $this->assertNotNull($consent->sent_at, 'the RGPD request was never sent to the new titular');
        $this->assertNull($consent->signed_at);
    }

    public function test_the_first_titular_is_not_asked_to_sign_again(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $proposal->loadProposalDetails();
        $firstHolder = $proposal->proposalDetails->accountHolders()->first();
        $before = ProposalRgpdConsent::where('account_holder_id', $firstHolder->id)->first();

        $this->addHolder($this->creditManager, $proposal);

        $after = ProposalRgpdConsent::where('account_holder_id', $firstHolder->id)->get();
        $this->assertCount(1, $after, 'a second consent was created for the 1st titular');
        $this->assertEquals($before->sent_at->timestamp, $after->first()->sent_at->timestamp);
        $this->assertNotNull($after->first()->signed_at, 'the 1st titular lost his signature');
    }

    public function test_the_addition_is_audited_with_who_and_when(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');

        $this->addHolder($this->creditManager, $proposal);

        $entry = ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', '2.º titular adicionado%')
            ->first();

        $this->assertNotNull($entry, 'no history entry was written for the addition');
        $this->assertSame($this->creditManager->id, $entry->user_id);
        $this->assertStringContainsString('Maria Santos', $entry->description);
        $this->assertStringContainsString('Documentos Aprovados', $entry->description);
    }

    // -- The stage rule ----------------------------------------------------

    public function test_an_approved_process_goes_back_to_rgpd_without_losing_the_approved_documents(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        $document = $this->approveOneDocumentFor($proposal);
        $submittedAt = $proposal->docs_submitted_at;

        $this->addHolder($this->creditManager, $proposal);

        // A clean instance: refresh() would re-resolve the dynamic
        // proposalDetails relation off an attribute-less model and blow up.
        $updated = Proposal::find($proposal->id);
        $this->assertSame('RGPD enviado', $updated->stage);
        $this->assertNull($updated->docs_approved_at, 'the documentation is no longer complete');
        $this->assertEquals(
            $submittedAt->timestamp,
            $updated->docs_submitted_at->timestamp,
            'the 1st titular submission was thrown away'
        );

        $document->refresh();
        $this->assertSame('approved', $document->review_status, 'an approved document lost its verdict');
        $this->assertNotNull($document->submitted_at);
    }

    public function test_a_process_still_inside_the_rgpd_phase_does_not_move_backwards(): void
    {
        $proposal = $this->makeProcess('RGPD enviado');

        $this->addHolder($this->creditManager, $proposal);

        $proposal->refresh();
        $this->assertSame('RGPD enviado', $proposal->stage);

        $this->assertNull(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%recuado de%')
                ->first(),
            'nothing was rewound, so nothing should say it was'
        );
    }

    public function test_the_upload_link_survives_the_addition(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $token = $proposal->docs_request_token;

        $this->addHolder($this->creditManager, $proposal);

        $this->assertSame($token, $proposal->fresh()->docs_request_token);
    }

    public function test_the_new_titular_signing_re_requests_the_documents_and_restarts_the_30_day_clock(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->where('first_holder', false)->first();
        $consent = ProposalRgpdConsent::where('account_holder_id', $holder->id)->first();

        $this->post(route('public.rgpd.accept', ['token' => $consent->token]), [
            'name'  => 'Maria Santos',
            'email' => 'maria@teste.pt',
            'nif'   => '123456789',
            'phone' => '913333333',
        ])->assertRedirect();

        $updated = Proposal::find($proposal->id);
        $this->assertSame('Documentos requisitados', $updated->stage);
        $this->assertTrue(
            $updated->docs_request_sent_at->isToday(),
            'the 30-day documentation window must restart when the new titular is actually asked'
        );
    }

    public function test_the_documentation_cannot_be_approved_while_the_new_titular_owes_documents(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->approveOneDocumentFor($proposal);

        $this->addHolder($this->creditManager, $proposal);

        $updated = Proposal::find($proposal->id);
        $updated->loadProposalDetails();
        $summary = $updated->fundingValidationSummary();

        $this->assertGreaterThan(0, $summary['missing_slots']);
        $this->assertNull($summary['ready'], 'the validation cycle must stay open for the new titular');
    }

    public function test_what_the_client_still_owes_starts_naming_the_new_titular(): void
    {
        // With one titular the reminder just lists categories; the moment there
        // are two, every per-holder line has to say whose it is or the client
        // cannot tell which of them still has to send it.
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);

        $updated = Proposal::find($proposal->id);
        $updated->loadProposalDetails();
        $labels = array_column($updated->fundingMissingDocumentSlots(true), 'label');

        $this->assertNotEmpty($labels);
        $this->assertNotEmpty(
            array_filter($labels, fn ($l) => str_contains($l, 'Maria Santos')),
            'the new titular is missing from what the client is asked for'
        );
        $this->assertNotEmpty(
            array_filter($labels, fn ($l) => str_contains($l, 'João Silva')),
            'the 1st titular lines lost their holder name'
        );
    }

    // -- The RGPD gate -----------------------------------------------------

    public function test_the_stage_cannot_advance_while_any_titular_has_not_signed(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        $this->addHolder($this->creditManager, $proposal);

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSessionHasErrors('stage');

        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);
    }

    public function test_the_gate_looks_at_every_titular_not_just_the_newest_consent(): void
    {
        // The 2nd titular's consent is the OLDER row and the unsigned one; the
        // 1st titular's is the newest and signed. Reading only the latest
        // consent — as the gate used to — would wave this process through.
        $proposal = $this->makeProcess('Documentos Aprovados');
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $firstHolder = $details->accountHolders()->first();

        $secondHolder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Maria Santos',
            'email'               => 'maria@teste.pt',
            'phone_number'        => '913333333',
            'first_holder'        => false,
        ]);
        $secondHolder->save();

        ProposalRgpdConsent::where('account_holder_id', $firstHolder->id)->delete();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $secondHolder->id,
            'client_email'      => 'maria@teste.pt',
            'client_name'       => 'Maria Santos',
            'token'             => 'rgpd' . uniqid(),
            'sent_at'           => now()->subDays(2),
        ])->save();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $firstHolder->id,
            'client_email'      => 'joao@teste.pt',
            'client_name'       => 'João Silva',
            'token'             => 'rgpd' . uniqid(),
            'sent_at'           => now()->subDay(),
            'signed_at'         => now()->subDay(),
        ])->save();

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSessionHasErrors('stage');
    }

    public function test_a_legacy_process_without_consents_still_advances(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->delete();

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    // -- The 7-day RGPD auto-refusal --------------------------------------

    public function test_the_added_titular_does_not_get_the_process_refused_after_seven_days(): void
    {
        $this->proposalStatus('funding-rgpd-rejected');

        $proposal = $this->makeProcess('Documentos Aprovados');
        $this->addHolder($this->creditManager, $proposal);

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->where('first_holder', false)->first();
        ProposalRgpdConsent::where('account_holder_id', $holder->id)
            ->update(['sent_at' => now()->subDays(10)]);

        Artisan::call('rgpd:check-expired');

        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);
        $this->assertNull(
            ProposalRgpdConsent::where('account_holder_id', $holder->id)->first()->rejected_at,
            'a titular added mid-process must not be auto-refused'
        );
    }

    public function test_an_ordinary_unsigned_consent_is_still_refused_after_seven_days(): void
    {
        $this->proposalStatus('funding-rgpd-rejected');

        $proposal = $this->makeProcess('RGPD enviado');
        ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->update(['sent_at' => now()->subDays(10)]);

        Artisan::call('rgpd:check-expired');

        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    // -- Permissions and limits -------------------------------------------

    public function test_a_consultant_cannot_add_a_titular(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');

        $this->addHolder($this->consultant, $proposal)->assertForbidden();

        $proposal->loadProposalDetails();
        $this->assertCount(1, $proposal->proposalDetails->accountHolders()->get());
    }

    public function test_a_third_titular_is_refused(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal)->assertRedirect();

        $this->addHolder($this->creditManager, $proposal, ['email' => 'terceiro@teste.pt'])
            ->assertSessionHasErrors('titular');

        $proposal->loadProposalDetails();
        $this->assertCount(2, $proposal->proposalDetails->accountHolders()->get());
    }

    public function test_a_closed_process_refuses_a_new_titular(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        $proposal->stage = 'Escriturado';
        $proposal->save();

        $this->addHolder($this->creditManager, $proposal)->assertSessionHasErrors('titular');

        $this->assertSame('Escriturado', $proposal->fresh()->stage);
    }

    public function test_an_invalid_email_is_rejected_before_anything_moves(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        $approvedAt = $proposal->docs_approved_at;

        $this->addHolder($this->creditManager, $proposal, ['email' => 'nao-e-um-email'])
            ->assertSessionHasErrors('email');

        $proposal->refresh();
        $this->assertSame('Documentos Aprovados', $proposal->stage);
        $this->assertEquals($approvedAt->timestamp, $proposal->docs_approved_at->timestamp);
    }
}
