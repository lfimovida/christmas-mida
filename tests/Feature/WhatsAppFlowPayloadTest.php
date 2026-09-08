<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\FundingDocumentRequestService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The two Phase-1 flows, end to end, as far as the wire (LF-152).
 *
 * WhatsAppOutboundContractTest pins the envelope with hand-written parameters.
 * This file pins what the REAL call sites actually put in it — because the
 * template variables are positional ({{1}}, {{2}}, {{3}}) and Meta substitutes
 * them blind. Get the order wrong and the approved template greets the client
 * by the consultant's name and offers him a URL where his name should be; Meta
 * accepts it happily and the client gets nonsense. That mistake is invisible
 * in code review and impossible to catch without a live send — unless it is
 * pinned here.
 *
 * The templates these must match, as they have to be approved on the WABA:
 *   rgpd_consent_request      {{1}} nome do cliente
 *                             {{2}} nome do consultor
 *                             {{3}} link de assinatura
 *   funding_documents_request {{1}} nome do titular
 *                             {{2}} tipo de financiamento
 *                             {{3}} link de upload
 */
class WhatsAppFlowPayloadTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    /**
     * What the Meta fake answers. Reassignable mid-test: Http::fake() appends
     * stubs rather than replacing them, so a second fake() inside a test does
     * not reliably override the one from setUp.
     *
     * @var \Closure(\Illuminate\Http\Client\Request): mixed
     */
    private \Closure $metaResponder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->metaResponder = fn () => Http::response(['messages' => [['id' => 'wamid.FLOW']]], 200);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*' => fn ($request) => ($this->metaResponder)($request),
        ]);

        config([
            'services.whatsapp.enabled'         => true,
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.api_version'     => 'v23.0',
            'services.whatsapp.language'        => 'pt_PT',
            'services.whatsapp.templates'       => [
                'rgpd_consent_request'      => 'lf_rgpd_consentimento_pt',
                'funding_documents_request' => 'lf_documentos_pedido_pt',
            ],
        ]);

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        // The admin routes both client-facing types through WhatsApp too.
        foreach (['rgpd_consent_request', 'funding_documents_request'] as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();
            EmailNotificationSetting::updateOrCreate(
                ['email_notification_type_id' => $type->id],
                ['is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'roles']
            );
        }

        $this->consultant = User::factory()->create(['name' => 'Rui Consultor']);
        $this->consultant->assignRole('Consultant');
    }

    /**
     * @param  array<int, array{name: string, phone: string, optIn: bool}>  $holders
     */
    private function makeProcess(array $holders): Proposal
    {
        $status = $this->fundingEntryStatus();

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->consultant->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Habitação',
            'requested_capital' => 180000,
        ]);

        foreach ($holders as $i => $holder) {
            (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $holder['name'],
                'email'               => 'titular' . $i . '@teste.pt',
                'phone_number'        => $holder['phone'],
                'whatsapp_opt_in'     => $holder['optIn'],
                'first_holder'        => $i === 0,
            ])->save();
        }

        return $proposal->fresh();
    }

    /**
     * The entry status every funding proposal needs. Extracted because the
     * public-form tests below go through FinanciamentoController, which aborts
     * outright when it is missing, without ever calling makeProcess().
     *
     * ProposalStatus is not mass-assignable — same forceFill dance the other
     * credit-process feature tests use.
     */
    private function fundingEntryStatus(): ProposalStatus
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

    /** Body parameters of the nth captured Meta call, in order. */
    private function paramsOfCall(int $index): array
    {
        $recorded = Http::recorded();
        $this->assertArrayHasKey($index, $recorded, "No Meta call #{$index} was made.");

        return array_column(
            $recorded[$index][0]->data()['template']['components'][0]['parameters'],
            'text'
        );
    }

    // -----------------------------------------------------------------
    // RGPD consent request
    // -----------------------------------------------------------------

    public function test_the_rgpd_request_sends_name_consultant_and_signing_url_in_that_order(): void
    {
        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
        ]);

        ProposalRgpdConsent::dispatchForProposal($proposal);

        Http::assertSentCount(1);

        $consent = ProposalRgpdConsent::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame([
            'Ana Ferreira',
            'Rui Consultor',
            route('public.rgpd.show', ['token' => $consent->token]),
        ], $this->paramsOfCall(0));

        $request = Http::recorded()[0][0];
        $this->assertSame('lf_rgpd_consentimento_pt', $request->data()['template']['name']);
        $this->assertSame('+351912345678', $request->data()['to']);
    }

    /**
     * A process born on the public financing form has creator_id = null by
     * design. Slot {{2}} used to be filled from the creator alone, and
     * WhatsAppService refuses outright to send a template with an empty slot —
     * so EVERY public submission had its RGPD WhatsApp silently refused, which
     * is exactly the message the opt-in on that form exists to deliver.
     *
     * Asserted rather than left to a log line nobody reads.
     */
    public function test_a_process_with_no_consultant_still_sends_the_rgpd_request(): void
    {
        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
        ]);
        $proposal->forceFill(['creator_id' => null, 'assigned_id' => null])->save();

        ProposalRgpdConsent::dispatchForProposal($proposal->fresh());

        Http::assertSentCount(1);
        $this->assertSame('a equipa de crédito', $this->paramsOfCall(0)[1]);
    }

    /**
     * {{2}} follows the RESPONSIBLE consultant, not the creator: on a reassigned
     * process the two disagree, and the email already names the responsible one.
     */
    public function test_the_rgpd_request_names_the_responsible_consultant_not_the_creator(): void
    {
        $assignee = User::factory()->create(['name' => 'Marta Responsavel']);
        $assignee->assignRole('Consultant');

        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
        ]);
        $proposal->forceFill(['assigned_id' => $assignee->id])->save();

        ProposalRgpdConsent::dispatchForProposal($proposal->fresh());

        Http::assertSentCount(1);
        $this->assertSame('Marta Responsavel', $this->paramsOfCall(0)[1]);
    }

    /**
     * Two holders, two consents, two DIFFERENT signing links. Sending the same
     * link twice would let either holder sign on the other's behalf.
     */
    public function test_each_holder_gets_his_own_signing_link(): void
    {
        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
            ['name' => 'Bruno Costa', 'phone' => '932345678', 'optIn' => true],
        ]);

        ProposalRgpdConsent::dispatchForProposal($proposal);

        Http::assertSentCount(2);

        $first = $this->paramsOfCall(0);
        $second = $this->paramsOfCall(1);

        $this->assertSame('Ana Ferreira', $first[0]);
        $this->assertSame('Bruno Costa', $second[0]);
        $this->assertNotSame($first[2], $second[2]);

        $this->assertSame(
            ['+351912345678', '+351932345678'],
            WhatsAppMessage::orderBy('id')->pluck('phone')->all()
        );
    }

    /**
     * The whole point of the checkbox on /financiamento, end to end: a member of
     * the public ticks it, and the RGPD request that follows his submission
     * leaves on WhatsApp as well as by email — no member of staff involved.
     */
    public function test_a_public_submission_that_opts_in_is_messaged_on_whatsapp(): void
    {
        $this->fundingEntryStatus();

        $this->post(route('financiamento.store'), [
            'requested_capital' => 150000,
            'financing_type'    => 'Nova Aquisição',
            'client_name'       => 'Diogo Ferreira',
            'client_email'      => 'diogo.ferreira@example.com',
            'client_phone'      => '912345680',
            'whatsapp_opt_in'   => true,
        ])->assertSessionHasNoErrors();

        Http::assertSentCount(1);

        $consent = ProposalRgpdConsent::latest('id')->firstOrFail();
        $this->assertSame([
            'Diogo Ferreira',
            // Sem consultor no formulário público — ver o teste do slot vazio.
            'a equipa de crédito',
            route('public.rgpd.show', ['token' => $consent->token]),
        ], $this->paramsOfCall(0));
        $this->assertSame('+351912345680', Http::recorded()[0][0]->data()['to']);
    }

    /** No opt-in on the public form means no WhatsApp, email only. */
    public function test_a_public_submission_without_the_opt_in_sends_nothing_on_whatsapp(): void
    {
        $this->fundingEntryStatus();

        $this->post(route('financiamento.store'), [
            'requested_capital' => 150000,
            'financing_type'    => 'Nova Aquisição',
            'client_name'       => 'Diogo Ferreira',
            'client_email'      => 'diogo.ferreira@example.com',
            'client_phone'      => '912345680',
        ])->assertSessionHasNoErrors();

        Http::assertSentCount(0);
    }

    /** The opt-in is per holder, not per process. */
    public function test_a_holder_who_did_not_opt_in_is_skipped_while_the_other_is_messaged(): void
    {
        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
            ['name' => 'Bruno Costa', 'phone' => '932345678', 'optIn' => false],
        ]);

        ProposalRgpdConsent::dispatchForProposal($proposal);

        Http::assertSentCount(1);
        $this->assertSame(['Ana Ferreira'], [$this->paramsOfCall(0)[0]]);
        $this->assertSame(1, WhatsAppMessage::count());
    }

    // -----------------------------------------------------------------
    // Documents request
    // -----------------------------------------------------------------

    public function test_the_docs_request_sends_name_financing_type_and_upload_url_in_that_order(): void
    {
        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
            ['name' => 'Bruno Costa', 'phone' => '932345678', 'optIn' => true],
        ]);

        FundingDocumentRequestService::dispatch($proposal);

        // The docs request goes to the FIRST holder only — the upload page is
        // one page for the whole process.
        Http::assertSentCount(1);

        $proposal->refresh();
        $this->assertSame([
            'Ana Ferreira',
            'Crédito Habitação',
            route('public.docs.show', ['token' => $proposal->docs_request_token]),
        ], $this->paramsOfCall(0));

        $this->assertSame('lf_documentos_pedido_pt', Http::recorded()[0][0]->data()['template']['name']);
    }

    /**
     * A process with no financing_type on file must still produce three
     * parameters — a missing one shifts every later variable up by a slot and
     * Meta rejects the call for an arity mismatch.
     */
    public function test_a_missing_financing_type_still_fills_the_second_slot(): void
    {
        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
        ]);
        $proposal->proposalDetails->update(['financing_type' => null]);

        FundingDocumentRequestService::dispatch($proposal->fresh());

        $params = $this->paramsOfCall(0);

        $this->assertCount(3, $params);
        $this->assertSame('financiamento', $params[1]);
    }

    // -----------------------------------------------------------------
    // The email path is untouched by any of this
    // -----------------------------------------------------------------

    /**
     * WhatsApp is layered ON TOP of email, never instead of it: a WhatsApp
     * failure must not roll back the stage transition or the docs token that
     * the email the client already received points at.
     */
    public function test_a_whatsapp_failure_does_not_disturb_the_docs_request_flow(): void
    {
        $this->metaResponder = fn () => Http::response(['error' => ['message' => 'nope']], 500);

        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
        ]);

        FundingDocumentRequestService::dispatch($proposal);

        $proposal->refresh();
        $this->assertSame('Documentos requisitados', $proposal->stage);
        $this->assertNotEmpty($proposal->docs_request_token);
        $this->assertSame('failed', WhatsAppMessage::firstOrFail()->status);
    }

    /**
     * And with the channel left on 'email' — the default for every type — the
     * flows behave exactly as they did before this branch existed.
     */
    public function test_with_the_default_email_channel_the_flows_send_no_whatsapp(): void
    {
        foreach (['rgpd_consent_request', 'funding_documents_request'] as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();
            $type->setting->update(['channel' => 'email']);
        }

        $proposal = $this->makeProcess([
            ['name' => 'Ana Ferreira', 'phone' => '912345678', 'optIn' => true],
        ]);

        ProposalRgpdConsent::dispatchForProposal($proposal);
        FundingDocumentRequestService::dispatch($proposal->fresh());

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }
}
