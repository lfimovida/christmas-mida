<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\PropertyDocumentRequestService;
use App\Services\RgpdConsentWithdrawalService;
use App\Support\ConsentDocumentScope;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * LF-1494 — «Crédito Empresarial (Hipotecário)».
 *
 * The client of this type is a company: the process carries the company's
 * name, NIF and email, and its account holders are the managing partners
 * (sócios-gerentes), as many as the company has. Each partner signs their own
 * RGPD consent, which names the company. No document is requested until the
 * bank sends its list, and only the credit-management roles can pick the type.
 */
class CompanyCreditProcessTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'Crédito Empresarial';

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->fundingStatus();

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    // ————————————————————————————— helpers —————————————————————————————

    private function fundingStatus(): ProposalStatus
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

        return $status;
    }

    private function createPayload(array $overrides = []): array
    {
        return array_merge([
            'requested_capital' => 250000,
            'financing_type'    => self::TYPE,
            'company_name'      => 'Construções Ribeiro, Lda',
            'company_nif'       => '509876543',
            'company_email'     => 'Geral@Ribeiro.pt',
            // The first managing partner rides on the client_* fields.
            'client_name'       => 'Ana Ribeiro',
            'client_birth_date' => '1975-03-02',
            'client_email'      => 'ana@ribeiro.pt',
            'client_phone'      => '912000001',
            'partners'          => [
                ['name' => 'Bruno Ribeiro', 'birth_date' => '1978-06-10', 'email' => 'bruno@ribeiro.pt', 'phone' => '912000002'],
                ['name' => 'Carla Ribeiro', 'birth_date' => '1981-09-21', 'email' => 'carla@ribeiro.pt', 'phone' => '912000003'],
            ],
        ], $overrides);
    }

    private function createAs(User $user, array $overrides = [])
    {
        return $this->actingAs($user)->post(route('process.store'), $this->createPayload($overrides));
    }

    private function lastProcess(): Proposal
    {
        $proposal = Proposal::where('business_sector_id', 2)->latest('id')->firstOrFail();
        $proposal->loadProposalDetails();

        return $proposal;
    }

    /** A company process with `$partners` managing partners, at `$stage`. */
    private function makeCompanyProcess(int $partners = 2, string $stage = 'RGPD enviado'): Proposal
    {
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $this->fundingStatus()->id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
        ]);
        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => self::TYPE,
            'requested_capital' => 250000,
            'company_name'      => 'Construções Ribeiro, Lda',
            'company_nif'       => '509876543',
            'company_email'     => 'geral@ribeiro.pt',
        ]);
        for ($i = 1; $i <= $partners; $i++) {
            $holder = (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => "Sócio {$i}",
                'email'               => "socio{$i}@ribeiro.pt",
                'phone_number'        => '91200000' . $i,
                'birth_date'          => '1980-01-01',
                'first_holder'        => $i === 1,
            ]);
            $holder->save();
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'client_email'      => $holder->email,
                'client_name'       => $holder->name,
                'token'             => 'rgpd-' . $i . '-' . uniqid(),
                'sent_at'           => now()->subDay(),
            ])->save();
        }

        return $proposal->fresh();
    }

    private function sign(ProposalRgpdConsent $consent, string $nif = '123456789')
    {
        return $this->post(route('public.rgpd.accept', ['token' => $consent->token]), [
            'name'           => $consent->client_name,
            'email'          => $consent->client_email,
            'nif'            => $nif,
            'phone'          => '912000009',
            'terms_accepted' => 'on',
        ]);
    }

    private function detailProps(Proposal $proposal): array
    {
        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props']['proposal'];
    }

    // ——— Creating a company process ———

    public function test_a_credit_manager_creates_a_company_process_with_every_managing_partner(): void
    {
        $this->createAs($this->creditManager)->assertRedirect();

        $proposal = $this->lastProcess();
        $details = $proposal->proposalDetails;
        $this->assertSame(self::TYPE, $details->financing_type);
        $this->assertSame('Construções Ribeiro, Lda', $details->company_name);
        $this->assertSame('509876543', $details->company_nif);
        $this->assertSame('geral@ribeiro.pt', $details->company_email, 'the company email is stored lower-cased');

        $holders = $details->accountHolders()->orderBy('id')->get();
        $this->assertSame(['Ana Ribeiro', 'Bruno Ribeiro', 'Carla Ribeiro'], $holders->pluck('name')->all(),
            'three managing partners must become three account holders, with no limit of two');
        $this->assertSame([true, false, false], $holders->map(fn ($h) => (bool) $h->first_holder)->all());

        foreach ($holders as $holder) {
            $consent = ProposalRgpdConsent::where('account_holder_id', $holder->id)->first();
            $this->assertNotNull($consent, "{$holder->name} got no RGPD consent");
            $this->assertNotNull($consent->sent_at, "the RGPD request never left for {$holder->name}");
            $this->assertSame($holder->email, $consent->client_email, 'each partner is asked at their own email');
        }
        $this->assertSame(0, ProposalRgpdConsent::where('client_email', 'geral@ribeiro.pt')->count(),
            'the company email never receives the RGPD request');
    }

    public function test_the_ceo_and_the_credit_team_manager_can_also_pick_the_type(): void
    {
        foreach (['CEO', 'CreditTeamManager'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);

            $this->createAs($user, ['company_nif' => $role === 'CEO' ? '509876540' : '509876541'])->assertSessionHasNoErrors();
            $this->assertSame(self::TYPE, $this->lastProcess()->proposalDetails->financing_type, "{$role} could not create it");
        }
    }

    public function test_other_roles_that_create_processes_are_refused_the_type(): void
    {
        foreach (['Coordinator', 'TeamDirector', 'OperationsDirector'] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role);

            $this->createAs($user)->assertSessionHasErrors('financing_type');
        }

        $this->assertSame(0, FundingProposal::where('financing_type', self::TYPE)->count());
    }

    public function test_the_company_data_is_required_and_its_nif_has_nine_digits(): void
    {
        $this->createAs($this->creditManager, ['company_name' => '', 'company_nif' => '12345', 'company_email' => 'nao-e-email'])
            ->assertSessionHasErrors([
                'company_name'  => 'O nome da empresa é obrigatório.',
                'company_nif'   => 'O NIF da empresa deve ter 9 dígitos.',
                'company_email' => 'O email da empresa deve ser um endereço válido.',
            ]);
    }

    public function test_every_managing_partner_needs_name_birth_date_email_and_phone(): void
    {
        $this->createAs($this->creditManager, ['partners' => [['name' => '', 'birth_date' => '', 'email' => 'x', 'phone' => '']]])
            ->assertSessionHasErrors(['partners.0.name', 'partners.0.birth_date', 'partners.0.email', 'partners.0.phone']);
    }

    public function test_a_private_person_process_is_unchanged_and_ignores_company_fields(): void
    {
        $this->createAs($this->creditManager, [
            'financing_type' => 'Nova Aquisição',
            'partners'       => [],
        ])->assertSessionHasNoErrors();

        $details = $this->lastProcess()->proposalDetails;
        $this->assertNull($details->company_name);
        $this->assertNull($details->company_nif);
        $this->assertCount(1, $details->accountHolders()->get());
    }

    // ——— Where the type is not offered ———

    public function test_the_public_form_and_the_emission_wizard_refuse_the_type(): void
    {
        $this->post(route('financiamento.store'), [
            'requested_capital' => 100000,
            'financing_type'    => self::TYPE,
            'client_name'       => 'Visitante',
            'client_email'      => 'visitante@teste.pt',
            'client_phone'      => '912345678',
        ])->assertSessionHasErrors('financing_type');

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        // The wizard's routes need its session (EnsureProposalSessionExists).
        $this->actingAs($consultant)
            ->withSession(['proposal' => ['business_sector_id' => 2, 'steps' => []]])
            ->post(route('proposal.funding-details-post'), [
                'requested_capital' => 100000,
                'financing_type'    => self::TYPE,
            ])
            ->assertSessionHasErrors('financing_type');
    }

    // ——— Adding managing partners later ———

    public function test_a_third_and_fourth_managing_partner_can_be_added_to_a_running_process(): void
    {
        $proposal = $this->makeCompanyProcess(2);

        foreach (['dora@ribeiro.pt', 'eva@ribeiro.pt'] as $i => $email) {
            $this->actingAs($this->creditManager)->post(route('process.add-holder', ['proposalId' => $proposal->id]), [
                'name'       => 'Sócia ' . ($i + 3),
                'email'      => $email,
                'phone'      => '913333333',
                'birth_date' => '1985-02-02',
            ])->assertSessionHasNoErrors()
              ->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Sócio-gerente adicionado.'));
        }

        $proposal->loadProposalDetails();
        $this->assertCount(4, $proposal->proposalDetails->accountHolders()->get());
        $this->assertSame(4, ProposalRgpdConsent::where('proposal_id', $proposal->id)->whereNotNull('sent_at')->count());
    }

    public function test_removing_a_partner_added_mid_process_takes_their_name_out_of_the_history(): void
    {
        $proposal = $this->makeCompanyProcess(2);

        $this->actingAs($this->creditManager)->post(route('process.add-holder', ['proposalId' => $proposal->id]), [
            'name'       => 'Dora Quintela',
            'email'      => 'dora@ribeiro.pt',
            'phone'      => '913333333',
            'birth_date' => '1985-02-02',
        ])->assertSessionHasNoErrors();
        $added = AccountHolder::where('email', 'dora@ribeiro.pt')->firstOrFail();
        $this->assertTrue(\App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', 'Sócio-gerente adicionado: Dora Quintela (dora@ribeiro.pt).%')->exists());

        \App\Services\SecondHolderService::remove($proposal->fresh(), $added->fresh(), $this->creditManager);

        $history = \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->pluck('description')->implode("\n");
        $this->assertStringNotContainsString('Dora Quintela', $history);
        $this->assertStringNotContainsString('dora@ribeiro.pt', $history);
        $this->assertStringContainsString('Sócio-gerente adicionado: ' . RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $history);
    }

    public function test_a_private_person_process_still_stops_at_two_holders(): void
    {
        $proposal = $this->makeCompanyProcess(2);
        $proposal->proposalDetails->update(['financing_type' => 'Nova Aquisição']);

        $this->actingAs($this->creditManager)->post(route('process.add-holder', ['proposalId' => $proposal->id]), [
            'name'       => 'Terceiro',
            'email'      => 'terceiro@teste.pt',
            'phone'      => '913333333',
            'birth_date' => '1985-02-02',
        ])->assertSessionHasErrors(['titular' => 'Este processo já tem dois titulares.']);
    }

    // ——— RGPD: the company in what the partner sees and signs ———

    public function test_the_signing_page_names_the_company_the_partner_represents(): void
    {
        $proposal = $this->makeCompanyProcess(2);
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->orderBy('id')->first();

        $this->get(route('public.rgpd.show', ['token' => $consent->token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('company.name', 'Construções Ribeiro, Lda')
                ->where('company.nif', '509876543')
                ->where('company.email', 'geral@ribeiro.pt')
                ->where('scopeDocuments', [])
                ->where('documentsPaused', true));
    }

    public function test_the_signing_page_of_a_private_person_has_no_company(): void
    {
        $proposal = $this->makeCompanyProcess(1);
        $proposal->proposalDetails->update(['financing_type' => 'Nova Aquisição']);
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->first();

        $this->get(route('public.rgpd.show', ['token' => $consent->token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('company', null)->where('documentsPaused', false));
    }

    public function test_signing_freezes_the_company_and_the_proof_keeps_it_after_an_edit(): void
    {
        $proposal = $this->makeCompanyProcess(2);
        $consents = ProposalRgpdConsent::where('proposal_id', $proposal->id)->orderBy('id')->get();

        $this->sign($consents[0])->assertRedirect();
        $this->assertSame('Construções Ribeiro, Lda', $consents[0]->fresh()->company_name);
        $this->assertSame('509876543', $consents[0]->fresh()->company_nif);

        // The process's company is corrected afterwards: the signed proof must not move.
        $proposal->proposalDetails->update(['company_name' => 'Ribeiro & Filhos, SA']);

        $rows = collect($this->detailProps($proposal)['rgpdConsentsByHolder']);
        $first = $rows->firstWhere('account_holder_id', $consents[0]->account_holder_id);
        $this->assertSame('Sócio-gerente 1', $first['holder_label']);
        $this->assertSame('Construções Ribeiro, Lda', $first['proof']['company']['name'],
            'the proof that goes to the banks shows the company as it was signed');
        $this->assertSame('Sócio-gerente 2', $rows->firstWhere('account_holder_id', $consents[1]->account_holder_id)['holder_label']);
    }

    public function test_the_stage_list_shows_the_company(): void
    {
        $proposal = $this->makeCompanyProcess(2);

        $names = function (array $query) {
            $response = $this->actingAs($this->creditManager)->get(route('process.stage', ['stage' => 'RGPD enviado'] + $query));
            $response->assertOk();

            return collect($response->viewData('page')['props']['proposals'] ?? [])->pluck('clientName', 'id')->all();
        };

        // The board's search box filters on this name, so it finds the company too.
        $this->assertSame('Construções Ribeiro, Lda', $names([])[$proposal->id] ?? null,
            'the card names the company, not the first managing partner');
    }

    public function test_the_process_mailbox_numbers_the_managing_partners(): void
    {
        $proposal = $this->makeCompanyProcess(3);

        $labels = array_column(\App\Http\Controllers\ProcessEmailController::composerContext($this->creditManager, $proposal)['holders'], 'label');

        $this->assertSame(['Sócio-gerente 1 — Sócio 1', 'Sócio-gerente 2 — Sócio 2', 'Sócio-gerente 3 — Sócio 3'], $labels);
    }

    public function test_the_proof_lists_no_documents_while_the_type_is_paused(): void
    {
        $proposal = $this->makeCompanyProcess(1);
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->first();
        $this->sign($consent)->assertRedirect();

        $row = collect($this->detailProps($proposal)['rgpdConsentsByHolder'])->first();
        $this->assertSame([], $row['proof']['documents'],
            'the proof sent to banks must not list another type\'s documents (CC, IRS, recibos…)');
        $this->assertTrue($row['proof']['documents_paused'], 'section 5 says the list is still to come');
    }

    public function test_the_rgpd_is_complete_only_when_every_partner_signed_and_no_document_request_goes_out(): void
    {
        $proposal = $this->makeCompanyProcess(3);
        $consents = ProposalRgpdConsent::where('proposal_id', $proposal->id)->orderBy('id')->get();

        $this->sign($consents[0], '111111111');
        $this->sign($consents[1], '222222222');
        $this->assertNotSame([], $proposal->fresh()->pendingRgpdHolderNames(), 'two of three signatures is not complete');

        $this->sign($consents[2], '333333333');
        $fresh = $proposal->fresh();
        $this->assertSame([], $fresh->pendingRgpdHolderNames());
        $this->assertNull($fresh->docs_request_token, 'no documents request while the type has no list');
        $this->assertNull($fresh->docs_request_sent_at);
        $this->assertSame('RGPD enviado', $fresh->stage, 'the process waits for the credit team, not for documents');
    }

    // ——— Documents paused ———

    public function test_once_the_company_list_is_published_the_last_signature_sends_the_documents_request(): void
    {
        (new \App\Models\FundingRequiredDocument())->forceFill([
            'financing_type' => self::TYPE, 'title' => 'Certidão Permanente', 'order' => 1,
            'is_required' => true, 'is_per_holder' => false,
        ])->save();
        \App\Support\FundingDocumentsMode::setMode(self::TYPE, 'own');

        $proposal = $this->makeCompanyProcess(3);
        $consents = ProposalRgpdConsent::where('proposal_id', $proposal->id)->orderBy('id')->get();
        $this->sign($consents[0], '111111111');
        $this->sign($consents[1], '222222222');
        $this->assertNull($proposal->fresh()->docs_request_token, 'not before the last partner signs');

        $this->sign($consents[2], '333333333');
        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->docs_request_token, 'the request went out, like any other type');
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertSame(['Certidão Permanente'], array_column(ConsentDocumentScope::forProposal($fresh), 'title'));
        // The waiting count on Documentos Exigidos is no longer about this process.
        $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertStatus(422);
    }

    public function test_the_published_company_list_reaches_every_managing_partner_on_the_client_page(): void
    {
        foreach ([['Cartão de Cidadão', true, 1], ['Declaração de IRS', true, 2], ['Certidão Permanente', false, 3]] as [$title, $perHolder, $order]) {
            (new \App\Models\FundingRequiredDocument())->forceFill([
                'financing_type' => self::TYPE, 'title' => $title, 'order' => $order, 'is_required' => true, 'is_per_holder' => $perHolder,
            ])->save();
        }
        \App\Support\FundingDocumentsMode::setMode(self::TYPE, 'own');
        $proposal = $this->makeCompanyProcess(3);
        foreach (ProposalRgpdConsent::where('proposal_id', $proposal->id)->orderBy('id')->get() as $i => $consent) {
            $this->sign($consent, '11111111' . $i);
        }
        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->docs_request_token);

        // The request went to managing partner 1 only, and names all three.
        $requests = \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)->where('email_type_key', 'funding_documents_request')->get();
        $this->assertSame(['socio1@ribeiro.pt'], $requests->pluck('recipient_email')->all());

        // The client page has one slot per partner on per-holder documents, one on company ones.
        $page = $this->get(route('public.docs.show', ['token' => $fresh->docs_request_token]))->assertOk()->viewData('page')['props'];
        $this->assertSame(3, $page['holderCount']);
        $this->assertSame(['one' => 'sócio-gerente', 'many' => 'sócios-gerentes'], $page['holderNouns']);
        $byTitle = collect($page['requiredDocuments'])->keyBy('title');
        $this->assertSame(['Sócio-gerente 1', 'Sócio-gerente 2', 'Sócio-gerente 3'], array_column($byTitle['Declaração de IRS']['slots'], 'holder_label'));
        $this->assertSame(['Sócio 1', 'Sócio 2', 'Sócio 3'], array_column($byTitle['Declaração de IRS']['slots'], 'holder_name'));
        $this->assertCount(1, $byTitle['Certidão Permanente']['slots']);
        $this->assertNull($byTitle['Certidão Permanente']['slots'][0]['holder_id']);
    }

    public function test_a_process_that_signed_while_paused_gets_its_first_request_from_the_stage_card(): void
    {
        $proposal = $this->makeCompanyProcess(2);
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['signed_at' => now()]);
        $this->assertNull($proposal->fresh()->docs_request_token);

        // Published after the signatures.
        (new \App\Models\FundingRequiredDocument())->forceFill([
            'financing_type' => self::TYPE, 'title' => 'Certidão Permanente', 'order' => 1, 'is_required' => true, 'is_per_holder' => false,
        ])->save();
        \App\Support\FundingDocumentsMode::setMode(self::TYPE, 'own');

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]))
            ->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->docs_request_token);
        $this->assertSame('Documentos requisitados', $fresh->stage);
        $this->assertSame(['socio1@ribeiro.pt'], \App\Models\ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'funding_documents_request')->pluck('recipient_email')->all());
    }

    public function test_the_documents_emails_write_the_type_by_its_label(): void
    {
        $data = ['financing_type' => self::TYPE, 'upload_url' => 'https://example.test/docs', 'documents' => [], 'client_name' => 'Ana'];
        $this->assertStringContainsString('Crédito Empresarial (Hipotecário)', view('emails.notifications.funding-documents-request', ['data' => $data])->render());
        $this->assertStringContainsString('Crédito ao Consumo (Empresarial)', view('emails.notifications.funding-documents-approved', ['data' => ['financing_type' => 'Crédito ao Consumo', 'client_name' => 'Ana']])->render());
        $this->assertStringContainsString('Transferência BBVA', view('emails.notifications.funding-documents-approved', ['data' => ['financing_type' => 'Transferência BBVA', 'client_name' => 'Ana']])->render(), 'legacy free-text types read as stored');

        $subject = (new \ReflectionMethod(\App\Notifications\FundingDocumentsRequestNotification::class, 'getSubject'));
        $subject->setAccessible(true);
        $notification = (new \ReflectionClass(\App\Notifications\FundingDocumentsRequestNotification::class))->newInstanceWithoutConstructor();
        (function () { $this->data = ['financing_type' => 'Crédito Empresarial']; })->call($notification);
        $this->assertSame('Documentos necessários — Crédito Empresarial (Hipotecário)', $subject->invoke($notification));
    }

    public function test_the_documents_request_email_names_every_person(): void
    {
        $base = ['financing_type' => self::TYPE, 'upload_url' => 'https://example.test/docs', 'documents' => [['title' => 'Certidão Permanente', 'subtitle' => null]], 'client_name' => 'Ana'];

        $company = view('emails.notifications.funding-documents-request', ['data' => $base + [
            'holder_names' => ['Ana', 'Bruno', 'Carla'], 'holder_noun_plural' => 'sócios-gerentes', 'has_second_holder' => true, 'second_holder_name' => 'Bruno',
        ]])->render();
        $this->assertStringContainsString('3 sócios-gerentes', $company);
        $this->assertStringContainsString('<strong>Ana</strong>, <strong>Bruno</strong>, <strong>Carla</strong>', $company);
        $this->assertStringNotContainsString('2 titulares', $company);

        // A private process, with the payload the service always sent.
        $couple = view('emails.notifications.funding-documents-request', ['data' => $base + [
            'financing_type' => 'Nova Aquisição', 'has_second_holder' => true, 'second_holder_name' => 'Bruno',
        ]])->render();
        $this->assertStringContainsString('2 titulares', $couple);
        $this->assertStringContainsString('<strong>Ana</strong>, <strong>Bruno</strong>', $couple);

        $single = view('emails.notifications.funding-documents-request', ['data' => $base + ['financing_type' => 'Nova Aquisição']])->render();
        $this->assertStringNotContainsString('Vais precisar de carregar os documentos de cada um', $single);
    }

    public function test_the_consent_names_no_documents_and_property_documents_are_refused(): void
    {
        $proposal = $this->makeCompanyProcess(1);
        // Past the RGPD gate, so the refusal below is the type's and not the consent's.
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['signed_at' => now()]);

        $this->assertSame([], ConsentDocumentScope::forProposal($proposal),
            'no fallback to another type\'s list: the consent must not name documents nobody will ask for');
        $this->assertStringContainsString('em pausa', (string) PropertyDocumentRequestService::requestRefusal($proposal));
    }

    public function test_resending_the_documents_request_says_it_is_paused(): void
    {
        $proposal = $this->makeCompanyProcess(1);

        $this->actingAs($this->creditManager)
            ->post(route('process.docs-request.resend', ['proposalId' => $proposal->id]))
            ->assertSessionHasErrors(['docs_resend' => 'O pedido de documentos do «Crédito Empresarial (Hipotecário)» está em pausa (Administração → Documentos Exigidos): nada é pedido ao cliente até a lista ser publicada.']);
        $this->assertNull($proposal->fresh()->docs_request_token);
    }

    // ——— Editing on the process page ———

    public function test_the_company_is_edited_on_the_details_card_but_the_type_cannot_switch(): void
    {
        $proposal = $this->makeCompanyProcess(1);
        $url = route('process.update-funding-details', ['id' => $proposal->id]);

        $this->actingAs($this->creditManager)->patchJson($url, [
            'financing_type' => self::TYPE,
            'company_name'   => 'Ribeiro & Filhos, SA',
            'company_nif'    => '509876543',
            'company_email'  => 'Admin@Ribeiro.pt',
        ])->assertOk();
        $details = FundingProposal::where('proposal_id', $proposal->id)->first();
        $this->assertSame('Ribeiro & Filhos, SA', $details->company_name);
        $this->assertSame('admin@ribeiro.pt', $details->company_email);

        $this->actingAs($this->creditManager)->patchJson($url, ['financing_type' => 'Nova Aquisição'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'O «Crédito Empresarial (Hipotecário)» só pode ser escolhido ao criar o processo e não pode ser trocado por outro tipo.');
        $this->assertSame(self::TYPE, FundingProposal::where('proposal_id', $proposal->id)->value('financing_type'));

        $this->actingAs($this->creditManager)->patchJson($url, ['financing_type' => self::TYPE, 'company_name' => ''])
            ->assertStatus(422)
            ->assertJsonPath('message', 'O nome da empresa é obrigatório.');
        $this->assertSame('Ribeiro & Filhos, SA', FundingProposal::where('proposal_id', $proposal->id)->value('company_name'));
    }

    public function test_a_private_person_process_cannot_be_switched_into_the_company_type(): void
    {
        $proposal = $this->makeCompanyProcess(1);
        FundingProposal::where('proposal_id', $proposal->id)->update(['financing_type' => 'Nova Aquisição']);

        $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-funding-details', ['id' => $proposal->id]), ['financing_type' => self::TYPE])
            ->assertStatus(422);
        $this->assertSame('Nova Aquisição', FundingProposal::where('proposal_id', $proposal->id)->value('financing_type'));
    }

    public function test_the_process_page_sends_the_company_to_the_details_card(): void
    {
        $proposal = $this->makeCompanyProcess(2);

        $funding = $this->detailProps($proposal)['fundingProposal'];
        $this->assertSame('Construções Ribeiro, Lda', $funding['company_name']);
        $this->assertSame('509876543', $funding['company_nif']);
        $this->assertCount(2, $funding['accountHolders']);
    }

    public function test_the_same_person_cannot_be_two_managing_partners(): void
    {
        $this->createAs($this->creditManager, ['partners' => [
            ['name' => 'Ana outra vez', 'birth_date' => '1975-03-02', 'email' => 'ANA@ribeiro.pt', 'phone' => '912000004'],
        ]])->assertSessionHasErrors(['partners.0.email']);

        $this->createAs($this->creditManager, ['partners' => [
            ['name' => 'Bruno', 'birth_date' => '1978-06-10', 'email' => 'bruno@ribeiro.pt', 'phone' => '912000002'],
            ['name' => 'Bruno bis', 'birth_date' => '1978-06-10', 'email' => 'bruno@ribeiro.pt', 'phone' => '912000005'],
        ]])->assertSessionHasErrors(['partners.1.email']);

        $this->assertSame(0, FundingProposal::where('financing_type', self::TYPE)->count());
    }

    public function test_a_role_outside_credit_management_saves_the_card_without_touching_the_company(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $proposal = $this->makeCompanyProcess(1);
        $proposal->update(['creator_id' => $consultant->id, 'assigned_id' => $consultant->id]);

        // What a masked payload looks like: it must neither fail nor overwrite.
        $this->actingAs($consultant)->patchJson(route('process.update-funding-details', ['id' => $proposal->id]), [
            'financing_type' => self::TYPE,
            'notes'          => 'Nota do consultor',
            'company_nif'    => 'N/A',
            'company_email'  => 'anonymized@example.com',
        ])->assertOk();

        $details = FundingProposal::where('proposal_id', $proposal->id)->first();
        $this->assertSame('Nota do consultor', $details->notes);
        $this->assertSame('509876543', $details->company_nif);
        $this->assertSame('geral@ribeiro.pt', $details->company_email);
    }

    public function test_a_withdrawal_purges_the_company_with_the_partners(): void
    {
        if (! ProposalStatus::where('slug', 'funding-rgpd-rejected')->exists()) {
            (new ProposalStatus())->forceFill([
                'slug' => 'funding-rgpd-rejected', 'name' => 'RGPD recusado', 'business_sector_id' => 2,
            ])->save();
        }
        $proposal = $this->makeCompanyProcess(1);
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->first();
        $this->sign($consent, '245678913');

        RgpdConsentWithdrawalService::withdraw($consent->fresh(), '245678913', Request::create('/', 'POST'));

        $details = FundingProposal::where('proposal_id', $proposal->id)->first();
        $this->assertNotSame('Construções Ribeiro, Lda', $details->company_name);
        $this->assertNull($details->company_nif);
        $this->assertNull($details->company_email);
        $row = $consent->fresh();
        $this->assertNotSame('Construções Ribeiro, Lda', $row->company_name);
        $this->assertNull($row->company_nif);
        $this->assertNull($row->company_email);
    }

    // ——— Review of 13/10: labels, staff notification, a partner refusing ———

    public function test_document_and_note_labels_number_the_managing_partners(): void
    {
        $proposal = $this->makeCompanyProcess(3);
        $proposal->loadProposalDetails();

        $labels = array_values(\App\Http\Controllers\ProcessManagementController::documentHolderLabels($proposal));
        $this->assertSame(['Sócio-gerente 1', 'Sócio-gerente 2', 'Sócio-gerente 3'], $labels);

        $proposal->proposalDetails->update(['financing_type' => 'Nova Aquisição']);
        $proposal->loadProposalDetails();
        $this->assertSame(['1º Titular', '2º Titular', '2º Titular'], array_values(\App\Http\Controllers\ProcessManagementController::documentHolderLabels($proposal)));
    }

    public function test_the_staff_notification_says_the_partners_signed_and_nothing_was_requested(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $proposal = $this->makeCompanyProcess(1);
        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->first();

        $this->sign($consent)->assertRedirect();

        $html = view('emails.notifications.funding-rgpd-signed', ['data' => [
            'proposal_id' => $proposal->id, 'company_name' => 'Construções Ribeiro, Lda', 'documents_paused' => true,
            'financing_type' => 'Crédito Empresarial (Hipotecário)',
        ]])->render();
        $this->assertStringContainsString('Todos os sócios-gerentes', $html);
        $this->assertStringContainsString('Construções Ribeiro, Lda', $html);
        $this->assertStringContainsString('nenhum pedido foi enviado', $html);
        $this->assertStringNotContainsString('avançou automaticamente para', $html);

        $subject = new \ReflectionMethod(\App\Notifications\FundingRgpdSignedNotification::class, 'getSubject');
        $notification = new \App\Notifications\FundingRgpdSignedNotification(['proposal_number' => '5019', 'company_name' => 'Construções Ribeiro, Lda']);
        $this->assertSame('RGPD assinado por todos os sócios-gerentes — Proposta 5019', $subject->invoke($notification));
    }

    public function test_one_managing_partner_refusing_closes_the_process(): void
    {
        $proposal = $this->makeCompanyProcess(3);
        if (! ProposalStatus::where('slug', 'funding-rgpd-rejected')->exists()) {
            (new ProposalStatus())->forceFill([
                'slug' => 'funding-rgpd-rejected', 'name' => 'RGPD recusado', 'business_sector_id' => 2,
            ])->save();
        }
        $second = ProposalRgpdConsent::where('proposal_id', $proposal->id)->orderBy('id')->skip(1)->first();

        $this->post(route('public.rgpd.reject', ['token' => $second->token]))->assertRedirect();

        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    // ——— Moving on without documents (13/10) ———

    public function test_with_every_partner_signed_the_credit_manager_moves_straight_to_simulacao_banco(): void
    {
        $proposal = $this->makeCompanyProcess(2);
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['signed_at' => now()]);

        $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertOk();
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_the_jump_waits_for_every_partner_to_sign(): void
    {
        $proposal = $this->makeCompanyProcess(2);
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->orderBy('id')->limit(1)->update(['signed_at' => now()]);

        $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertStatus(422);
        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);
    }

    public function test_the_documents_stages_stay_locked_for_the_company_type(): void
    {
        $proposal = $this->makeCompanyProcess(1);
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['signed_at' => now()]);

        foreach (['Documentos requisitados', 'Documentos Aprovados'] as $stage) {
            $this->actingAs($this->creditManager)
                ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => $stage])
                ->assertStatus(422);
        }
        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);
    }

    public function test_other_types_still_cannot_skip_the_documents_to_simulacao_banco(): void
    {
        $proposal = $this->makeCompanyProcess(1);
        FundingProposal::where('proposal_id', $proposal->id)->update(['financing_type' => 'Nova Aquisição']);
        ProposalRgpdConsent::where('proposal_id', $proposal->id)->update(['signed_at' => now()]);

        $this->actingAs($this->creditManager)
            ->patchJson(route('process.update-stage', ['id' => $proposal->id]), ['stage' => 'Simulação banco'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['stage' => 'A «Simulação banco» só chega depois de a documentação do cliente ser aprovada.']);
        $this->assertSame('RGPD enviado', $proposal->fresh()->stage);
    }

    public function test_the_rgpd_emails_name_managing_partners_on_a_company_process(): void
    {
        $confirmed = view('emails.notifications.rgpd-consent-confirmed', ['data' => [
            'client_name' => 'Ana Ribeiro', 'remaining_signatures' => 2, 'company' => ['name' => 'Construções Ribeiro, Lda', 'nif' => '509876543', 'email' => 'geral@ribeiro.pt'],
        ]])->render();
        $this->assertStringContainsString('restantes sócios-gerentes', $confirmed);
        $this->assertStringNotContainsString('restantes titulares', $confirmed);

        $refused = view('emails.notifications.rgpd-consent-expired', ['data' => [
            'client_name' => 'Diogo Ribeiro', 'reason' => 'late_addition_explicit', 'holder_noun' => 'sócio-gerente',
        ]])->render();
        $this->assertStringContainsString('sócio-gerente acrescentado a meio do processo', $refused);
        $this->assertStringNotContainsString('titular acrescentado', $refused);

        $private = view('emails.notifications.rgpd-consent-confirmed', ['data' => ['client_name' => 'João', 'remaining_signatures' => 1]])->render();
        $this->assertStringContainsString('restantes titulares', $private);
    }

    public function test_the_staff_email_type_has_a_neutral_name(): void
    {
        $this->assertSame(
            'RGPD Assinado por Todos (Notificação ao Staff)',
            \App\Models\EmailNotificationType::where('key', 'funding_rgpd_signed')->value('name')
        );
    }
}
