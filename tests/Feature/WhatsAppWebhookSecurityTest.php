<?php

namespace Tests\Feature;

use App\Models\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * /webhooks/whatsapp — the two ways in from the public internet (LF-152).
 *
 * This endpoint is unauthenticated by design: Meta cannot log in, so the only
 * thing standing between a stranger and our client conversation data is the
 * verify token on the GET and the X-Hub-Signature-256 HMAC on the POST. Both
 * are cheap to get subtly wrong and impossible to smoke-test without a Meta
 * app, which makes them exactly the thing to pin here.
 *
 * Meta's documented contract:
 *   GET  ?hub.mode=subscribe&hub.verify_token=<ours>&hub.challenge=<nonce>
 *        → echo the challenge verbatim, 200, text/plain. (PHP turns the dots
 *        in those query keys into underscores, hence hub_mode/hub_verify_token.)
 *   POST X-Hub-Signature-256: sha256=<hex HMAC-SHA256 of the RAW body, keyed
 *        with the app secret>.
 */
class WhatsAppWebhookSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const VERIFY_TOKEN = 'token-de-verificacao-lf-152';
    private const APP_SECRET = 'o-app-secret-da-meta';

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        config([
            'services.whatsapp.verify_token' => self::VERIFY_TOKEN,
            'services.whatsapp.app_secret'   => self::APP_SECRET,
        ]);
    }

    // =================================================================
    // GET — the subscription handshake
    // =================================================================

    private function handshake(array $query): TestResponse
    {
        return $this->get('/webhooks/whatsapp?' . http_build_query($query));
    }

    public function test_the_right_verify_token_gets_the_challenge_echoed_verbatim(): void
    {
        $response = $this->handshake([
            'hub.mode'         => 'subscribe',
            'hub.verify_token' => self::VERIFY_TOKEN,
            'hub.challenge'    => '1158201444',
        ]);

        $response->assertOk();
        // Verbatim: same bytes, nothing appended, no JSON wrapper, no newline.
        $this->assertSame('1158201444', $response->getContent());
        $this->assertStringStartsWith('text/plain', $response->headers->get('Content-Type'));
    }

    public function test_a_wrong_verify_token_is_refused_and_the_challenge_is_not_echoed(): void
    {
        $response = $this->handshake([
            'hub.mode'         => 'subscribe',
            'hub.verify_token' => 'token-errado',
            'hub.challenge'    => 'NAO-DEVE-APARECER',
        ]);

        $response->assertForbidden();
        $this->assertStringNotContainsString('NAO-DEVE-APARECER', $response->getContent());
    }

    public function test_a_missing_verify_token_is_refused_and_the_challenge_is_not_echoed(): void
    {
        $response = $this->handshake([
            'hub.mode'      => 'subscribe',
            'hub.challenge' => 'NAO-DEVE-APARECER',
        ]);

        $response->assertForbidden();
        $this->assertStringNotContainsString('NAO-DEVE-APARECER', $response->getContent());
    }

    /**
     * A token that is a PREFIX of ours must not pass. This is the shape of
     * failure a length-blind or truncating comparison produces.
     */
    public function test_a_prefix_of_the_verify_token_is_refused(): void
    {
        foreach (['token-de-verificacao', 'token-de-verificacao-lf-152-e-mais', '', '0'] as $candidate) {
            $response = $this->handshake([
                'hub.mode'         => 'subscribe',
                'hub.verify_token' => $candidate,
                'hub.challenge'    => 'NAO-DEVE-APARECER',
            ]);

            $response->assertForbidden();
            $this->assertStringNotContainsString('NAO-DEVE-APARECER', $response->getContent(), $candidate);
        }
    }

    public function test_the_wrong_hub_mode_is_refused(): void
    {
        foreach (['unsubscribe', '', 'Subscribe'] as $mode) {
            $this->handshake([
                'hub.mode'         => $mode,
                'hub.verify_token' => self::VERIFY_TOKEN,
                'hub.challenge'    => 'NAO-DEVE-APARECER',
            ])->assertForbidden();
        }

        // No mode at all.
        $this->handshake([
            'hub.verify_token' => self::VERIFY_TOKEN,
            'hub.challenge'    => 'NAO-DEVE-APARECER',
        ])->assertForbidden();
    }

    /**
     * Fails CLOSED. With no verify token configured — the state of every
     * environment today — an empty ?hub.verify_token= must not match an empty
     * expectation and turn the endpoint into an open reflector.
     */
    public function test_with_no_verify_token_configured_the_handshake_is_refused(): void
    {
        config(['services.whatsapp.verify_token' => null]);

        $this->handshake([
            'hub.mode'         => 'subscribe',
            'hub.verify_token' => '',
            'hub.challenge'    => 'NAO-DEVE-APARECER',
        ])->assertForbidden();

        config(['services.whatsapp.verify_token' => '']);

        $this->handshake([
            'hub.mode'         => 'subscribe',
            'hub.verify_token' => '',
            'hub.challenge'    => 'NAO-DEVE-APARECER',
        ])->assertForbidden();
    }

    // =================================================================
    // POST — the HMAC signature
    // =================================================================

    private function sign(string $rawBody, string $secret = self::APP_SECRET): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    }

    private function postRaw(string $rawBody, ?string $signature): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($signature !== null) {
            $server['HTTP_X_HUB_SIGNATURE_256'] = $signature;
        }

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], $server, $rawBody);
    }

    /** A Meta status callback for an existing outbound row. */
    private function statusPayload(string $waId, string $status): string
    {
        return json_encode([
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => '102290129340398',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata'          => ['display_phone_number' => '351210000000', 'phone_number_id' => '109876543210987'],
                        'statuses'          => [[
                            'id'           => $waId,
                            'status'       => $status,
                            'timestamp'    => (string) now()->timestamp,
                            'recipient_id' => '351912345678',
                        ]],
                    ],
                ]],
            ]],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function outboundRow(string $waId = 'wamid.TESTE', string $status = 'sent'): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            'direction'     => 'outbound',
            'phone'         => '+351912345678',
            'type_key'      => 'rgpd_consent_request',
            'template_name' => 'lf_rgpd_consentimento_pt',
            'status'        => $status,
            'wa_message_id' => $waId,
        ]);
    }

    public function test_a_correctly_signed_payload_is_accepted_and_applied(): void
    {
        $row = $this->outboundRow();
        $raw = $this->statusPayload('wamid.TESTE', 'delivered');

        $this->postRaw($raw, $this->sign($raw))->assertOk();

        $this->assertSame('delivered', $row->fresh()->status);
    }

    public function test_a_wrong_signature_is_refused_and_changes_nothing(): void
    {
        $row = $this->outboundRow();
        $raw = $this->statusPayload('wamid.TESTE', 'delivered');

        $this->postRaw($raw, 'sha256=' . str_repeat('a', 64))->assertForbidden();

        $this->assertSame('sent', $row->fresh()->status);
    }

    public function test_a_missing_signature_header_is_refused_and_changes_nothing(): void
    {
        $row = $this->outboundRow();
        $raw = $this->statusPayload('wamid.TESTE', 'delivered');

        $this->postRaw($raw, null)->assertForbidden();
        $this->postRaw($raw, '')->assertForbidden();

        $this->assertSame('sent', $row->fresh()->status);
    }

    /**
     * The attack this actually stops: a real signature, lifted from a genuine
     * Meta call, replayed over a body someone edited. The HMAC has to be
     * computed over the bytes we received, not over anything we re-serialise.
     */
    public function test_a_signature_computed_over_a_different_body_is_refused(): void
    {
        $row = $this->outboundRow();

        $honest = $this->statusPayload('wamid.TESTE', 'delivered');
        $tampered = $this->statusPayload('wamid.TESTE', 'read');

        // Signature of the honest body, sent with the tampered one.
        $this->postRaw($tampered, $this->sign($honest))->assertForbidden();

        $this->assertSame('sent', $row->fresh()->status);
    }

    /**
     * Even a single flipped byte anywhere in the payload must invalidate it —
     * including in whitespace, which a re-encode-then-hash implementation would
     * happily normalise away.
     */
    public function test_the_hmac_is_over_the_raw_bytes_not_a_reserialised_body(): void
    {
        $row = $this->outboundRow();
        $raw = $this->statusPayload('wamid.TESTE', 'delivered');

        // Same JSON semantics, different bytes: pretty-printed.
        $prettified = json_encode(json_decode($raw, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $this->assertNotSame($raw, $prettified);

        // Signed over its own bytes → accepted, and applied.
        $this->postRaw($prettified, $this->sign($prettified))->assertOk();
        $this->assertSame('delivered', $row->fresh()->status);

        // Signed over the compact form but sent pretty-printed → refused.
        $other = $this->outboundRow('wamid.OUTRO');
        $rawOther = $this->statusPayload('wamid.OUTRO', 'delivered');
        $prettyOther = json_encode(json_decode($rawOther, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $this->postRaw($prettyOther, $this->sign($rawOther))->assertForbidden();
        $this->assertSame('sent', $other->fresh()->status);
    }

    public function test_a_signature_keyed_with_the_wrong_secret_is_refused(): void
    {
        $row = $this->outboundRow();
        $raw = $this->statusPayload('wamid.TESTE', 'delivered');

        $this->postRaw($raw, $this->sign($raw, 'o-secret-de-outra-app'))->assertForbidden();

        $this->assertSame('sent', $row->fresh()->status);
    }

    /**
     * The algorithm prefix is part of the header, not decoration: an attacker
     * must not be able to downgrade us to a weaker digest or drop the prefix.
     */
    public function test_the_sha256_prefix_is_required_and_not_interchangeable(): void
    {
        $row = $this->outboundRow();
        $raw = $this->statusPayload('wamid.TESTE', 'delivered');
        $hex = hash_hmac('sha256', $raw, self::APP_SECRET);

        foreach ([
            $hex,                                                   // bare hex, no prefix
            'sha1=' . hash_hmac('sha1', $raw, self::APP_SECRET),    // downgraded
            'sha256 ' . $hex,                                       // space instead of '='
            'SHA256=' . $hex,                                       // wrong case on the scheme
            'sha256=' . strtoupper($hex),                           // wrong case on the digest
        ] as $header) {
            $this->postRaw($raw, $header)->assertForbidden();
        }

        $this->assertSame('sent', $row->fresh()->status);
    }

    /**
     * Fails CLOSED with no app secret configured — the state of every
     * environment today. An unauthenticated webhook that mutates client
     * conversation data would be the serious version of this bug.
     */
    public function test_with_no_app_secret_configured_every_post_is_refused(): void
    {
        $row = $this->outboundRow();
        $raw = $this->statusPayload('wamid.TESTE', 'delivered');

        foreach ([null, ''] as $secret) {
            config(['services.whatsapp.app_secret' => $secret]);

            // Both an unsigned call and one signed with an empty key.
            $this->postRaw($raw, null)->assertForbidden();
            $this->postRaw($raw, 'sha256=' . hash_hmac('sha256', $raw, ''))->assertForbidden();
        }

        $this->assertSame('sent', $row->fresh()->status);
    }

    /**
     * The comparison itself. A `==`/`===` on an HMAC leaks the digest one byte
     * at a time to anyone willing to time the responses, and no black-box test
     * can observe that reliably — so this reads the source and pins the choice.
     * It is the one assertion here that a refactor is allowed to change only
     * deliberately.
     */
    public function test_both_secret_comparisons_are_timing_safe(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/WhatsAppWebhookController.php'));

        $this->assertNotFalse($source);
        // One hash_equals for the verify token, one for the signature.
        $this->assertGreaterThanOrEqual(
            2,
            substr_count($source, 'hash_equals('),
            'Both the verify token and the X-Hub-Signature-256 comparison must use hash_equals().'
        );
        // And no loose/strict comparison of either secret slipped back in.
        $this->assertDoesNotMatchRegularExpression(
            '/\$(signature|expected|token)\s*={2,3}/',
            $source,
            'A secret is being compared with == / === instead of hash_equals().'
        );
    }
}
