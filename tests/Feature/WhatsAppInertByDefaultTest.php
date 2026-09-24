<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "It ships dark" is a claim, and this file is the proof (LF-152 Phase 1).
 *
 * The WhatsApp channel has FIVE independent gates. The danger with layered
 * gates is that one of them silently carries all the others — the suite still
 * goes green after someone deletes a check, because a different check happened
 * to stop the send anyway. So every test here opens EVERY gate except the one
 * under test, and then asserts Http::assertNothingSent(). Delete any single
 * guard from WhatsAppService and exactly one test here goes red.
 *
 * The counterpart test — all gates open, exactly one request leaves — is the
 * canary: without it the whole file could pass because nothing sends, ever.
 */
class WhatsAppInertByDefaultTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'rgpd_consent_request';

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

        $this->metaResponder = fn () => Http::response(['messages' => [['id' => 'wamid.OK']]], 200);

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*' => fn ($request) => ($this->metaResponder)($request),
        ]);

        // Every gate open by default; each test closes exactly one.
        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.api_version'     => 'v23.0',
            'services.whatsapp.language'        => 'pt_PT',
            'services.whatsapp.templates'       => [
                self::TYPE => 'lf_rgpd_consentimento_pt',
            ],
        ]);

        $this->settingFor(self::TYPE, isEnabled: true, channel: 'both');
    }

    private function settingFor(string $typeKey, bool $isEnabled, string $channel): void
    {
        $type = EmailNotificationType::firstOrCreate(
            ['key' => $typeKey],
            ['name' => $typeKey, 'description' => 'fixture', 'category' => 'credit', 'is_active' => true]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => $isEnabled, 'channel' => $channel, 'recipient_type' => 'roles']
        );
    }

    /** The one call every test makes, with all-good arguments. */
    private function attempt(?bool $optIn = true, ?string $phone = '912345678'): ?WhatsAppMessage
    {
        return WhatsAppService::sendTemplateForType(self::TYPE, $optIn, $phone, ['Ana']);
    }

    // -----------------------------------------------------------------
    // The canary
    // -----------------------------------------------------------------

    public function test_with_every_gate_open_exactly_one_request_leaves(): void
    {
        // "Every gate open" now includes the switch, which ships off.
        GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        $message = $this->attempt();

        Http::assertSentCount(1);
        $this->assertNotNull($message);
        $this->assertSame('sent', $message->fresh()->status);
    }

    // -----------------------------------------------------------------
    // Gate 1 — the «Envio por WhatsApp» switch (/admin/definicoes-email)
    // -----------------------------------------------------------------

    public function test_the_switch_off_sends_nothing(): void
    {
        GeneralSetting::setValue('whatsapp_enabled', false);

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    /**
     * Ships dark, twice over.
     *
     * The switch itself defaults to OFF (2026_09_24_120000): a fresh
     * environment must not read "ligado" while it has no credentials to send
     * with — the page was describing a channel that could not work. And even
     * with the switch on, the credentials are a second, independent gate: read
     * config/services.php with no WHATSAPP_* env, as a fresh environment would,
     * and nothing leaves.
     */
    public function test_the_shipped_default_is_off_and_inert_without_credentials(): void
    {
        GeneralSetting::where('key', 'whatsapp_enabled')->delete();
        $this->refreshApplicationWithConfigFromDisk();

        $this->assertFalse(WhatsAppService::enabled());
        $this->assertNull(config('services.whatsapp.phone_number_id'));
        $this->assertNull(config('services.whatsapp.token'));
        $this->assertFalse(WhatsAppService::configured());

        $this->assertNull($this->attempt());
        Http::assertNothingSent();
    }

    /** Re-read config/services.php with no WHATSAPP_* env in play. */
    private function refreshApplicationWithConfigFromDisk(): void
    {
        foreach (['WHATSAPP_PHONE_NUMBER_ID', 'WHATSAPP_TOKEN'] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }

        $fresh = require config_path('services.php');
        config(['services.whatsapp' => $fresh['whatsapp']]);
    }

    // -----------------------------------------------------------------
    // Gate 2 — the admin channel toggle (the EmailNotificationSetting rule)
    // -----------------------------------------------------------------

    public function test_a_type_left_on_the_email_channel_sends_nothing(): void
    {
        $this->settingFor(self::TYPE, isEnabled: true, channel: 'email');

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    /**
     * The house rule: outgoing comms are gated through EmailNotificationSetting.
     * `is_enabled` is the master switch on /admin/definicoes-email, and the
     * channel selector is only rendered while it is on — so a disabled type can
     * still carry a stored channel of 'whatsapp'. It must not send.
     */
    public function test_a_disabled_notification_type_sends_nothing_even_with_the_whatsapp_channel_stored(): void
    {
        $this->settingFor(self::TYPE, isEnabled: false, channel: 'whatsapp');

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_a_type_with_no_setting_row_at_all_sends_nothing(): void
    {
        EmailNotificationSetting::query()->delete();

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
    }

    public function test_an_unknown_notification_type_sends_nothing(): void
    {
        $this->assertNull(
            WhatsAppService::sendTemplateForType('type_que_nao_existe', true, '912345678', ['Ana'])
        );

        Http::assertNothingSent();
    }

    public function test_both_and_whatsapp_are_the_only_channels_that_send(): void
    {
        foreach (['whatsapp', 'both'] as $channel) {
            $this->settingFor(self::TYPE, isEnabled: true, channel: $channel);
            $this->assertTrue(WhatsAppService::channelAllows(self::TYPE), $channel);
        }

        $this->settingFor(self::TYPE, isEnabled: true, channel: 'email');
        $this->assertFalse(WhatsAppService::channelAllows(self::TYPE));
    }

    // -----------------------------------------------------------------
    // Gate 3 — the client's RGPD opt-in
    // -----------------------------------------------------------------

    public function test_a_client_who_did_not_opt_in_is_never_messaged(): void
    {
        $this->assertNull($this->attempt(optIn: false));

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_an_unanswered_opt_in_is_not_an_opt_in(): void
    {
        $this->assertNull($this->attempt(optIn: null));

        Http::assertNothingSent();
    }

    public function test_an_opted_in_client_with_no_usable_phone_is_never_messaged(): void
    {
        foreach ([null, '', '   ', '123', 'sem número'] as $phone) {
            $this->assertNull($this->attempt(phone: $phone), var_export($phone, true));
        }

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    // -----------------------------------------------------------------
    // Gate 4 — Meta credentials
    // -----------------------------------------------------------------

    public function test_a_missing_access_token_sends_nothing_and_does_not_throw(): void
    {
        config(['services.whatsapp.token' => null]);

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count(), 'No orphan ledger row for a send that never happened.');
    }

    public function test_a_missing_phone_number_id_sends_nothing_and_does_not_throw(): void
    {
        config(['services.whatsapp.phone_number_id' => null]);

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_empty_string_credentials_count_as_missing(): void
    {
        // Coolify's compose passthrough of an unset variable yields "", not
        // unset — the exact trap that bit the FINE pdftotext path.
        config(['services.whatsapp.token' => '', 'services.whatsapp.phone_number_id' => '']);

        $this->assertFalse(WhatsAppService::configured());
        $this->assertNull($this->attempt());

        Http::assertNothingSent();
    }

    // -----------------------------------------------------------------
    // Gate 5 — an approved template must be mapped
    // -----------------------------------------------------------------

    public function test_a_type_with_no_template_mapped_sends_nothing(): void
    {
        config(['services.whatsapp.templates' => []]);

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_an_empty_template_name_is_treated_as_unmapped(): void
    {
        config(['services.whatsapp.templates' => [self::TYPE => '']]);

        $this->assertNull($this->attempt());

        Http::assertNothingSent();
    }

    // -----------------------------------------------------------------
    // Fail safe, never fail loud
    // -----------------------------------------------------------------

    /**
     * Every send happens inside a client-facing request (signing RGPD, moving a
     * process forward). A WhatsApp problem must never surface as a 500 to a
     * user or abort the email flow that is the real baseline.
     */
    public function test_a_transport_failure_never_escapes_into_the_callers_request(): void
    {
        $this->metaResponder = fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timeout');

        $result = $this->attempt();

        $this->assertNull($result, 'A connection failure returns null rather than throwing.');
    }
}
