<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What happens when Meta says no (LF-152 Phase 1).
 *
 * These are the three errors a live integration meets first: 401 (the access
 * token expired — Meta's non-permanent tokens last 24h and even System User
 * tokens get rotated), 429 (throttled), 500 (Meta's side). None of them can be
 * produced without credentials, so they are faked here and the RECORDED
 * consequence is pinned.
 *
 * These tests describe the behaviour as it is, and it has a deliberate shape:
 * WhatsApp is a secondary channel layered on top of email, so a failure is
 * swallowed on purpose rather than propagated. What they also make visible is
 * the cost of that choice, and it is worth a reviewer's attention:
 *
 *   - The only trace of a failed send is the whatsapp_messages row and a
 *     Log::warning. Nobody is alerted; no staff-visible flag is raised the way
 *     `docs_request_send_failed` is for the email path.
 *   - Every failure collapses into the same status "failed" — an expired token
 *     (fix: rotate the credential) is indistinguishable at a glance from a 429
 *     (fix: wait) or a template-not-approved 400 (fix: get it approved).
 *   - Nothing is retried. A 429 or a 500 is a lost message, not a delayed one.
 */
class WhatsAppSendFailureTest extends TestCase
{
    use RefreshDatabase;

    private const TYPE = 'rgpd_consent_request';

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

        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token'           => 'EAAtest-access-token',
            'services.whatsapp.api_version'     => 'v23.0',
            'services.whatsapp.templates'       => [self::TYPE => 'lf_rgpd_consentimento_pt'],
        ]);

        $type = EmailNotificationType::create([
            'key'      => self::TYPE,
            'name'     => self::TYPE,
            'category' => 'credit',
            'is_active' => true,
        ]);
        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled'                 => true,
            'channel'                    => 'both',
            'recipient_type'             => 'roles',
        ]);
    }

    private function attempt(): ?WhatsAppMessage
    {
        return WhatsAppService::sendTemplateForType(self::TYPE, true, '912345678', ['Ana']);
    }

    /** Meta's real error envelope. */
    private function metaError(string $message, int $code, string $type = 'OAuthException'): array
    {
        return ['error' => [
            'message'         => $message,
            'type'            => $type,
            'code'            => $code,
            'fbtrace_id'      => 'AbCdEfGh',
            'error_subcode'   => 0,
        ]];
    }

    public function test_an_expired_token_401_is_recorded_as_failed_with_metas_reason(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(
                $this->metaError('Error validating access token: Session has expired.', 190),
                401
            ),
        ]);

        $message = $this->attempt();

        // The attempt IS returned (unlike a closed gate, which returns null) —
        // that is how a caller can tell "tried and failed" from "never tried".
        $this->assertNotNull($message);
        $message->refresh();

        $this->assertSame('failed', $message->status);
        $this->assertNull($message->wa_message_id);
        $this->assertStringContainsString('Session has expired', $message->error);
        $this->assertStringContainsString('190', $message->error);
    }

    public function test_a_rate_limited_429_is_recorded_and_not_retried(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(
                $this->metaError('(#130429) Rate limit hit', 130429, 'OAuthException'),
                429
            ),
        ]);

        $message = $this->attempt();

        Http::assertSentCount(1); // no retry, no backoff — one shot only.
        $this->assertSame('failed', $message->fresh()->status);
        $this->assertStringContainsString('130429', $message->fresh()->error);
    }

    public function test_a_meta_side_500_is_recorded_and_not_retried(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(
                $this->metaError('An unknown error occurred', 1, 'OAuthException'),
                500
            ),
        ]);

        $message = $this->attempt();

        Http::assertSentCount(1);
        $this->assertSame('failed', $message->fresh()->status);
    }

    /**
     * The most likely first-live-send failure of all: the pt_PT template was
     * never approved on the WABA. Meta answers 400, not 401/429 — and the row
     * has to carry enough to diagnose it.
     */
    public function test_an_unapproved_template_400_lands_on_the_ledger_with_a_readable_reason(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(
                $this->metaError(
                    '(#132001) Template name does not exist in the translation',
                    132001,
                    'OAuthException'
                ),
                400
            ),
        ]);

        $message = $this->attempt();

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertStringContainsString('Template name does not exist', $message->fresh()->error);
    }

    /**
     * Meta error bodies can be long (a stack of user_title/user_msg fields).
     * The `error` column is TEXT and the service truncates at 2000 chars — the
     * point is that a verbose error can never abort the write.
     */
    public function test_a_very_long_error_body_is_truncated_rather_than_dropped(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(str_repeat('x', 9000), 400),
        ]);

        $message = $this->attempt();

        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame(2000, strlen($message->fresh()->error));
    }

    /**
     * A network timeout is NOT an API error: the request may or may not have
     * reached Meta. The service catches it, returns null and leaves the row on
     * "queued" — deliberately not "failed", because claiming a message failed
     * when it may have been delivered would be worse than saying nothing.
     *
     * The reviewer-visible consequence: such a row stays "queued" forever
     * unless Meta's status webhook later moves it, and the panel shows it as
     * pending rather than as a problem.
     */
    public function test_a_connection_timeout_leaves_a_queued_row_and_returns_null(): void
    {
        Http::fake([
            'graph.facebook.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28'),
        ]);

        $this->assertNull($this->attempt());

        $this->assertSame(1, WhatsAppMessage::count());
        $this->assertSame('queued', WhatsAppMessage::first()->status);
    }

    /**
     * The failure must not take the caller down with it. Both Phase-1 call
     * sites run inside a user request that has already sent the email.
     */
    public function test_no_failure_mode_throws_out_of_the_service(): void
    {
        // One stub, one mutable status: Http::fake() appends rather than
        // replaces, so re-faking inside the loop would not change the answer.
        $status = 401;
        Http::fake([
            'graph.facebook.com/*' => function () use (&$status) {
                return Http::response($this->metaError('nope', 1), $status);
            },
        ]);

        foreach ([401, 429, 500, 400, 503] as $status) {
            $this->attempt(); // would fail the test by raising, if it raised.
        }

        $this->assertSame(5, WhatsAppMessage::where('status', 'failed')->count());
    }
}
