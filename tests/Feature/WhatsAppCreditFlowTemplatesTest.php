<?php

namespace Tests\Feature;

use App\Console\Commands\SendCreditProcessReminders;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\FundingDocumentRequestService;
use App\Services\WhatsAppService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The six remaining client-facing credit messages, from their REAL trigger
 * points to the wire (LF-152).
 *
 * WhatsAppFlowPayloadTest covers the two Phase-1 flows and explains why this
 * shape of test exists at all: template variables are POSITIONAL and Meta
 * substitutes them blind, so an order mistake is invisible in review and
 * produces a message that greets the client by his financing type. Every type
 * added to the channel needs its order pinned here.
 *
 * The approved template bodies these must match are documented for L&F in
 * notas-versao/…-guia-app-whatsapp.html, Passo 13.
 */
class WhatsAppCreditFlowTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.FLOW']]], 200)]);

        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.language'        => 'pt_PT',
        ]);

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        // The admin routes every client-facing credit type through WhatsApp.
        foreach (array_keys(config('services.whatsapp.templates')) as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::updateOrCreate(
                    ['email_notification_type_id' => $type->id],
                    ['is_enabled' => true, 'channel' => 'both', 'recipient_type' => 'roles']
                );
            }
        }

        $this->consultant = tap(User::factory()->create(['name' => 'Rui Consultor']))
            ->assignRole('CreditManager');
    }

    /**
     * Every type wired at a trigger point must have a template mapped, or the
     * send is refused with nothing but a log line. This is the cheap guard that
     * catches a trigger shipped without its config entry.
     */
    public function test_every_client_facing_credit_type_has_a_template_mapped(): void
    {
        foreach ([
            'rgpd_consent_request', 'rgpd_consent_reminder',
            'funding_documents_request', 'funding_documents_reminder',
            'funding_documents_rejected', 'funding_documents_approved',
            'funding_approved_client', 'funding_deeded_client',
        ] as $key) {
            $this->assertNotNull(
                \App\Services\WhatsAppService::templateName($key),
                "'{$key}' tem ponto de disparo mas nenhum template mapeado em config/services.php"
            );
        }
    }

    public function test_the_documents_reminder_sends_name_type_and_upload_url_in_that_order(): void
    {
        [$proposal, $holder] = $this->makeProcess();
        $proposal->forceFill(['docs_request_token' => 'TOK-DOCS'])->save();
        $proposal->loadProposalDetails();

        SendCreditProcessReminders::sendDocumentsReminderWhatsApp(
            $proposal->fresh(),
            $holder,
            $proposal->proposalDetails
        );

        Http::assertSentCount(1);
        $this->assertSame([
            'Ana Ferreira',
            'Crédito Habitação (N° GC ' . $proposal->fresh()->number . ')',
            route('public.docs.show', ['token' => 'TOK-DOCS']),
        ], $this->paramsOfCall(0));
    }

    public function test_the_documents_devolution_sends_name_type_and_upload_url_in_that_order(): void
    {
        [$proposal, $holder] = $this->makeProcess();
        $proposal->forceFill([
            'docs_request_token'      => 'TOK-DOCS',
            'docs_submitted_at'       => now()->subDay(),
            'docs_last_rejection_at'  => now(),
        ])->save();

        FundingDocumentRequestService::notifyRejection($proposal->fresh(), "• Recibos: ilegíveis\n• IRS: falta a nota");

        Http::assertSentCount(1);
        $this->assertSame([
            'Ana Ferreira',
            'Crédito Habitação (N° GC ' . $proposal->fresh()->number . ')',
            route('public.docs.show', ['token' => 'TOK-DOCS']),
        ], $this->paramsOfCall(0));
    }

    /**
     * The rejection note is multi-line and Meta rejects a parameter containing
     * newlines — the whole send would come back 400. It must stay out of the
     * message; the link is what carries it.
     */
    public function test_the_devolution_never_puts_the_multiline_note_in_a_variable(): void
    {
        [$proposal, $holder] = $this->makeProcess();
        $proposal->forceFill([
            'docs_request_token'     => 'TOK-DOCS',
            'docs_submitted_at'      => now()->subDay(),
            'docs_last_rejection_at' => now(),
        ])->save();

        FundingDocumentRequestService::notifyRejection($proposal->fresh(), "• Recibos: ilegíveis\n• IRS: falta a nota");

        foreach ($this->paramsOfCall(0) as $i => $param) {
            $this->assertStringNotContainsString("\n", (string) $param, "o parâmetro {{" . ($i + 1) . "}} leva uma quebra de linha");
        }
    }

    public function test_the_documents_approval_sends_name_and_type_and_no_link(): void
    {
        [$proposal, $holder] = $this->makeProcess();
        $proposal->forceFill(['docs_submitted_at' => now()->subDay()])->save();

        FundingDocumentRequestService::approve($proposal->fresh(), $this->consultant);

        Http::assertSentCount(1);
        $this->assertSame(
            ['Ana Ferreira', 'Crédito Habitação (N° GC ' . $proposal->fresh()->number . ')'],
            $this->paramsOfCall(0)
        );
    }

    public function test_the_credit_approval_sends_name_and_process_number(): void
    {
        [$proposal] = $this->makeProcess();
        $proposal->forceFill(['number' => '5002', 'stage' => 'Banco Selecionado'])->save();

        $this->actingAs($this->consultant)->patch(
            route('process.update-stage', $proposal->id),
            ['stage' => 'Crédito Aprovado']
        );

        Http::assertSentCount(1);
        $this->assertSame(['Ana Ferreira', 'N° GC 5002'], $this->paramsOfCall(0));
    }

    public function test_the_deed_sends_name_and_process_number(): void
    {
        [$proposal] = $this->makeProcess();
        $proposal->forceFill(['number' => '5002', 'stage' => 'Escrituras Agendada'])->save();

        $this->actingAs($this->consultant)->patch(
            route('process.update-stage', $proposal->id),
            ['stage' => 'Escriturado']
        );

        Http::assertSentCount(1);
        $this->assertSame(['Ana Ferreira', 'N° GC 5002'], $this->paramsOfCall(0));
    }

    /**
     * An empty variable makes WhatsAppService refuse the whole send, and only
     * log it — so what matters is not which value {{2}} carries but that it is
     * never blank. Proposal::saving() numbers every credit process, which is
     * what makes that true; this pins the guarantee rather than the mechanism,
     * so it keeps holding if the numbering ever moves.
     */
    public function test_the_process_number_variable_is_never_blank(): void
    {
        [$proposal] = $this->makeProcess();
        $proposal->forceFill(['number' => null, 'stage' => 'Banco Selecionado'])->save();

        $this->actingAs($this->consultant)->patch(
            route('process.update-stage', $proposal->id),
            ['stage' => 'Crédito Aprovado']
        );

        Http::assertSentCount(1);
        $this->assertNotSame('', trim((string) $this->paramsOfCall(0)[1]));
    }

    /** Re-saving a stage the process is already in must not message the client again. */
    public function test_re_saving_the_same_stage_does_not_message_the_client_twice(): void
    {
        [$proposal] = $this->makeProcess();
        $proposal->forceFill(['number' => '5002', 'stage' => 'Crédito Aprovado'])->save();

        $this->actingAs($this->consultant)->patch(
            route('process.update-stage', $proposal->id),
            ['stage' => 'Crédito Aprovado']
        );

        Http::assertSentCount(0);
    }

    /** The opt-in gate applies to every one of these, not just the Phase-1 two. */
    public function test_a_holder_without_the_opt_in_is_never_messaged(): void
    {
        [$proposal] = $this->makeProcess(optIn: false);
        $proposal->forceFill(['number' => '5002', 'stage' => 'Banco Selecionado'])->save();

        $this->actingAs($this->consultant)->patch(
            route('process.update-stage', $proposal->id),
            ['stage' => 'Crédito Aprovado']
        );

        Http::assertSentCount(0);
    }

    // -----------------------------------------------------------------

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

    /** @return array{0: Proposal, 1: AccountHolder} */
    private function makeProcess(bool $optIn = true): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->consultant->id,
            'stage'              => 'Documentos em validação',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Habitação',
            'requested_capital' => 180000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Ana Ferreira',
            'email'               => 'ana@teste.pt',
            'phone_number'        => '912345678',
            'whatsapp_opt_in'     => $optIn,
            'first_holder'        => true,
        ])->save();

        // A signed consent for every holder: ensureRgpdConsentAllowsStage()
        // refuses any stage past the RGPD phase while one is missing, and a
        // process at "Crédito Aprovado" has necessarily been through it.
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name'       => 'Ana Ferreira',
            'client_email'      => 'ana@teste.pt',
            'token'             => bin2hex(random_bytes(16)),
            'sent_at'           => now()->subDays(3),
            'signed_at'         => now()->subDays(2),
        ])->save();

        return [$proposal->fresh(), $holder->fresh()];
    }

    // ---- One client, two credits of the same type -------------------------

    /**
     * Two processes of the SAME financing type must not produce two identical
     * messages.
     *
     * "o seu processo de Crédito Habitação" says nothing when the client has
     * two of them: he cannot tell which one is being asked about, and the
     * gestor reading his reply cannot either — a phone number is not a process
     * identifier. The process reference is what separates them, and it rides in
     * the SAME template variable, so the approved Meta text is untouched and no
     * new review is needed.
     */
    public function test_two_credits_of_the_same_type_are_told_apart_by_the_message(): void
    {
        [$first]  = $this->makeProcess();
        [$second] = $this->makeProcess();
        foreach ([$first, $second] as $p) {
            $p->forceFill(['docs_request_token' => 'TOK-' . $p->id])->save();
            $p->loadProposalDetails();
        }

        SendCreditProcessReminders::sendDocumentsReminderWhatsApp($first->fresh(), $first->proposalDetails->accountHolders->first(), $first->proposalDetails);
        SendCreditProcessReminders::sendDocumentsReminderWhatsApp($second->fresh(), $second->proposalDetails->accountHolders->first(), $second->proposalDetails);

        $firstSlot  = $this->paramsOfCall(0)[1];
        $secondSlot = $this->paramsOfCall(1)[1];

        $this->assertNotSame($firstSlot, $secondSlot, 'duas mensagens iguais para dois processos diferentes');
        $this->assertStringContainsString((string) $first->fresh()->number, $firstSlot);
        $this->assertStringContainsString((string) $second->fresh()->number, $secondSlot);
    }

    /**
     * The stored body is the ledger's record of what the client was sent, and a
     * send has TWO places to name the process: the template variables that Meta
     * renders, and the snapshot we write beside them. Updating one and not the
     * other passes every existing test — the variables were asserted, the
     * snapshot was not — and leaves the panel showing the gestor a sentence the
     * client never received. That is worse than showing nothing: it is read as
     * evidence.
     *
     * So: every variable that goes to Meta has to appear in the snapshot.
     */
    public function test_the_stored_body_says_what_was_actually_sent(): void
    {
        [$proposal, $holder] = $this->makeProcess();
        $proposal->forceFill(['docs_request_token' => 'TOK-DOCS'])->save();
        $proposal->loadProposalDetails();

        FundingDocumentRequestService::dispatch($proposal->fresh());

        $params = $this->paramsOfCall(0);
        $body   = \App\Models\WhatsAppMessage::latest('id')->first()?->body;

        $this->assertNotNull($body, 'o envio não deixou registo');
        foreach ($params as $param) {
            $this->assertStringContainsString(
                $param,
                $body,
                'a snapshot não diz o que foi enviado a Meta'
            );
        }
    }

    /**
     * A process with no number falls back to the bare type rather than an empty
     * parenthesis. firstEmptyParam refuses a send with ANY blank slot, so a
     * cosmetic gap would cost the client the whole message.
     *
     * Asserted on the helper, not through a saved model: Proposal::saving()
     * numbers every credit process, so a numberless one cannot be persisted.
     * The fallback still earns its keep — legacy rows and other sectors reach
     * processLabel() without a number, and a null proposal reaches it too.
     */
    public function test_a_process_without_a_number_keeps_the_bare_type(): void
    {
        $this->assertSame('Crédito Habitação', WhatsAppService::processLabel('Crédito Habitação', null));

        $bare = new Proposal();
        $this->assertSame('Crédito Habitação', WhatsAppService::processLabel('Crédito Habitação', $bare));
    }

    /**
     * LF-100483: the WhatsApp follows the client email's rule — re-entering a
     * stage whose client email already went to the holder sends neither; the
     * explicit «enviar de novo» sends both.
     */
    public function test_reentering_a_stage_already_notified_skips_the_whatsapp_too(): void
    {
        [$proposal] = $this->makeProcess();
        $proposal->forceFill(['number' => '5002', 'stage' => 'Banco Selecionado'])->save();
        \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'funding_approved_client',
            'recipient_email' => 'ana@teste.pt', 'subject' => 'x',
            'context' => ['new_stage' => 'Crédito Aprovado'], 'sent_at' => now()->subDay(),
        ]);

        $this->actingAs($this->consultant)->patch(
            route('process.update-stage', $proposal->id),
            ['stage' => 'Crédito Aprovado']
        );

        $this->assertSame('Crédito Aprovado', $proposal->fresh()->stage);
        Http::assertSentCount(0);
    }

    public function test_the_explicit_resend_also_resends_the_whatsapp(): void
    {
        [$proposal] = $this->makeProcess();
        $proposal->forceFill(['number' => '5002', 'stage' => 'Banco Selecionado'])->save();
        \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'funding_approved_client',
            'recipient_email' => 'ana@teste.pt', 'subject' => 'x',
            'context' => ['new_stage' => 'Crédito Aprovado'], 'sent_at' => now()->subDay(),
        ]);

        $this->actingAs($this->consultant)->patch(
            route('process.update-stage', $proposal->id),
            ['stage' => 'Crédito Aprovado', 'resend_client_email' => true]
        );

        Http::assertSentCount(1);
        $this->assertSame(['Ana Ferreira', 'N° GC 5002'], $this->paramsOfCall(0));
    }
}
