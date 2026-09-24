<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The WhatsApp webhook is the app's only unauthenticated write endpoint, and
 * both of its verbs do work before they can refuse: the POST HMACs the whole
 * request body to check Meta's signature, the GET compares a verify token.
 * Unthrottled, a stranger could pin a worker per request indefinitely, for
 * free, from anywhere.
 *
 * A throttled request answers 429, which is not a 2xx — Meta's own retry policy
 * redelivers it — so the ceiling costs no messages even if it is ever touched.
 *
 * The limiter is backed by the cache, which the array driver keeps for the
 * whole test process, so this class flushes it either side of itself rather
 * than leaving its own hits to count against a later test's budget.
 */
class WhatsAppWebhookThrottleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );
        Cache::flush();
        config(['services.whatsapp.verify_token' => 'test-verify-token']);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_the_verification_handshake_is_throttled(): void
    {
        $url = '/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=test-verify-token&hub_challenge=x';

        for ($i = 0; $i < 30; $i++) {
            $this->get($url)->assertOk();
        }

        $this->get($url)->assertStatus(429);
    }

    /**
     * Even a request that will be refused for a bad signature has to pass the
     * limiter first — that is the point, since hashing the body is the work an
     * attacker would be buying.
     */
    public function test_the_delivery_endpoint_is_throttled(): void
    {
        config(['services.whatsapp.app_secret' => 'test-app-secret']);

        $post = fn () => $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-HUB-SIGNATURE-256' => 'sha256=' . str_repeat('0', 64),
            'CONTENT_TYPE'             => 'application/json',
        ], '{}');

        for ($i = 0; $i < 300; $i++) {
            $post()->assertForbidden();
        }

        $post()->assertStatus(429);
    }
}
