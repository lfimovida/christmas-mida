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
use App\Support\FinancingType;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The review fixes for PR #147 (LF-100045 phase 1).
 *
 * Each test here fails with its own fix reverted — that was checked one at a
 * time, not assumed. They are grouped in one class because they share an
 * expensive fixture (roles, sectors, a credit process with a holder) and
 * because what they have in common is the thing worth pinning: the WhatsApp
 * channel is a SECOND channel bolted onto flows that already existed, and every
 * one of these defects came from the bolt being attached in the wrong place.
 */
class WhatsAppReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = ['rgpd_consent_request', 'funding_documents_request'];

    /** @var array<int, array<string, mixed>> */
    private array $captured = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        $this->seed(RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Coordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => function ($request) {
            $this->captured[] = $request->data();

            return Http::response(['messages' => [['id' => 'wamid.' . count($this->captured)]]], 200);
        }]);

        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-token',
            'services.whatsapp.templates'       => [
                'rgpd_consent_request'      => 'rgpd_consent_request',
                'funding_documents_request' => 'funding_documents_request',
            ],
        ]);

        foreach (self::TYPES as $key) {
            $type = EmailNotificationType::create([
                'key' => $key, 'name' => $key, 'category' => 'financing', 'is_active' => true,
            ]);
            EmailNotificationSetting::create([
                'email_notification_type_id' => $type->id,
                'is_enabled'                 => true,
                'channel'                    => 'both',
                'recipient_type'             => 'roles',
            ]);
        }
    }

    private function makeStatus(string $slug, string $name): ProposalStatus
    {
        $s = ProposalStatus::where('slug', $slug)->first();
        if (! $s) {
            $s = new ProposalStatus();
            $s->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
        }

        return $s;
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: User} */
    private function makeProcess(?User $creator = null, string $financingType = 'Nova Aquisição'): array
    {
        $this->makeStatus('funding-rgpd-rejected', 'Recusado RGPD');
        $status = $this->makeStatus('funding-pending-validation', 'Pendente de Validação');

        $creator ??= tap(User::factory()->create(), fn ($u) => $u->assignRole('CreditManager'));

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'RGPD enviado',
            'priority'           => 'media',
            'number'             => '9001',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => $financingType,
            'requested_capital' => 100000,
        ]);

        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Joana Martins',
            'email'               => 'joana@teste.pt',
            'phone_number'        => '912345678',
            'nif'                 => '245678913',
            'whatsapp_opt_in'     => true,
            'first_holder'        => true,
        ]);
        $holder->save();

        return [$proposal->fresh(), $holder, $creator];
    }

    // -----------------------------------------------------------------
    // 1. The send follows the decision the email flow already made
    // -----------------------------------------------------------------

    /**
     * The whole point of the move. dispatchForHolder returns early for a consent
     * that is settled, so no second request is made of that person — and the
     * WhatsApp block used to live outside that decision, in dispatchForProposal's
     * loop, and ran anyway.
     */
    public function test_a_holder_who_already_refused_the_rgpd_is_not_asked_again_by_whatsapp(): void
    {
        [$proposal, $holder] = $this->makeProcess();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name'       => $holder->name,
            'client_email'      => $holder->email,
            'token'             => bin2hex(random_bytes(16)),
            'sent_at'           => now()->subDay(),
            'rejected_at'       => now()->subHour(),
        ])->save();

        ProposalRgpdConsent::dispatchForProposal($proposal);

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count(), 'quem recusou o RGPD não pode receber "assine aqui"');
    }

    public function test_a_holder_who_already_signed_is_not_asked_again_by_whatsapp(): void
    {
        [$proposal, $holder] = $this->makeProcess();

        (new ProposalRgpdConsent())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name'       => $holder->name,
            'client_email'      => $holder->email,
            'token'             => bin2hex(random_bytes(16)),
            'sent_at'           => now()->subDay(),
            'signed_at'         => now()->subHour(),
        ])->save();

        ProposalRgpdConsent::dispatchForProposal($proposal);

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    /**
     * The reverse half of the same move: the three paths that call
     * dispatchForHolder() directly — the manual "Enviar novo pedido", the resend
     * on stage change and SecondHolderService — sent email only, because the
     * WhatsApp block was in the OTHER method.
     */
    public function test_a_per_holder_resend_now_reaches_whatsapp_too(): void
    {
        [$proposal, $holder] = $this->makeProcess();

        ProposalRgpdConsent::dispatchForHolder($proposal, $holder, $proposal->creator_id);

        $this->assertSame(1, WhatsAppMessage::where('type_key', 'rgpd_consent_request')->count());
    }

    /** A pending consent is still asked for — the guard must not have shut everything off. */
    public function test_a_pending_holder_is_still_messaged(): void
    {
        [$proposal] = $this->makeProcess();

        ProposalRgpdConsent::dispatchForProposal($proposal);

        $this->assertSame(1, WhatsAppMessage::where('type_key', 'rgpd_consent_request')->count());
    }

    // -----------------------------------------------------------------
    // 2. What the client reads
    // -----------------------------------------------------------------

    public function test_the_documents_message_names_the_process_instead_of_disagreeing_with_it(): void
    {
        [$proposal] = $this->makeProcess(financingType: 'Nova Aquisição');
        $proposal->docs_request_token = bin2hex(random_bytes(16));
        $proposal->save();

        \App\Services\FundingDocumentRequestService::dispatch($proposal->fresh());

        $body = WhatsAppMessage::where('type_key', 'funding_documents_request')->value('body');
        $this->assertNotNull($body, 'a mensagem de documentos tem de sair');
        // A regra é nomear o PROCESSO, não o produto — a preposição que vem antes
        // é redacção e pode mudar (mudou: "faltam documentos no seu processo de X"
        // passou a "a análise do seu processo de X", porque o primeiro pedido não
        // é uma queixa). O que não pode mudar é o "processo de" antes do tipo.
        $this->assertStringContainsString('processo de Nova Aquisição', $body);
        $this->assertStringNotContainsString('do seu Nova Aquisição', $body);
        $this->assertStringNotContainsString('no seu Nova Aquisição', $body);
    }

    /**
     * The WhatsApp body must write a financing type the way the rest of the app
     * writes it, qualifier included. LF-1142 moved the "(Novo Banco)" from
     * «Crédito ao Consumo» to «Crédito Pessoal», which is the product actually
     * sold through that lender — so this asserts the corrected pairing, not the
     * bare value. Naming the wrong bank to a client is not a cosmetic defect.
     */
    public function test_a_qualified_financing_type_reaches_the_client_qualified(): void
    {
        [$proposal] = $this->makeProcess(financingType: 'Crédito Pessoal');
        $proposal->docs_request_token = bin2hex(random_bytes(16));
        $proposal->save();

        \App\Services\FundingDocumentRequestService::dispatch($proposal->fresh());

        $body = WhatsAppMessage::where('type_key', 'funding_documents_request')->value('body');
        $this->assertStringContainsString('Crédito Pessoal (Novo Banco)', $body);
        $this->assertStringNotContainsString('Crédito ao Consumo (Novo Banco)', $body);
    }

    /**
     * Legacy free text has to survive untouched: real processes hold values like
     * "Transferência BBVA" and a lookup that blanked them would be worse than
     * the defect being fixed.
     */
    public function test_a_legacy_free_text_type_is_written_exactly_as_stored(): void
    {
        $this->assertSame('Transferência BBVA', FinancingType::label('Transferência BBVA'));
        $this->assertSame('financiamento', FinancingType::labelOrGeneric(null));
    }

    /**
     * The PHP label map and the JS one are two copies of the same list, which is
     * exactly how the four copies before them drifted. This fails the moment
     * they disagree.
     */
    public function test_the_php_and_js_financing_type_lists_agree(): void
    {
        $js = file_get_contents(resource_path('js/lib/financingTypes.js'));

        foreach (FinancingType::LABELS as $value => $label) {
            $this->assertStringContainsString("value: \"{$value}\"", $js, "o tipo {$value} não está no módulo JS");
            $this->assertStringContainsString("label: \"{$label}\"", $js, "a etiqueta de {$value} diverge do módulo JS");
        }

        preg_match_all('/\{ value: "/', $js, $m);
        $this->assertCount(count(FinancingType::LABELS), $m[0], 'o JS tem tipos que o PHP não tem');
    }

    // -----------------------------------------------------------------
    // 3. An empty variable never reaches Meta
    // -----------------------------------------------------------------

    /**
     * The guard itself, exercised directly.
     *
     * Deliberately NOT through dispatchForHolder: with the send-site fix
     * reverted no WhatsApp leaves that path at all, so a test written that way
     * passes for the wrong reason and proves nothing about this guard. Calling
     * the service is the only way to make this test fail when — and only when —
     * the empty-parameter check is removed.
     */
    public function test_an_empty_template_variable_is_refused_before_it_reaches_meta(): void
    {
        [$proposal, $holder] = $this->makeProcess();

        $result = \App\Services\WhatsAppService::sendTemplateForType(
            'rgpd_consent_request',
            true,
            '912345678',
            ['Joana Martins', '', 'https://app.test/publico/rgpd/abc'],
            'irrelevante',
            $proposal,
            $holder->id,
        );

        $this->assertNull($result);
        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count(), 'nem se escreve a linha: não houve tentativa');
    }

    /** A filled set still goes out — the guard must not have closed the door. */
    public function test_a_fully_filled_set_of_variables_still_sends(): void
    {
        [$proposal, $holder] = $this->makeProcess();

        \App\Services\WhatsAppService::sendTemplateForType(
            'rgpd_consent_request',
            true,
            '912345678',
            ['Joana Martins', 'Mara GC', 'https://app.test/publico/rgpd/abc'],
            'irrelevante',
            $proposal,
            $holder->id,
        );

        $this->assertSame(1, WhatsAppMessage::count());
    }

    /**
     * The real path that used to produce an empty slot: a proposal with no
     * creator, which is EVERY submission from the public financing form.
     *
     * The refusal above still stands — an empty {{2}} must never reach Meta.
     * What changed (LF-152, com o opt-in público) is that this path no longer
     * produces one: the slot falls back to a generic name, so a client who
     * asked to be contacted by WhatsApp on the public form actually is.
     * Sending nothing here would have made that checkbox decorative.
     */
    public function test_a_process_with_no_consultant_falls_back_instead_of_sending_an_empty_name(): void
    {
        [$proposal, $holder] = $this->makeProcess();
        $proposal->creator_id = null;
        $proposal->assigned_id = null;
        $proposal->save();

        ProposalRgpdConsent::dispatchForHolder($proposal->fresh(), $holder, null);

        $this->assertSame(1, WhatsAppMessage::count());

        $params = array_column(
            Http::recorded()[0][0]->data()['template']['components'][0]['parameters'],
            'text'
        );
        $this->assertSame('a equipa de crédito', $params[1]);
        $this->assertNotSame('', trim($params[1]), 'a recusa de slots vazios continua a valer');
    }

    /**
     * The holder card has to be able to say WHERE the consent came from: _by is
     * null whenever the client granted it himself, and "Registado a {data}" with
     * no author reads as "registado por ninguém".
     */
    public function test_the_card_is_told_where_the_consent_came_from(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        $holder->forceFill([
            'whatsapp_opt_in'        => true,
            'whatsapp_opt_in_at'     => now(),
            'whatsapp_opt_in_by'     => null,
            'whatsapp_opt_in_source' => AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
        ])->save();

        $props = $this->actingAs($creator)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props'];

        $card = $props['proposal']['fundingProposal']['accountHolders'][0];
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, $card['whatsapp_opt_in_source']);
        $this->assertNull($card['whatsapp_opt_in_by']);
    }

    /**
     * Opted in with a number the channel cannot write to. Without this flag the
     * card is indistinguishable from a reachable holder and the WhatsApp simply
     * never goes out — the exact silence the public form can now produce, since
     * it accepts the opt-in without validating the phone's shape.
     */
    public function test_the_card_is_told_when_the_number_cannot_be_messaged(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        $holder->forceFill([
            'whatsapp_opt_in' => true,
            'phone_number'    => '600000000', // nine digits, not a Portuguese number
        ])->save();

        $props = $this->actingAs($creator)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertFalse($props['proposal']['fundingProposal']['accountHolders'][0]['whatsapp_phone_usable']);
    }

    public function test_the_card_reports_a_usable_number_as_usable(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        $holder->forceFill(['whatsapp_opt_in' => true, 'phone_number' => '912345678'])->save();

        $props = $this->actingAs($creator)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($props['proposal']['fundingProposal']['accountHolders'][0]['whatsapp_phone_usable']);
    }

    // -----------------------------------------------------------------
    // 4. The panel obeys the anonymisation the page already applies
    // -----------------------------------------------------------------

    public function test_the_panel_hides_the_phone_from_a_coordinator(): void
    {
        $coordinator = tap(User::factory()->create(), fn ($u) => $u->assignRole('Coordinator'));
        [$proposal, $holder] = $this->makeProcess($coordinator);

        WhatsAppMessage::create([
            'direction' => 'outbound', 'phone' => '+351912345678',
            'type_key' => 'rgpd_consent_request', 'status' => 'sent',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $props = $this->actingAs($coordinator)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($props['isCoordinator']);
        $this->assertSame('N/A', $props['proposal']['fundingProposal']['accountHolders'][0]['phone']);
        $this->assertSame('N/A', $props['proposal']['whatsappLogs'][0]['phone'], 'o painel não pode devolver o que o cartão esconde');
    }

    public function test_the_credit_manager_still_sees_the_real_number(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();

        WhatsAppMessage::create([
            'direction' => 'outbound', 'phone' => '+351912345678',
            'type_key' => 'rgpd_consent_request', 'status' => 'sent',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $props = $this->actingAs($creator)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('+351912345678', $props['proposal']['whatsappLogs'][0]['phone']);
    }

    // -----------------------------------------------------------------
    // 5. The admin page only offers the channel where it works
    // -----------------------------------------------------------------

    public function test_only_the_types_with_a_template_are_flagged_for_the_channel_selector(): void
    {
        // A real client-facing type with no WhatsApp template. firstOrCreate
        // because a migration already seeds this key — the point is the flag it
        // comes back with, not who created the row.
        $other = EmailNotificationType::firstOrCreate(
            ['key' => 'funding_approved_client'],
            ['name' => 'Crédito Aprovado (Cliente)', 'category' => 'financing', 'is_active' => true]
        );
        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $other->id],
            ['is_enabled' => true, 'recipient_type' => 'roles']
        );

        $ceo = tap(User::factory()->create(), fn ($u) => $u->assignRole('CEO'));

        $types = collect($this->actingAs($ceo)
            ->get(route('admin.email-settings.index'))
            ->assertOk()
            ->viewData('page')['props']['notificationTypes'])
            ->keyBy('key');

        $this->assertTrue($types['rgpd_consent_request']['has_whatsapp_template']);
        $this->assertTrue($types['funding_documents_request']['has_whatsapp_template']);
        $this->assertFalse(
            $types['funding_approved_client']['has_whatsapp_template'],
            'um tipo sem template não pode oferecer o canal — grava e nunca envia nada'
        );
    }

    // -----------------------------------------------------------------
    // 6. A failure is terminal
    // -----------------------------------------------------------------

    public function test_a_redelivered_status_cannot_resurrect_a_failed_message(): void
    {
        config(['services.whatsapp.app_secret' => 'segredo']);
        [$proposal, $holder] = $this->makeProcess();

        $row = WhatsAppMessage::create([
            'direction' => 'outbound', 'wa_message_id' => 'wamid.TERMINAL',
            'phone' => '+351912345678', 'type_key' => 'rgpd_consent_request',
            'status' => 'failed', 'error' => 'Template name does not exist',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        foreach (['sent', 'delivered', 'read'] as $late) {
            $payload = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [[
                'id' => 'wamid.TERMINAL', 'status' => $late,
            ]]]]]]]]);

            $this->call('POST', '/webhooks/whatsapp', [], [], [], [
                'HTTP_X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $payload, 'segredo'),
                'CONTENT_TYPE'             => 'application/json',
            ], $payload)->assertOk();

            $this->assertSame('failed', $row->fresh()->status, "um '{$late}' reentregue não pode desfazer a falha");
        }
    }

    // -----------------------------------------------------------------
    // 7. The consent carries its evidence
    // -----------------------------------------------------------------

    public function test_turning_the_opt_in_on_records_when_and_who(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        $holder->forceFill(['whatsapp_opt_in' => false])->save();

        $this->actingAs($creator)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => $holder->name, 'email' => $holder->email, 'phone' => '912345678', 'whatsapp_opt_in' => true, 'whatsapp_opt_in_seen' => false]
        );

        $fresh = $holder->fresh();
        $this->assertTrue((bool) $fresh->whatsapp_opt_in);
        $this->assertNotNull($fresh->whatsapp_opt_in_at, 'um consentimento sem data não se demonstra');
        $this->assertSame($creator->id, (int) $fresh->whatsapp_opt_in_by);
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_STAFF, $fresh->whatsapp_opt_in_source);
        $this->assertSame(
            AccountHolder::WHATSAPP_CONSENT_TEXT_STAFF,
            $fresh->whatsapp_opt_in_text,
            'a prova guarda a etiqueta que a equipa viu, não a frase na 1.ª pessoa que o cliente lê'
        );
        $this->assertNotNull($fresh->whatsapp_opt_in_ip);
    }

    public function test_saving_an_unrelated_field_does_not_move_the_consent_date(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        $holder->forceFill([
            'whatsapp_opt_in'        => true,
            'whatsapp_opt_in_at'     => now()->subMonth(),
            'whatsapp_opt_in_by'     => $creator->id,
            // Um consentimento dado pelo próprio cliente: uma gravação da equipa
            // não o pode reetiquetar como registado por ela.
            'whatsapp_opt_in_source' => AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            'whatsapp_opt_in_text'   => AccountHolder::WHATSAPP_CONSENT_TEXT,
        ])->save();
        $original = $holder->fresh()->whatsapp_opt_in_at;

        $this->actingAs($creator)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => 'Joana M. Martins', 'email' => $holder->email, 'phone' => '912345678', 'whatsapp_opt_in' => true, 'whatsapp_opt_in_seen' => true]
        );

        $this->assertEquals(
            $original->toDateTimeString(),
            $holder->fresh()->whatsapp_opt_in_at->toDateTimeString(),
            'a data é o registo de QUANDO o cliente autorizou, não de quando alguém gravou o cartão'
        );
        $fresh = $holder->fresh();
        $this->assertSame(
            AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            $fresh->whatsapp_opt_in_source,
            'uma gravação da equipa não pode reescrever a origem de um consentimento do cliente'
        );
        $this->assertSame(
            AccountHolder::WHATSAPP_CONSENT_TEXT,
            $fresh->whatsapp_opt_in_text,
            'o texto guardado é o que a pessoa leu — reescrevê-lo esvazia a prova'
        );
    }

    public function test_turning_it_off_clears_the_evidence_with_it(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        $holder->forceFill([
            'whatsapp_opt_in' => true, 'whatsapp_opt_in_at' => now(), 'whatsapp_opt_in_by' => $creator->id,
            'whatsapp_opt_in_source' => AccountHolder::WHATSAPP_SOURCE_STAFF,
            'whatsapp_opt_in_text' => AccountHolder::WHATSAPP_CONSENT_TEXT_STAFF,
            'whatsapp_opt_in_ip' => '127.0.0.1',
        ])->save();

        $this->actingAs($creator)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => $holder->name, 'email' => $holder->email, 'phone' => '912345678', 'whatsapp_opt_in' => false, 'whatsapp_opt_in_seen' => true]
        );

        $fresh = $holder->fresh();
        $this->assertFalse((bool) $fresh->whatsapp_opt_in);
        $this->assertNull($fresh->whatsapp_opt_in_at, 'uma data sobre um consentimento retirado lê-se como permissão');
        $this->assertNull($fresh->whatsapp_opt_in_by);
        $this->assertNull($fresh->whatsapp_opt_in_source);
        $this->assertNull($fresh->whatsapp_opt_in_text, 'a frase é a parte que continuaria a afirmar a autorização');
        $this->assertNull($fresh->whatsapp_opt_in_ip);
    }

    /** LF-1646: the card's toggle leaves a line in the process history, once per real change. */
    public function test_the_staff_toggle_logs_each_real_change_and_only_those(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        $holder->forceFill(['whatsapp_opt_in' => false])->save();
        $send = fn (bool $on) => $this->actingAs($creator)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => $holder->name, 'email' => $holder->email, 'phone' => '912345678', 'whatsapp_opt_in' => $on, 'whatsapp_opt_in_seen' => ! $on] // double click: both requests saw the old value
        );
        $lines = fn () => \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->orderBy('id')->get();
        $prefix = \App\Services\WhatsAppConsentHistory::PREFIX;

        $send(true);
        $send(true); // same value: no event
        $this->assertSame([$prefix.'A equipa registou a autorização de contacto por WhatsApp do 1.º titular.'], $lines()->pluck('description')->all());
        $this->assertSame($creator->id, (int) $lines()->first()->user_id);

        $send(false);
        $send(false);
        $this->assertSame(
            [$prefix.'A equipa registou a autorização de contacto por WhatsApp do 1.º titular.', $prefix.'A equipa retirou a autorização de contacto por WhatsApp do 1.º titular.'],
            $lines()->pluck('description')->all()
        );
        foreach ($lines() as $l) {
            $this->assertStringNotContainsString($holder->name, $l->description);
        }
    }

    /** An explicit null used to pass validation and be cast to false — a silent withdrawal. */
    public function test_an_explicit_null_is_refused_rather_than_read_as_a_withdrawal(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();

        $this->actingAs($creator)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => $holder->name, 'email' => $holder->email, 'phone' => '912345678', 'whatsapp_opt_in' => null]
        )->assertSessionHasErrors('whatsapp_opt_in');

        $this->assertTrue((bool) $holder->fresh()->whatsapp_opt_in, 'o consentimento tem de ficar de pé');
    }

    /** Omitting the field entirely still means "leave it alone". */
    public function test_an_omitted_field_leaves_the_consent_untouched(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();

        $this->actingAs($creator)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => 'Joana M. Martins', 'email' => $holder->email, 'phone' => '912345678']
        );

        $this->assertTrue((bool) $holder->fresh()->whatsapp_opt_in);
    }

    // -----------------------------------------------------------------
    // 8. Deleting the process takes the ledger with it
    // -----------------------------------------------------------------

    public function test_deleting_the_process_erases_the_whatsapp_ledger(): void
    {
        $ceo = tap(User::factory()->create(), fn ($u) => $u->assignRole('CEO'));
        [$proposal, $holder] = $this->makeProcess($ceo);

        WhatsAppMessage::create([
            'direction' => 'outbound', 'phone' => '+351912345678',
            'type_key' => 'rgpd_consent_request', 'status' => 'sent',
            'body' => 'Olá Joana Martins, ... Assine aqui: https://app.test/publico/rgpd/TOKEN-VIVO',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $this->actingAs($ceo)->delete(route('process.delete', $proposal->id));

        $this->assertSame(
            0,
            WhatsAppMessage::count(),
            'a linha não pode sobreviver órfã com o telefone e o link do cliente'
        );
    }

    // -----------------------------------------------------------------
    // "Este número está noutros processos em curso"
    // -----------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    private function otherProcessesSeenOn(Proposal $proposal, User $viewer): array
    {
        return $this->actingAs($viewer)
            ->get(route('process.detail', $proposal->id))
            ->assertOk()
            ->viewData('page')['props']['proposal']['whatsappMeta']['other_processes_same_phone'];
    }

    public function test_the_shared_number_warning_waits_for_the_client_to_write(): void
    {
        [$proposal, , $creator] = $this->makeProcess();
        [$other] = $this->makeProcess($creator);

        $this->assertSame(
            [],
            $this->otherProcessesSeenOn($proposal, $creator),
            'sem mensagem do cliente não há nada a atribuir nem a que responder'
        );
    }

    public function test_the_shared_number_warning_appears_once_the_client_wrote_even_typed_differently(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        [$other, $otherHolder] = $this->makeProcess($creator);
        // The same handset, typed the way the webhook still recognises it.
        $otherHolder->forceFill(['phone_number' => '+351 912 345 678'])->save();

        WhatsAppMessage::create([
            'direction' => 'inbound', 'phone' => '+351912345678', 'status' => 'received',
            'body' => 'Olá', 'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $this->assertSame([$other->id], array_column($this->otherProcessesSeenOn($proposal, $creator), 'id'));

        // LF-100373: a ligação usa a chave crua do URL (o número), não a
        // etiqueta «N° GC …» que se mostra.
        $seen = $this->otherProcessesSeenOn($proposal, $creator);
        $this->assertSame($other->fresh()->detailKey(), $seen[0]['key']);
        $this->assertStringNotContainsString(' ', $seen[0]['key']);
    }

    public function test_a_second_titular_sharing_a_number_elsewhere_does_not_raise_the_warning(): void
    {
        [$proposal, $holder, $creator] = $this->makeProcess();
        [, $otherHolder] = $this->makeProcess($creator);
        $otherHolder->forceFill(['phone_number' => '936666666'])->save();

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $holder->funding_proposal_id,
            'name'                => 'Rui Martins',
            'email'               => 'rui@teste.pt',
            'phone_number'        => '936666666',
            'first_holder'        => false,
        ])->save();

        WhatsAppMessage::create([
            'direction' => 'inbound', 'phone' => '+351912345678', 'status' => 'received',
            'body' => 'Olá', 'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
        ]);

        $this->assertSame(
            [],
            $this->otherProcessesSeenOn($proposal, $creator),
            'o canal é do 1.º titular — o telemóvel do 2.º não diz nada sobre esta conversa'
        );
    }
}
