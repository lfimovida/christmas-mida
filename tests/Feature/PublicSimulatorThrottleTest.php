<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100138 — the public simulator surfaces used to key their tight bucket on
 * the SESSION id. A client that drops cookies gets a fresh session (and so a
 * fresh bucket) on every request, so a cookieless bot only ever met the slack
 * 300/min per-IP ceiling — and every credit-simulator submission can open up
 * to four synchronous SOAP calls in a PHP worker.
 *
 * Since LF-1129 (#241) request->ip() is the real client, so the per-client
 * bucket now falls back to the IP whenever the request did not bring its
 * session cookie, and the per-IP ceiling is the main control.
 *
 * Feature-test requests carry no session cookie unless one is set by hand, so
 * a plain loop here IS the cookieless bot.
 */
class PublicSimulatorThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Throttle counters live in the cache, which can survive between tests.
        Cache::flush();
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    /** A browser that already loaded a page: it sends back its session cookie. */
    private function withSessionCookie(string $id): static
    {
        return $this->withCookie(config('session.cookie'), $id);
    }

    public function test_cookieless_submissions_from_one_ip_are_throttled_at_the_client_bucket(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertNotSame(429, $this->fromIp('203.0.113.10')->post('/simular-credito', [])->status(), "request {$i}");
        }

        $this->fromIp('203.0.113.10')->post('/simular-credito', [])->assertStatus(429);
    }

    public function test_cookieless_bot_on_one_ip_does_not_throttle_another_ip(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->fromIp('203.0.113.10')->post('/simular-credito', []);
        }
        $this->fromIp('203.0.113.10')->post('/simular-credito', [])->assertStatus(429);

        $this->assertNotSame(429, $this->fromIp('198.51.100.20')->post('/simular-credito', [])->status());
    }

    public function test_people_behind_one_office_ip_each_keep_their_own_bucket_up_to_the_ip_ceiling(): void
    {
        // Three browsers behind the same NAT, ten submissions each: thirty in a
        // minute from one IP, none of them refused.
        foreach (range(1, 3) as $person) {
            $session = Str::random(40);
            for ($i = 0; $i < 10; $i++) {
                $status = $this->fromIp('203.0.113.30')->withSessionCookie($session)->post('/simular-credito', [])->status();
                $this->assertNotSame(429, $status, "person {$person}, request {$i}");
            }
        }

        // The 31st from that IP meets the per-IP ceiling, whatever its session.
        $this->fromIp('203.0.113.30')->withSessionCookie(Str::random(40))->post('/simular-credito', [])->assertStatus(429);
    }

    public function test_a_cookieless_bot_does_not_eat_the_bucket_of_a_browser_on_the_same_ip(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->fromIp('203.0.113.40')->post('/simular-credito', []);
        }
        $this->fromIp('203.0.113.40')->post('/simular-credito', [])->assertStatus(429);

        $this->assertNotSame(
            429,
            $this->fromIp('203.0.113.40')->withSessionCookie(Str::random(40))->post('/simular-credito', [])->status()
        );
    }

    public function test_the_contact_step_and_the_public_lookup_are_keyed_the_same_way(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->fromIp('203.0.113.50')->post('/simular-credito/contacto', []);
            $this->fromIp('203.0.113.50')->postJson('/publico/simulacoes', []);
        }

        // The contact step shares the submission bucket (ten above already).
        $this->fromIp('203.0.113.50')->post('/simular-credito/contacto', [])->assertStatus(429);
        $this->fromIp('203.0.113.50')->postJson('/publico/simulacoes', [])->assertStatus(429);
        $this->assertNotSame(429, $this->fromIp('198.51.100.50')->postJson('/publico/simulacoes', [])->status());
    }
}
