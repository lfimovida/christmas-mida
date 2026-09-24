<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The request we would put on the wire to Meta (LF-152 Phase 1).
 *
 * There is no Meta test number and no credentials in any environment, so this
 * integration has never been executed against the real API. What CAN be pinned
 * without credentials is the contract: the exact URL, the exact auth header and
 * the exact JSON body, checked field by field against Meta's Cloud API
 * reference for POST /{phone-number-id}/messages. A wrong key here is the class
 * of bug that only surfaces on the very first live send.
 *
 * References (Meta, WhatsApp Cloud API):
 *   - Messages reference: messaging_product, recipient_type, to, type are the
 *     base body parameters; template carries name, language.code and components.
 *   - Phone number formats: "Plus signs (+), hyphens (-), parenthesis and
 *     spaces are supported in send message requests", and omitting the plus
 *     sign may cause Meta to prepend the BUSINESS's country code — so E.164
 *     with the leading "+" is the correct, documented, safe form.
 *
 * Every value that could be hardcoded by accident (API version, phone number
 * id, token, template name, locale) is set here to a NON-default value, so a
 * test passing proves the value really travelled from config.
 */
class WhatsAppOutboundContractTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_NUMBER_ID = '109876543210987';
    private const TOKEN = 'EAAtest-access-token';

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        // Any request that is NOT faked blows up instead of leaving the box.
        Http::preventStrayRequests();

        config([
            'services.whatsapp.phone_number_id' => self::PHONE_NUMBER_ID,
            'services.whatsapp.token'           => self::TOKEN,
            // Deliberately not the v21.0 fallback baked into the service.
            'services.whatsapp.api_version'     => 'v23.0',
            'services.whatsapp.language'        => 'pt_PT',
            'services.whatsapp.templates'       => [
                'rgpd_consent_request'      => 'lf_rgpd_consentimento_pt',
                'funding_documents_request' => 'lf_documentos_pedido_pt',
            ],
        ]);
    }

    /** A notification type routed through WhatsApp by the admin toggle. */
    private function routeThroughWhatsApp(string $typeKey, string $channel = 'both'): void
    {
        $type = EmailNotificationType::create([
            'key'         => $typeKey,
            'name'        => $typeKey,
            'description' => 'fixture',
            'category'    => 'credit',
            'is_active'   => true,
        ]);

        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled'                 => true,
            'channel'                    => $channel,
            'recipient_type'             => 'roles',
        ]);
    }

    private function fakeAccepted(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts'          => [['input' => '+351912345678', 'wa_id' => '351912345678']],
                'messages'          => [['id' => 'wamid.HBgLMzUxOTEyMzQ1Njc4']],
            ], 200),
        ]);
    }

    /** The single request the fake captured, decoded. */
    private function sentRequest(): Request
    {
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded, 'Expected exactly one call to Meta.');

        return $recorded[0][0];
    }

    // -----------------------------------------------------------------
    // Endpoint + transport
    // -----------------------------------------------------------------

    public function test_the_endpoint_is_built_from_the_configured_api_version_and_phone_number_id(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType('rgpd_consent_request', true, '912345678', ['Ana']);

        $request = $this->sentRequest();

        $this->assertSame('POST', $request->method());
        $this->assertSame(
            'https://graph.facebook.com/v23.0/' . self::PHONE_NUMBER_ID . '/messages',
            $request->url()
        );
    }

    public function test_the_access_token_travels_as_a_bearer_authorization_header(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType('rgpd_consent_request', true, '912345678', ['Ana']);

        $request = $this->sentRequest();

        $this->assertSame(['Bearer ' . self::TOKEN], $request->header('Authorization'));
        $this->assertStringStartsWith('application/json', $request->header('Content-Type')[0] ?? '');
        // The token must never leak into the URL or the body.
        $this->assertStringNotContainsString(self::TOKEN, $request->url());
        $this->assertStringNotContainsString(self::TOKEN, $request->body());
    }

    // -----------------------------------------------------------------
    // Body — field by field
    // -----------------------------------------------------------------

    public function test_the_body_is_exactly_metas_documented_template_envelope(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType(
            'rgpd_consent_request',
            true,
            '+351 912 345 678',
            ['Ana Ferreira', 'Rui Consultor', 'https://lfimovida.pt/rgpd/tok123']
        );

        $body = $this->sentRequest()->data();

        // No stray or misspelled top-level keys — this is the assertion that
        // catches "recipientType", "messagingProduct", "phone" and friends.
        $this->assertSame(
            ['messaging_product', 'recipient_type', 'template', 'to', 'type'],
            collect(array_keys($body))->sort()->values()->all()
        );

        $this->assertSame('whatsapp', $body['messaging_product']);
        $this->assertSame('individual', $body['recipient_type']);
        $this->assertSame('template', $body['type']);

        // The template object: name from the config map, locale from config.
        $this->assertSame(
            ['components', 'language', 'name'],
            collect(array_keys($body['template']))->sort()->values()->all()
        );
        $this->assertSame('lf_rgpd_consentimento_pt', $body['template']['name']);
        $this->assertSame(['code' => 'pt_PT'], $body['template']['language']);
    }

    public function test_the_recipient_is_e164_with_the_leading_plus_meta_recommends(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        // Free-text as the wizard collects it — spaces, dots, dashes, "00".
        WhatsAppService::sendTemplateForType('rgpd_consent_request', true, '00351 912.345-678', ['Ana']);

        $to = $this->sentRequest()->data()['to'];

        $this->assertSame('+351912345678', $to);
        // E.164 shape: a plus, then digits only, 8–15 of them.
        $this->assertMatchesRegularExpression('/^\+[1-9]\d{7,14}$/', $to);
    }

    public function test_the_template_name_is_resolved_through_the_config_map_not_the_type_key(): void
    {
        $this->routeThroughWhatsApp('funding_documents_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType('funding_documents_request', true, '912345678', ['Ana']);

        $body = $this->sentRequest()->data();

        $this->assertSame('lf_documentos_pedido_pt', $body['template']['name']);
        $this->assertNotSame('funding_documents_request', $body['template']['name']);
    }

    public function test_the_locale_is_the_configured_one_and_a_change_is_carried_through(): void
    {
        config(['services.whatsapp.language' => 'pt_BR']);
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType('rgpd_consent_request', true, '912345678', ['Ana']);

        $this->assertSame('pt_BR', $this->sentRequest()->data()['template']['language']['code']);
    }

    // -----------------------------------------------------------------
    // components[] — count, order and shape
    // -----------------------------------------------------------------

    public function test_body_parameters_keep_their_count_and_their_order(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType(
            'rgpd_consent_request',
            true,
            '912345678',
            ['{{1}} nome', '{{2}} consultor', '{{3}} https://exemplo.pt/rgpd/abc']
        );

        $components = $this->sentRequest()->data()['template']['components'];

        // Exactly one component, of type "body".
        $this->assertCount(1, $components);
        $this->assertSame('body', $components[0]['type']);
        $this->assertSame(['parameters', 'type'], collect(array_keys($components[0]))->sort()->values()->all());

        // Meta substitutes {{1}}, {{2}}, {{3}} positionally — order IS the contract.
        $this->assertSame([
            ['type' => 'text', 'text' => '{{1}} nome'],
            ['type' => 'text', 'text' => '{{2}} consultor'],
            ['type' => 'text', 'text' => '{{3}} https://exemplo.pt/rgpd/abc'],
        ], $components[0]['parameters']);
    }

    public function test_parameters_are_stringified_so_no_number_or_bool_reaches_meta_as_json_scalar(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType('rgpd_consent_request', true, '912345678', ['Ana', 12345, 9.5]);

        $parameters = $this->sentRequest()->data()['template']['components'][0]['parameters'];

        foreach ($parameters as $parameter) {
            $this->assertIsString($parameter['text']);
            $this->assertSame('text', $parameter['type']);
        }
        $this->assertSame('12345', $parameters[1]['text']);
        $this->assertSame('9.5', $parameters[2]['text']);
    }

    /**
     * An associative or gappy params array must still produce a JSON ARRAY.
     * json_encode turns a non-sequential PHP array into an object, and Meta
     * rejects `"parameters": {"0": ...}` — the array_values() in the service is
     * load-bearing, not cosmetic.
     */
    public function test_parameters_serialise_as_a_json_array_even_from_a_keyed_php_array(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType(
            'rgpd_consent_request',
            true,
            '912345678',
            ['nome' => 'Ana', 'consultor' => 'Rui', 'url' => 'https://exemplo.pt']
        );

        $raw = $this->sentRequest()->body();

        $this->assertStringContainsString('"parameters":[', $raw);
        $this->assertStringNotContainsString('"parameters":{', $raw);
        $this->assertSame(
            ['Ana', 'Rui', 'https://exemplo.pt'],
            array_column($this->sentRequest()->data()['template']['components'][0]['parameters'], 'text')
        );
    }

    /**
     * A template with no variables must NOT carry an empty components array —
     * Meta rejects a components entry that does not match the approved template.
     */
    public function test_a_template_without_variables_sends_no_components_key_at_all(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType('rgpd_consent_request', true, '912345678', []);

        $body = $this->sentRequest()->data();

        $this->assertArrayNotHasKey('components', $body['template']);
        $this->assertSame(
            ['language', 'name'],
            collect(array_keys($body['template']))->sort()->values()->all()
        );
    }

    /**
     * The whole body must survive a JSON round-trip unchanged: accented PT text
     * has to reach Meta as UTF-8, not as \u-escaped mojibake or worse.
     */
    public function test_accented_portuguese_text_survives_as_utf8(): void
    {
        $this->routeThroughWhatsApp('rgpd_consent_request');
        $this->fakeAccepted();

        WhatsAppService::sendTemplateForType(
            'rgpd_consent_request',
            true,
            '912345678',
            ['João Gonçalves', 'Habitação — 2.ª via']
        );

        $parameters = $this->sentRequest()->data()['template']['components'][0]['parameters'];

        $this->assertSame('João Gonçalves', $parameters[0]['text']);
        $this->assertSame('Habitação — 2.ª via', $parameters[1]['text']);
    }
}
