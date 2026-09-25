<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The free-text (session) message we would put on the wire (LF-152 Phase 2).
 *
 * WhatsAppReplyTest covers WHEN a staff reply may be sent — the 24h window, the
 * opt-in, the phone-mismatch refusal. This file covers WHAT is sent, field by
 * field against Meta's Cloud API reference, the same way
 * WhatsAppOutboundContractTest does for the template path. It is the second
 * half of the same argument: no credentials exist anywhere, so the request
 * shape is the only thing that can be validated before a live smoke test, and
 * a session message has a different envelope from a template one.
 *
 * Meta's documented text-message body:
 *   { messaging_product, recipient_type, to, type: "text",
 *     text: { preview_url, body } }
 */
class WhatsAppFreeTextContractTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_NUMBER_ID = '109876543210987';
    private const TOKEN = 'EAAtest-access-token';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEXT']]], 200),
        ]);

        config([
            'services.whatsapp.phone_number_id' => self::PHONE_NUMBER_ID,
            'services.whatsapp.token'           => self::TOKEN,
            'services.whatsapp.api_version'     => 'v23.0',
        ]);

        // The channel ships OFF (2026_09_24_120000): a test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );
    }

    private function sentRequest(): Request
    {
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded, 'Expected exactly one call to Meta.');

        return $recorded[0][0];
    }

    public function test_the_session_message_goes_to_the_same_configured_endpoint(): void
    {
        WhatsAppService::sendText(true, '912345678', 'Bom dia, já temos resposta do banco.');

        $request = $this->sentRequest();

        $this->assertSame('POST', $request->method());
        $this->assertSame(
            'https://graph.facebook.com/v23.0/' . self::PHONE_NUMBER_ID . '/messages',
            $request->url()
        );
        $this->assertSame(['Bearer ' . self::TOKEN], $request->header('Authorization'));
    }

    public function test_the_body_is_exactly_metas_documented_text_envelope(): void
    {
        WhatsAppService::sendText(true, '+351 912 345 678', 'Bom dia, já temos resposta do banco.');

        $body = $this->sentRequest()->data();

        $this->assertSame(
            ['messaging_product', 'recipient_type', 'text', 'to', 'type'],
            collect(array_keys($body))->sort()->values()->all()
        );

        $this->assertSame('whatsapp', $body['messaging_product']);
        $this->assertSame('individual', $body['recipient_type']);
        $this->assertSame('text', $body['type']);
        $this->assertSame('+351912345678', $body['to']);

        $this->assertSame(
            ['body', 'preview_url'],
            collect(array_keys($body['text']))->sort()->values()->all()
        );
        $this->assertSame('Bom dia, já temos resposta do banco.', $body['text']['body']);
    }

    /**
     * preview_url must stay false. With it on, Meta fetches whatever URL the
     * staff member happened to paste and renders a preview card inside the
     * client's chat — an outbound request from our WABA to a third-party site,
     * triggered by free text, on a channel that carries credit-process data.
     */
    public function test_link_preview_is_off_even_when_the_reply_contains_a_url(): void
    {
        WhatsAppService::sendText(true, '912345678', 'Veja aqui: https://lfimovida.pt/processo/123');

        $text = $this->sentRequest()->data()['text'];

        $this->assertFalse($text['preview_url']);
        $this->assertSame('Veja aqui: https://lfimovida.pt/processo/123', $text['body']);
    }

    /** The text is sent verbatim — no truncation, no escaping, no re-wrapping. */
    public function test_the_reply_text_travels_verbatim_including_accents_and_newlines(): void
    {
        $written = "Olá João,\nA sua simulação está pronta — ligamos amanhã.\nCumprimentos, L&F";

        WhatsAppService::sendText(true, '912345678', $written);

        $this->assertSame($written, $this->sentRequest()->data()['text']['body']);
    }

    /**
     * The free-text path has one gate fewer than the template path on purpose
     * (a manual reply is not a notification type, so the admin channel toggle
     * does not apply) — but the other three still hold, and this file is where
     * that difference is stated rather than assumed.
     */
    public function test_the_feature_flag_credentials_and_opt_in_still_gate_the_free_text_path(): void
    {
        GeneralSetting::setValue('whatsapp_enabled', false);
        $this->assertNull(WhatsAppService::sendText(true, '912345678', 'olá'));
        Http::assertNothingSent();

        GeneralSetting::setValue('whatsapp_enabled', true);
        config(['services.whatsapp.token' => null]);
        $this->assertNull(WhatsAppService::sendText(true, '912345678', 'olá'));
        Http::assertNothingSent();

        config(['services.whatsapp.token' => self::TOKEN]);
        $this->assertNull(WhatsAppService::sendText(false, '912345678', 'olá'));
        $this->assertNull(WhatsAppService::sendText(null, '912345678', 'olá'));
        $this->assertNull(WhatsAppService::sendText(true, 'sem número', 'olá'));
        Http::assertNothingSent();

        // And with everything satisfied, exactly one request leaves.
        $this->assertNotNull(WhatsAppService::sendText(true, '912345678', 'olá'));
        Http::assertSentCount(1);
    }
}
