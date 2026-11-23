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

        // The tests that assert on the public page render the Inertia root
        // view, which pulls in the Vite manifest — absent unless assets were
        // built. The props are what matters here, not the asset tags.
        $this->withoutVite();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        // Fixed names (LF-101109): several tests assert that «Maria» (the added
        // 2.º titular) is gone from every log row and history line of the
        // process. A random faker name such as «Mariana …» for a staff user
        // tripped those assertions on rows that rightly keep that user's name.
        $this->creditManager = User::factory()->create(['name' => 'Gestora Crédito Teste', 'email' => 'gestora.credito@teste.pt']);
        $this->creditManager->assignRole('CreditManager');

        $this->consultant = User::factory()->create(['name' => 'Consultor Teste', 'email' => 'consultor@teste.pt']);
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
            // Aceitação obrigatória das CGU + Política de Privacidade (LF-225).
            'terms_accepted' => 'on',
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

    // -- The public documents page must respect the rewind -----------------

    /**
     * Fill the mandatory Cartão de Cidadão (frente + verso) for every titular,
     * which is what the public submit gates on besides the consent.
     */
    private function fillCcForEveryHolder(Proposal $proposal): void
    {
        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $req = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->first();

        foreach ($fresh->proposalDetails->accountHolders()->get() as $holder) {
            foreach (['front', 'back'] as $side) {
                Document::create([
                    'proposal_id'                  => $proposal->id,
                    'account_holder_id'            => $holder->id,
                    'funding_required_document_id' => $req->id,
                    'name'                         => $side . '.pdf',
                    'path'                         => 'documents/' . $side . '.pdf',
                    'document_type'                => 'cc',
                    'is_sensitive'                 => true,
                    'document_side'                => $side,
                ]);
            }
        }
    }

    public function test_the_client_cannot_submit_documents_while_the_added_titular_has_not_signed(): void
    {
        // The rewind keeps docs_request_token and docs_submitted_at on purpose,
        // so whoever holds the public link could otherwise finish the whole
        // documentation phase — and drag the process back to "Documentos em
        // validação" — with a titular who consented to nothing.
        $proposal = $this->makeProcess('Documentos em validação');
        $token = $proposal->docs_request_token;
        $this->addHolder($this->creditManager, $proposal);
        $this->fillCcForEveryHolder($proposal);

        $this->post(route('public.docs.submit', ['token' => $token]))
            ->assertSessionHasErrors('submit');

        $this->assertSame('RGPD enviado', Proposal::find($proposal->id)->stage);
    }

    public function test_the_client_cannot_upload_documents_while_the_added_titular_has_not_signed(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $token = $proposal->docs_request_token;
        $this->addHolder($this->creditManager, $proposal);

        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $holder = $fresh->proposalDetails->accountHolders()->where('first_holder', false)->first();
        $req = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->first();

        $this->post(route('public.docs.upload', ['token' => $token]), [
            'required_document_id' => $req->id,
            'account_holder_id'    => $holder->id,
            'file'                 => \Illuminate\Http\UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('file');

        $this->assertSame(
            0,
            Document::where('proposal_id', $proposal->id)->where('account_holder_id', $holder->id)->count(),
            'a document was stored for a titular who has not consented'
        );
    }

    public function test_the_public_page_says_it_is_waiting_and_offers_nothing(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $token = $proposal->docs_request_token;
        $this->addHolder($this->creditManager, $proposal);

        $this->get(route('public.docs.show', ['token' => $token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('awaitingRgpd', true)
                ->where('canSubmit', false)
                ->where('awaitingRgpdHolders', ['Maria Santos'])
            );
    }

    public function test_an_ordinary_process_keeps_its_public_page_working(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');

        $this->get(route('public.docs.show', ['token' => $proposal->docs_request_token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('awaitingRgpd', false));
    }

    // -- The added titular refusing must not close the process -------------

    private function consentForAddedHolder(Proposal $proposal): ProposalRgpdConsent
    {
        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $holder = $fresh->proposalDetails->accountHolders()->where('first_holder', false)->first();

        return ProposalRgpdConsent::where('account_holder_id', $holder->id)->firstOrFail();
    }

    public function test_the_added_titular_refusing_does_not_close_the_process(): void
    {
        $this->proposalStatus('funding-rgpd-rejected');
        $proposal = $this->makeProcess('Documentos Aprovados');
        $this->addHolder($this->creditManager, $proposal);

        $consent = $this->consentForAddedHolder($proposal);
        $this->post(route('public.rgpd.reject', ['token' => $consent->token]))->assertRedirect();

        $updated = Proposal::find($proposal->id);
        $this->assertSame('RGPD enviado', $updated->stage, 'one click closed a process with months of work behind it');
        $this->assertNotNull($consent->fresh()->rejected_at, 'the refusal still has to be recorded');
    }

    /**
     * A recusa do titular acrescentado deixa o processo vivo, por isso não é
     * uma retirada: o link público dos documentos do 1.º titular continua a
     * abrir (a explicar que falta o RGPD do novo titular), em vez do 404 de um
     * processo expurgado (revisão do #309, 28/09).
     */
    public function test_the_added_titular_refusing_keeps_the_public_documents_link_open(): void
    {
        $this->proposalStatus('funding-rgpd-rejected');
        $proposal = $this->makeProcess('Documentos Aprovados');
        $this->addHolder($this->creditManager, $proposal);
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)
            ->update(['docs_request_token' => 'tok-titular-recusou']);

        // Âncora: antes da recusa o link abre e espera pelo RGPD do novo titular.
        $this->get(route('public.docs.show', 'tok-titular-recusou'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('awaitingRgpd', true));

        $consent = $this->consentForAddedHolder($proposal);
        $this->post(route('public.rgpd.reject', ['token' => $consent->token]))->assertRedirect();
        $this->assertNotNull($consent->fresh()->rejected_at);

        $this->assertFalse(Proposal::find($proposal->id)->rgpdWithdrawn());
        $this->get(route('public.docs.show', 'tok-titular-recusou'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('awaitingRgpd', true));
    }

    /**
     * A corrida da revisão do #309: o pedido leu o processo vivo, a retirada
     * terminou enquanto esperava pelo bloqueio, e o add() escrevia o novo
     * titular num processo expurgado e repunha «RGPD enviado». A etapa relida
     * debaixo do bloqueio recusa.
     */
    public function test_adding_a_titular_to_a_process_withdrawn_mid_request_is_refused(): void
    {
        $this->proposalStatus('funding-rgpd-rejected');
        $proposal = $this->makeProcess('Documentos Aprovados');
        $stale = Proposal::find($proposal->id);
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);

        try {
            \App\Services\SecondHolderService::add($stale, [
                'name' => 'Maria Santos', 'email' => 'maria@teste.pt', 'phone' => '913333333', 'birth_date' => '1992-05-04',
            ], $this->creditManager);
            $this->fail('o titular foi acrescentado a um processo já retirado');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('Recusado RGPD', $e->errors()['titular'][0]);
        }

        $this->assertSame('Recusado RGPD', Proposal::find($proposal->id)->stage);
        $this->assertSame(0, AccountHolder::where('email', 'maria@teste.pt')->count());
    }

    /** Controlo: o mesmo add() num processo vivo acrescenta o titular. */
    public function test_adding_a_titular_to_a_live_process_through_the_service_still_works(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');

        \App\Services\SecondHolderService::add(Proposal::find($proposal->id), [
            'name' => 'Maria Santos', 'email' => 'maria@teste.pt', 'phone' => '913333333', 'birth_date' => '1992-05-04',
        ], $this->creditManager);

        $this->assertSame(1, AccountHolder::where('email', 'maria@teste.pt')->count());
        $this->assertSame('RGPD enviado', Proposal::find($proposal->id)->stage);
    }

    /** E o remove() de um titular num processo retirado a meio nunca o tira de «Recusado RGPD». */
    public function test_removing_the_added_titular_never_reopens_a_process_withdrawn_mid_request(): void
    {
        $this->proposalStatus('funding-rgpd-rejected');
        $proposal = $this->makeProcess('Documentos Aprovados');
        $this->addHolder($this->creditManager, $proposal)->assertRedirect();
        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $added = $fresh->proposalDetails->accountHolders()->where('first_holder', false)->first();
        $this->assertNotNull($added);

        $stale = Proposal::find($proposal->id);
        \Illuminate\Support\Facades\DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);

        \App\Services\SecondHolderService::remove($stale, $added, $this->creditManager);

        $this->assertSame('Recusado RGPD', Proposal::find($proposal->id)->stage);
        $this->assertNull(AccountHolder::find($added->id), 'os dados do titular acrescentado saem na mesma');
    }

    public function test_the_original_titular_refusing_still_closes_the_process(): void
    {
        $this->proposalStatus('funding-rgpd-rejected');
        $proposal = $this->makeProcess('RGPD enviado');
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->first();

        $this->post(route('public.rgpd.reject', ['token' => $consent->token]))->assertRedirect();

        $this->assertSame('Recusado RGPD', Proposal::find($proposal->id)->stage);
    }

    // -- Removing the added titular ----------------------------------------

    private function removeAddedHolder(User $as, Proposal $proposal)
    {
        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $holder = $fresh->proposalDetails->accountHolders()->where('first_holder', false)->first();

        return $this->actingAs($as)->delete(route('process.remove-holder', [
            'proposalId' => $proposal->id,
            'holderId'   => $holder->id,
        ]));
    }

    public function test_removing_the_added_titular_restores_the_process(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        $document = $this->approveOneDocumentFor($proposal);
        $this->addHolder($this->creditManager, $proposal);

        $this->removeAddedHolder($this->creditManager, $proposal)->assertRedirect();

        $updated = Proposal::find($proposal->id);
        $updated->loadProposalDetails();

        $this->assertCount(1, $updated->proposalDetails->accountHolders()->get());
        $this->assertSame('Documentos em validação', $updated->stage);
        $this->assertSame('approved', $document->fresh()->review_status, 'the 1st titular lost a verdict');
    }

    public function test_removing_the_added_titular_deletes_his_data(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);

        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $holder = $fresh->proposalDetails->accountHolders()->where('first_holder', false)->first();
        Document::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'name'              => 'dele.pdf',
            'path'              => 'documents/dele.pdf',
        ]);

        $this->removeAddedHolder($this->creditManager, $proposal);

        $this->assertSame(0, Document::where('account_holder_id', $holder->id)->count());
        $this->assertSame(0, ProposalRgpdConsent::where('account_holder_id', $holder->id)->count());
    }

    /**
     * LF-100724 — um disco que recusa apagar o ficheiro do titular: o titular
     * NÃO é removido (antes era, e a linha do documento ficava sem processo nem
     * titular, fora do alcance de qualquer purge), e diz-se porquê.
     */
    public function test_a_disk_that_refuses_the_holders_file_keeps_the_holder_and_says_so(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);

        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $holder = $fresh->proposalDetails->accountHolders()->where('first_holder', false)->first();
        $document = Document::create([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'name'              => 'dele.pdf',
            'path'              => 'documents/dele-recusado.pdf',
        ]);

        $refuses = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class)->shouldIgnoreMissing();
        $refuses->shouldReceive('exists')->with('documents/dele-recusado.pdf')->andReturn(true);
        $refuses->shouldReceive('delete')->with('documents/dele-recusado.pdf')->andReturn(false);
        \Illuminate\Support\Facades\Storage::set('private', $refuses);

        $this->removeAddedHolder($this->creditManager, $proposal)
            ->assertSessionHasErrors('titular');

        $this->assertNotNull(\App\Models\AccountHolder::find($holder->id), 'o titular foi removido com o ficheiro dele ainda no disco');
        $this->assertSame($holder->id, $document->fresh()?->account_holder_id);
    }

    /** Uma linha de `notifications` com a forma que o BaseNotification::toArray() grava. */
    private function bell(string $type, string $title, array $payload, ?Proposal $related): string
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\DB::table('notifications')->insert([
            'id'              => $id,
            'type'            => 'App\\Notifications\\X',
            'notifiable_type' => User::class,
            'notifiable_id'   => $this->creditManager->id,
            'data'            => json_encode([
                'type'               => $type,
                'title'              => $title,
                'data'               => $payload,
                'related_model_type' => $related ? Proposal::class : null,
                'related_model_id'   => $related?->id,
            ]),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return $id;
    }

    /**
     * LF-100517: os sinos que nomeiam o titular removido saem com ele (nome,
     * email, NIF, telefone); os do 1.º titular e os do processo ficam, e os
     * sinos de outro processo não são tocados.
     */
    public function test_removing_the_added_titular_deletes_the_bells_that_name_him(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);

        // Ele assinou a página RGPD: o NIF e o telefone que preencheu ficam no consentimento.
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->where('client_email', 'maria@teste.pt')
            ->update(['client_nif' => '234567890', 'client_phone' => '+351 913 333 333', 'signed_at' => now()]);

        $other = $this->makeProcess('Documentos em validação');

        $his = [
            // RgpdConsentController: nome, email, NIF e telefone.
            'confirmed' => $this->bell('rgpd_consent_confirmed', 'RGPD assinado', [
                'client_name' => 'Maria Santos', 'client_email' => 'maria@teste.pt',
                'client_nif' => '234567890', 'client_phone' => '+351 913 333 333', 'proposal_id' => $proposal->id,
            ], $proposal),
            // ProcessClientEmailReplyController: só o nome e o proposal_id, sem modelo relacionado.
            'reply' => $this->bell('funding_documents_submitted', 'Documentos submetidos', [
                'client_name' => 'Maria Santos', 'proposal_id' => $proposal->id, 'signed_reply' => true,
            ], null),
            'request' => $this->bell('rgpd_consent_request', 'Pedido RGPD', [
                'client_name' => 'Maria Santos', 'client_email' => 'MARIA@teste.pt',
            ], $proposal),
            // Só o NIF (número inteiro), noutra chave.
            'nif_only' => $this->bell('some_type', 'Atualização', ['nif' => 234567890], $proposal),
            // O nome dele no meio do título de um sino do processo inteiro.
            'title' => $this->bell('process_note_added', 'Nota nova: falar com Maria Santos amanhã', [], $proposal),
        ];
        $kept = [
            'first_confirmed' => $this->bell('rgpd_consent_confirmed', 'RGPD assinado', [
                'client_name' => 'João Silva', 'client_email' => 'joao@teste.pt', 'client_phone' => '912345678', 'proposal_id' => $proposal->id,
            ], $proposal),
            'process' => $this->bell('funding_proposal_created', 'Novo processo — João Silva', ['client_name' => 'João Silva'], $proposal),
            // Sem nome inteiro dele, só uma palavra.
            'word' => $this->bell('process_note_added', 'Nota: o Santos ligou', [], $proposal),
            'other_process' => $this->bell('rgpd_consent_confirmed', 'RGPD assinado', [
                'client_name' => 'Maria Santos', 'client_nif' => '234567890',
            ], $other),
        ];

        $this->removeAddedHolder($this->creditManager, $proposal)->assertRedirect();

        $remaining = \Illuminate\Support\Facades\DB::table('notifications')->pluck('id')->all();
        foreach ($his as $name => $id) {
            $this->assertNotContains($id, $remaining, "o sino {$name} ainda nomeia o titular removido");
        }
        foreach ($kept as $name => $id) {
            $this->assertContains($id, $remaining, "o sino {$name} não devia ter saído");
        }

        // Nenhum sino deste processo traz o nome, o NIF ou o telefone dele.
        $linked = \App\Support\ProcessNotificationLinks::whereLinkedTo(\Illuminate\Support\Facades\DB::table('notifications'), [$proposal->id])
            ->pluck('data')->map(fn ($d) => json_encode(json_decode($d, true), JSON_UNESCAPED_UNICODE))->implode("\n");
        $this->assertStringNotContainsString('Maria Santos', $linked);
        $this->assertStringNotContainsString('234567890', $linked);
        $this->assertStringNotContainsString('913 333 333', $linked);
        $this->assertStringContainsString('João Silva', $linked);
    }

    /** O que ele partilha com o 1.º titular (homónimo, email do casal) não apaga os sinos do 1.º. */
    public function test_removing_a_homonym_titular_keeps_the_first_holders_bells(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal, ['name' => 'João Silva', 'email' => 'joao.outro@teste.pt']);

        $first = $this->bell('rgpd_consent_confirmed', 'RGPD assinado', [
            'client_name' => 'João Silva', 'client_email' => 'joao@teste.pt', 'proposal_id' => $proposal->id,
        ], $proposal);
        $his = $this->bell('rgpd_consent_request', 'Pedido RGPD', [
            'client_name' => 'João Silva', 'client_email' => 'joao.outro@teste.pt',
        ], $proposal);

        $this->removeAddedHolder($this->creditManager, $proposal)->assertRedirect();

        $this->assertTrue(\Illuminate\Support\Facades\DB::table('notifications')->where('id', $first)->exists());
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('notifications')->where('id', $his)->exists());
    }

    /** O titular acrescentado e o consentimento dele, para os cenários dos sinos. */
    private function addedHolderOf(Proposal $proposal): array
    {
        $fresh = Proposal::find($proposal->id);
        $fresh->loadProposalDetails();
        $holder = $fresh->proposalDetails->accountHolders()->where('first_holder', false)->first();

        return [$holder, ProposalRgpdConsent::where('account_holder_id', $holder->id)->first()];
    }

    /** Remove o acrescentado e devolve [ids que ficaram => true]. */
    private function removeAndListBells(Proposal $proposal): array
    {
        $this->removeAddedHolder($this->creditManager, $proposal)->assertRedirect();

        return array_flip(\Illuminate\Support\Facades\DB::table('notifications')->pluck('id')->all());
    }

    /** O nome de quem fica dentro do nome dele: «Pedro João Silva» sai, «João Silva» fica. */
    public function test_a_removed_name_containing_the_first_holders_name_is_still_found(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal, ['name' => 'Pedro João Silva', 'email' => 'pedro@teste.pt']);

        $his   = $this->bell('process_note_added', 'Nota: ligar a Pedro João Silva amanhã', [], $proposal);
        $first = $this->bell('process_note_added', 'Nota: ligar a João Silva amanhã', ['client_name' => 'João Silva'], $proposal);

        $left = $this->removeAndListBells($proposal);

        $this->assertArrayNotHasKey($his, $left);
        $this->assertArrayHasKey($first, $left);
    }

    /** O nome dele dentro do nome de quem fica: «Maria Santos» não apanha «Ana Maria Santos». */
    public function test_a_removed_name_inside_the_first_holders_name_keeps_his_bells(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $proposal->loadProposalDetails();
        $first = $proposal->proposalDetails->accountHolders()->first();
        $first->forceFill(['name' => 'Ana Maria Santos'])->save();
        ProposalRgpdConsent::where('account_holder_id', $first->id)->update(['client_name' => 'Ana Maria Santos']);
        $this->addHolder($this->creditManager, $proposal); // Maria Santos

        $firstBell = $this->bell('process_note_added', 'Nota: ligar a Ana Maria Santos', ['client_name' => 'Ana Maria Santos'], $proposal);
        $his       = $this->bell('process_note_added', 'Nota: ligar a Maria Santos', [], $proposal);
        $both      = $this->bell('process_note_added', 'Ana Maria Santos e Maria Santos assinaram', [], $proposal);

        $left = $this->removeAndListBells($proposal);

        $this->assertArrayHasKey($firstBell, $left);
        $this->assertArrayNotHasKey($his, $left);
        $this->assertArrayNotHasKey($both, $left);
    }

    /** Um 2.º titular com o nome do consultor não leva os sinos que trazem o consultor. */
    public function test_a_titular_named_like_the_consultant_keeps_the_bells_naming_the_consultant(): void
    {
        $this->consultant->forceFill(['name' => 'Maria Santos'])->save();
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal); // Maria Santos

        $first = $this->bell('rgpd_consent_request', 'Pedido RGPD', [
            'client_name' => 'João Silva', 'consultant_name' => 'Maria Santos', 'author_name' => 'Maria Santos',
        ], $proposal);
        $his = $this->bell('rgpd_consent_request', 'Pedido RGPD', [
            'client_name' => 'Maria Santos', 'consultant_name' => 'Maria Santos',
        ], $proposal);

        $left = $this->removeAndListBells($proposal);

        $this->assertArrayHasKey($first, $left);
        $this->assertArrayNotHasKey($his, $left);
    }

    /** O casal com um só email e um só telefone: os sinos do 1.º titular ficam. */
    public function test_a_shared_email_or_phone_never_takes_the_first_holders_bells(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);
        [$added, $consent] = $this->addedHolderOf($proposal);
        $added->forceFill(['email' => 'joao@teste.pt', 'phone_number' => '912345678'])->save();
        $consent->forceFill(['client_email' => 'joao@teste.pt', 'client_phone' => '912 345 678'])->save();

        $byEmail = $this->bell('rgpd_consent_request', 'Pedido RGPD', ['client_name' => 'João Silva', 'client_email' => 'joao@teste.pt'], $proposal);
        $byPhone = $this->bell('rgpd_consent_confirmed', 'RGPD assinado', ['client_name' => 'João Silva', 'client_phone' => '+351 912 345 678'], $proposal);
        $his     = $this->bell('rgpd_consent_request', 'Pedido RGPD', ['client_name' => 'Maria Santos', 'client_email' => 'joao@teste.pt'], $proposal);

        $left = $this->removeAndListBells($proposal);

        $this->assertArrayHasKey($byEmail, $left, 'o email do casal apagou o sino do 1.º titular');
        $this->assertArrayHasKey($byPhone, $left, 'o telefone partilhado apagou o sino do 1.º titular');
        $this->assertArrayNotHasKey($his, $left);
    }

    /** Um consentimento já expurgado («Removido») não apaga os sinos com o marcador. */
    public function test_the_purge_placeholder_never_identifies_the_removed_titular(): void
    {
        $ph = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);
        [, $consent] = $this->addedHolderOf($proposal);
        $consent->forceFill(['client_name' => $ph, 'client_email' => $ph])->save();

        $first = $this->bell('rgpd_consent_request', 'Pedido RGPD', ['client_name' => 'João Silva', 'recipient_name' => $ph], $proposal);

        $left = $this->removeAndListBells($proposal);

        $this->assertArrayHasKey($first, $left);
    }

    /**
     * LF-100488: o 2.º titular removido não fica na linha «2.º titular
     * adicionado» nem nas linhas de log de outros tipos (pedido RGPD, lembretes).
     * Ficam os registos (evento, estado, datas, message_id); o 1.º titular
     * não é tocado.
     */
    public function test_removing_the_added_titular_purges_his_history_lines_and_email_log_rows(): void
    {
        $ph = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal)->assertSessionHasNoErrors();

        $mk = fn (string $type, string $email, string $name) => \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => $type,
            'recipient_email' => $email, 'recipient_name' => $name,
            'subject' => 'Pedido para ' . $name, 'context' => ['reminder_day' => 3],
            'dedupe_key' => $type . '-k', 'sent_at' => now()->subDay(),
        ]);
        $mk('rgpd_consent_request', 'MARIA@teste.pt', 'Maria Santos');
        $mk('rgpd_consent_reminder', 'maria@teste.pt', 'Maria Santos');
        $kept = $mk('rgpd_consent_request', 'joao@teste.pt', 'João Silva');

        // Uma linha de outro processo com o mesmo endereço não é tocada.
        $other = $this->makeProcess('Novo');
        $otherLog = \App\Models\ProposalEmailLog::create([
            'proposal_id' => $other->id, 'email_type_key' => 'rgpd_consent_request',
            'recipient_email' => 'maria@teste.pt', 'recipient_name' => 'Maria Santos',
            'subject' => 'x', 'sent_at' => now(),
        ]);

        $historyIds = ProposalStatusHistory::where('proposal_id', $proposal->id)->pluck('id');
        $this->assertTrue(ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', '%Maria Santos (maria@teste.pt)%')->exists(), 'fixture: a linha de adição existe');
        $logCount = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)->count();

        $this->removeAddedHolder($this->creditManager, $proposal);

        // Linhas de histórico: o evento fica, o nome e o email saem.
        foreach (ProposalStatusHistory::where('proposal_id', $proposal->id)->get() as $h) {
            $this->assertStringNotContainsStringIgnoringCase('Maria', (string) $h->description);
            $this->assertStringNotContainsStringIgnoringCase('maria@teste.pt', (string) $h->description);
        }
        $added = ProposalStatusHistory::whereIn('id', $historyIds)->where('description', 'like', '2.º titular adicionado:%')->first();
        $this->assertNotNull($added, 'o evento da adição fica no histórico');
        $this->assertStringContainsString($ph, $added->description);

        // Logs: todas as linhas a ele endereçadas, de qualquer tipo, sem nome/endereço; as linhas ficam.
        $logs = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)->get();
        $this->assertSame($logCount, $logs->count());
        $this->assertSame([], $logs->filter(fn ($l) => stripos((string) $l->recipient_email, 'maria') !== false
            || stripos((string) $l->recipient_name, 'Maria') !== false || stripos((string) $l->subject, 'Maria') !== false)->all());
        $this->assertContains('rgpd_consent_reminder', $logs->where('recipient_email', $ph)->pluck('email_type_key')->all());
        $this->assertContains('rgpd_consent_request', $logs->where('recipient_email', $ph)->pluck('email_type_key')->all());

        // O 1.º titular e o outro processo ficam como estavam.
        $this->assertSame('joao@teste.pt', $kept->fresh()->recipient_email);
        $this->assertSame('João Silva', $kept->fresh()->recipient_name);
        $this->assertSame('maria@teste.pt', $otherLog->fresh()->recipient_email);
    }

    /**
     * LF-100488 round 2: o histórico só perde as linhas que o código escreve
     * sobre ele (adição exacta; «<nome> respondeu ao email «»), nunca o nome
     * solto noutras linhas; o email só com fronteiras.
     *
     * @return array{0: Proposal, 1: array<string,int>} processo e ids das linhas de controlo
     */
    private function removeWithHistoryCollisions(string $firstName, string $removedName, string $removedEmail, array $controls): array
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $proposal->loadProposalDetails();
        $proposal->proposalDetails->accountHolders()->where('first_holder', true)->update(['name' => $firstName]);
        $this->addHolder($this->creditManager, $proposal, ['name' => $removedName, 'email' => $removedEmail])
            ->assertSessionHasNoErrors();

        $ids = [];
        foreach ($controls as $key => $text) {
            $ids[$key] = ProposalStatusHistory::create([
                'proposal_id' => $proposal->id, 'proposal_status_id' => $proposal->proposal_status_id,
                'user_id' => $this->creditManager->id, 'description' => $text,
            ])->id;
        }
        $this->removeAddedHolder($this->creditManager, $proposal)->assertRedirect();

        return [$proposal, $ids];
    }

    private function assertHistoryUntouched(array $controls, array $ids): void
    {
        foreach ($controls as $key => $text) {
            $this->assertSame($text, ProposalStatusHistory::find($ids[$key])->description, "linha de controlo «{$key}» foi alterada");
        }
    }

    public function test_removal_does_not_touch_a_first_holder_whose_name_contains_the_removed_name(): void
    {
        $ph = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        $controls = [
            'reply1' => 'Ana Silva Costa respondeu ao email «Docs» com 1 documento assinado — aguarda validação.',
            'free'   => 'Nota: falei com a Ana Silva ontem.',
        ];
        [$proposal, $ids] = $this->removeWithHistoryCollisions('Ana Silva Costa', 'Ana Silva', 'ana.s@teste.pt', $controls + [
            'reply2' => 'Ana Silva respondeu ao email «Docs» com 1 documento assinado — aguarda validação.',
        ]);

        $this->assertHistoryUntouched($controls, $ids);
        $this->assertSame($ph . ' respondeu ao email «Docs» com 1 documento assinado — aguarda validação.',
            ProposalStatusHistory::find($ids['reply2'])->description);
    }

    public function test_removal_keeps_the_first_holders_reply_lines_when_both_have_the_same_name(): void
    {
        $controls = ['reply' => 'João Silva respondeu ao email «Docs» com 1 documento assinado — aguarda validação.'];
        [$proposal, $ids] = $this->removeWithHistoryCollisions('João Silva', 'João Silva', 'joao2@teste.pt', $controls);

        $this->assertHistoryUntouched($controls, $ids);
        // A linha da adição é inequívoca (leva o email dele) e foi limpa.
        $added = ProposalStatusHistory::where('proposal_id', $proposal->id)->where('description', 'like', '2.º titular adicionado:%')->first();
        $this->assertStringNotContainsString('joao2@teste.pt', $added->description);
        $this->assertStringContainsString('2.º titular adicionado: ' . \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER . ' (', $added->description);
    }

    public function test_removal_of_a_short_or_common_word_name_leaves_other_lines_byte_for_byte(): void
    {
        foreach (['Sá', 'Banco'] as $i => $removed) {
            $controls = [
                'a' => 'Rui Sá respondeu ao email «Docs» com 1 documento assinado — aguarda validação.',
                'b' => 'Proposta enviada ao Banco CGD. Sá Nogueira Lda.',
            ];
            [, $ids] = $this->removeWithHistoryCollisions('Rui Sá', $removed, "x{$i}@teste.pt", $controls);
            $this->assertHistoryUntouched($controls, $ids);
        }
    }

    public function test_removing_ana_does_not_touch_joana_but_does_scrub_her_own_address(): void
    {
        $ph = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        $controls = [
            'joana' => 'Contacto: joana@teste.pt, anaa@teste.pt, x.ana@teste.pt, ana@teste.pt.pt e ana@teste.ptx.',
        ];
        [, $ids] = $this->removeWithHistoryCollisions('João Silva', 'Ana Lima', 'ana@teste.pt', $controls + [
            'own' => 'Enviado para (ana@teste.pt) e ANA@teste.pt.',
        ]);

        $this->assertHistoryUntouched($controls, $ids);
        $this->assertSame("Enviado para ({$ph}) e {$ph}.", ProposalStatusHistory::find($ids['own'])->description);
    }

    public function test_removal_clears_the_recipient_holder_id_of_his_process_notes_only(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal)->assertSessionHasNoErrors();
        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails->accountHolders;
        $second = $holders->firstWhere('first_holder', false);
        $first = $holders->firstWhere('first_holder', true);

        $mk = fn (int $holderId) => \App\Models\ProcessNote::create([
            'proposal_id' => $proposal->id, 'user_id' => $this->creditManager->id,
            'note' => 'n', 'recipient_holder_id' => $holderId,
        ]);
        $toSecond = $mk($second->id);
        $toFirst = $mk($first->id);

        $this->removeAddedHolder($this->creditManager, $proposal)->assertRedirect();

        $this->assertNull($toSecond->fresh()->recipient_holder_id);
        $this->assertSame($first->id, $toFirst->fresh()->recipient_holder_id);
    }

    public function test_a_titular_registered_with_the_process_can_never_be_removed(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $proposal->loadProposalDetails();
        $firstHolder = $proposal->proposalDetails->accountHolders()->first();

        $this->actingAs($this->creditManager)
            ->delete(route('process.remove-holder', [
                'proposalId' => $proposal->id,
                'holderId'   => $firstHolder->id,
            ]))
            ->assertSessionHasErrors('titular');

        $this->assertNotNull($firstHolder->fresh(), 'the process lost its only titular');
    }

    public function test_a_consultant_cannot_remove_a_titular(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $this->addHolder($this->creditManager, $proposal);

        $this->removeAddedHolder($this->consultant, $proposal)->assertForbidden();
    }

    public function test_removal_reopens_the_public_page(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');
        $token = $proposal->docs_request_token;
        $this->addHolder($this->creditManager, $proposal);
        $this->removeAddedHolder($this->creditManager, $proposal);

        $this->get(route('public.docs.show', ['token' => $token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('awaitingRgpd', false));
    }

    // -- The RGPD gate -----------------------------------------------------

    public function test_a_single_titular_signed_process_still_advances(): void
    {
        // The positive regression the first cut of this suite was missing:
        // the per-titular gate must not disturb the ordinary case.
        $proposal = $this->makeProcess('Documentos Aprovados');

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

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

    /**
     * "Legacy" deixou de se inferir da ausência de consentimentos e passou a ser
     * explícito: proposals.rgpd_consent_flow_exempt, marcado uma vez pelo
     * backfill da migração 2026_08_30_090000. A ausência sozinha já não abre o
     * portão — ver RgpdConsentGateTest, onde o mesmo processo SEM a marca é
     * corretamente bloqueado.
     */
    public function test_a_legacy_process_without_consents_still_advances(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->delete();
        $proposal->forceFill(['rgpd_consent_flow_exempt' => true])->save();

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    /** E sem a marca, o mesmo processo sem consentimentos NÃO avança. */
    public function test_a_process_without_consents_and_without_the_legacy_mark_is_blocked(): void
    {
        $proposal = $this->makeProcess('Documentos Aprovados');
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->delete();

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertSessionHasErrors('stage');

        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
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

    public function test_recreating_the_first_titulars_consent_does_not_buy_him_the_exemption(): void
    {
        // The exemption is a property of the TITULAR, not of a consent
        // timestamp. Keyed off "created after the documents request" instead,
        // an ordinary process escaped the 7-day deadline for good as soon as
        // the 1st titular's email was corrected and the request re-sent.
        $this->proposalStatus('funding-rgpd-rejected');

        $proposal = $this->makeProcess('RGPD enviado');
        $proposal->docs_request_sent_at = now()->subDays(30);
        $proposal->save();

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->first();

        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['superseded_at' => now()]);
        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_email'      => 'joao@teste.pt',
            'client_name'       => 'João Silva',
            'token'             => 'rgpd' . uniqid(),
            'sent_at'           => now()->subDays(10),
        ])->save();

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

    public function test_a_process_already_with_the_banks_refuses_a_new_titular(): void
    {
        // A rewind cannot survive the bank stages: a scheduled send would keep
        // firing while the card that cancels it disappears from the detail
        // page, and the analysis the banks hold describes one titular anyway.
        foreach (['Simulação banco', 'Simulação de Bancos Enviada', 'Banco Selecionado', 'Crédito Aprovado', 'Escrituras Agendada'] as $stage) {
            $proposal = $this->makeProcess('Documentos Aprovados');
            $proposal->stage = $stage;
            $proposal->save();

            $this->addHolder($this->creditManager, $proposal, ['email' => uniqid() . '@teste.pt'])
                ->assertSessionHasErrors('titular');

            $this->assertSame($stage, $proposal->fresh()->stage);

            $proposal->loadProposalDetails();
            $this->assertCount(
                1,
                $proposal->proposalDetails->accountHolders()->get(),
                "a titular was added at {$stage}"
            );
        }
    }

    public function test_a_duplicate_of_the_first_titular_is_refused(): void
    {
        $proposal = $this->makeProcess('Documentos em validação');

        $this->addHolder($this->creditManager, $proposal, ['email' => 'joao@teste.pt'])
            ->assertSessionHasErrors('titular');

        $proposal->loadProposalDetails();
        $this->assertCount(1, $proposal->proposalDetails->accountHolders()->get());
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
