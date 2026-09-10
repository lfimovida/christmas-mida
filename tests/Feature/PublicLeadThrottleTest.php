<?php

namespace Tests\Feature;

use App\Models\House;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * LF-100143 — POST /api/real-estate/leads is the public, unauthenticated beacon
 * fired from PropertyDetails.jsx. It writes a row per request and drops a card
 * on a consultant's board, so it must be rate-limited.
 *
 * What is pinned here is deliberately NOT a number of requests per minute on a
 * bare `throttle:N,1`. Without authentication, ThrottleRequests::
 * resolveRequestSignature() keys on sha1(domain|request->ip()) — and until
 * LF-1129 (#241) lands, request->ip() is Traefik's container IP for EVERY
 * visitor (AppServiceProvider calls Request::setTrustedProxies(['*']), which
 * Symfony reads as a literal IP/CIDR rather than a wildcard, so
 * X-Forwarded-For is ignored and no TrustProxies middleware re-derives it).
 * A tight "per IP" bucket is therefore one global bucket: a bare throttle:20,1
 * would be 20 requests/minute for the whole planet, drainable by anyone who
 * fetches a CSRF token and sends 21 requests a minute — trading a dirty CRM
 * (visible, recoverable) for silently lost leads (invisible, revenue-affecting).
 *
 * So the route carries the named limiter `public-real-estate-lead` (session
 * 10/min + IP 300/min + global 600/min), the same shape as the two public
 * simulation surfaces in #246. These tests pin the registration and the slack
 * ceiling, not a specific per-IP number that a future change should feel free
 * to move.
 */
class PublicLeadThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The throttle counters live in the cache, and the array store can
        // survive between tests in the same process.
        Cache::flush();
    }

    private function house(array $overrides = []): House
    {
        return House::create(array_merge([
            'title'         => 'T2 em Tomar',
            'listing_type'  => 'buy',
            'location'      => 'Centro',
            'city'          => 'Tomar',
            'property_type' => 'apartamento',
            'price'         => 150000,
            'bedrooms'      => 2,
            'bathrooms'     => 1,
            'area'          => 90,
            'is_active'     => true,
        ], $overrides));
    }

    /**
     * On main this route was registered twice (routes/web.php L67 and L689).
     * Laravel keeps the LAST registration, so the bottom one silently won and,
     * both being bare, the endpoint had no rate limit at all. Pin both facts:
     * one registration, and it carries the named limiter.
     */
    public function test_the_public_lead_route_is_registered_once_and_throttled(): void
    {
        $matches = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => $route->uri() === 'api/real-estate/leads'
                && in_array('POST', $route->methods(), true));

        $this->assertCount(1, $matches, 'POST /api/real-estate/leads must be registered exactly once');

        $this->assertContains(
            'throttle:public-real-estate-lead',
            $matches->first()->gatherMiddleware(),
            'the public lead endpoint must carry the named rate limiter'
        );
    }

    public function test_public_lead_capture_is_throttled(): void
    {
        $house = $this->house(['agent_id' => null]);

        // Feature-test requests do not carry the session cookie forward, so
        // each call lands in a fresh session bucket and the 10/min per-session
        // limit never fires here. What this pins is the deliberately slack
        // hammer bucket (300/min), which is the ceiling a scripted flood
        // actually meets today — while request->ip() is Traefik's container IP
        // for every visitor, that IP bucket IS the global one (see the
        // LF-100143 note in AppServiceProvider for why it is slack on purpose).
        for ($i = 0; $i < 300; $i++) {
            $this->postJson('/api/real-estate/leads', ['house_id' => $house->id])->assertCreated();
        }

        $this->postJson('/api/real-estate/leads', ['house_id' => $house->id])->assertStatus(429);
    }
}
