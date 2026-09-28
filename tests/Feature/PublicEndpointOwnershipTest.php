<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\House;
use App\Models\RealEstateLead;
use App\Models\Simulation;
use App\Models\User;
use App\Notifications\LeadWantsContactNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * LF-100143 — the three unauthenticated public endpoints that trusted whatever
 * the caller sent. Everything here goes through the real HTTP routes, because
 * in all three cases the bug was at the route/controller boundary, not in the
 * services underneath.
 *
 *  ① POST publico/simulacoes/{token}/atualizar-contacto — used to take the row
 *    id and check nothing at all, so ids could be walked to forge staff lead
 *    alerts.
 *  ② POST publico/simulacoes — used to return raw models, handing out
 *    public_token, form_data and api_response to an anonymous caller.
 *  ③ POST /api/real-estate/leads — used to accept a client-supplied agent_id.
 */
class PublicEndpointOwnershipTest extends TestCase
{
    use RefreshDatabase;

    /** Mirrors SimulateController::LOOKUP_GRANT_SESSION_KEY. */
    private const GRANT_KEY = 'public_simulation_lookup_grants';

    protected function setUp(): void
    {
        parent::setUp();

        // The throttles added by this change live in the cache, and the array
        // store survives between tests in the same process.
        Cache::flush();
    }

    private function simulation(array $overrides = []): Simulation
    {
        return Simulation::create(array_merge([
            'simulation_type' => 'vp',
            'is_public'       => true,
            'email'           => 'cliente@example.test',
            'phone'           => '912345678',
            'form_data'       => [
                'policyHolderNIF' => '123456789',
                'birthDate'       => '1980-01-01',
                'profession'      => 'Enfermeiro',
                'healthAnswers'   => ['fumador' => true],
            ],
            'api_response'       => ['premioTotalAnual' => '250.00'],
            'premium_total'      => 250.00,
            'premium_fractioned' => 20.83,
            'wants_contact'      => false,
        ], $overrides));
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

    /** Enable lead_wants_contact so there is a real recipient to notify. */
    private function enableLeadWantsContact(): void
    {
        $type = EmailNotificationType::create([
            'key'         => 'lead_wants_contact',
            'name'        => 'Lead Quer Ser Contactado',
            'description' => 'Teste',
            'category'    => 'leads',
            'is_active'   => true,
        ]);

        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled'                 => true,
            'recipient_type'             => 'emails',
            'recipient_roles'            => [],
            'recipient_emails'           => ['marketing@lfimovida.test'],
        ]);
    }

    // ---------------------------------------------------------------------
    // ① Ownership on the contact-preference endpoint
    // ---------------------------------------------------------------------

    public function test_contact_preference_cannot_be_flipped_without_the_token(): void
    {
        Mail::fake();
        Notification::fake();
        $this->enableLeadWantsContact();

        $simulation = $this->simulation();

        // The old exploit, verbatim: walk the row id. It used to answer 200,
        // flip wants_contact and fire the staff email.
        $this->postJson('/publico/simulacoes/' . $simulation->id . '/atualizar-contacto', [
            'wants_contact' => true,
        ])->assertNotFound();

        // A guessed token resolves nothing either.
        $this->postJson('/publico/simulacoes/nao-e-um-token-valido/atualizar-contacto', [
            'wants_contact' => true,
        ])->assertNotFound();

        $this->assertFalse((bool) $simulation->fresh()->wants_contact);
        Notification::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_contact_preference_works_with_a_valid_token(): void
    {
        Notification::fake();
        $this->enableLeadWantsContact();

        $simulation = $this->simulation();
        $this->assertNotNull($simulation->public_token, 'a public simulation must be issued a token');

        $this->postJson('/publico/simulacoes/' . $simulation->public_token . '/atualizar-contacto', [
            'wants_contact' => true,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertTrue((bool) $simulation->fresh()->wants_contact);
        Notification::assertSentTimes(LeadWantsContactNotification::class, 1);
    }

    public function test_contact_preference_rejects_the_token_of_a_non_public_simulation(): void
    {
        Notification::fake();
        $this->enableLeadWantsContact();

        $simulation = $this->simulation([
            'is_public'    => false,
            'public_token' => 'token-de-uma-simulacao-privada',
        ]);

        $this->postJson('/publico/simulacoes/' . $simulation->public_token . '/atualizar-contacto', [
            'wants_contact' => true,
        ])->assertNotFound();

        $this->assertFalse((bool) $simulation->fresh()->wants_contact);
        Notification::assertNothingSent();
    }

    // ---------------------------------------------------------------------
    // ② The lookup must not hand out the credential or the PII
    // ---------------------------------------------------------------------

    public function test_public_lookup_never_returns_token_form_data_or_api_response(): void
    {
        $simulation = $this->simulation();

        $response = $this->postJson('/publico/simulacoes', ['phone' => '912345678'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $body = $response->getContent();

        $this->assertStringNotContainsString('public_token', $body);
        $this->assertStringNotContainsString($simulation->public_token, $body);
        $this->assertStringNotContainsString('form_data', $body);
        $this->assertStringNotContainsString('api_response', $body);
        // The PII that used to ride along inside form_data.
        $this->assertStringNotContainsString('123456789', $body);
        $this->assertStringNotContainsString('Enfermeiro', $body);
        // The lookup key itself is not echoed back either.
        $this->assertStringNotContainsString('cliente@example.test', $body);

        // ...and the listing still gets everything it renders.
        $response->assertJsonCount(1, 'simulations');
        $row = $response->json('simulations.0');
        $this->assertSame(
            ['created_at', 'id', 'premium_fractioned', 'simulation_type'],
            collect(array_keys($row))->sort()->values()->all()
        );
        $this->assertSame($simulation->id, $row['id']);
        $this->assertSame('vp', $row['simulation_type']);
        $this->assertNotNull($row['created_at']);
        $this->assertNotNull($row['premium_fractioned']);
    }

    public function test_public_lookup_still_excludes_non_public_simulations(): void
    {
        $this->simulation(['is_public' => false]);

        $this->postJson('/publico/simulacoes', ['phone' => '912345678'])
            ->assertOk()
            ->assertJsonCount(0, 'simulations');
    }

    public function test_public_lookup_grants_this_session_access_to_what_it_found(): void
    {
        $simulation = $this->simulation();

        $this->postJson('/publico/simulacoes', ['phone' => '912345678'])
            ->assertOk()
            ->assertSessionHas(self::GRANT_KEY, [$simulation->id]);
    }

    public function test_detail_page_from_the_lookup_requires_that_sessions_grant(): void
    {
        $simulation = $this->simulation();

        // Cold session: never ran the lookup, so no grant — and no way to reach
        // the record by walking ids.
        $this->get('/publico/simulacoes/consulta/' . $simulation->id)->assertNotFound();

        // With the grant the lookup writes, the same session may open it.
        $this->withSession([self::GRANT_KEY => [$simulation->id]])
            ->get('/publico/simulacoes/consulta/' . $simulation->id)
            ->assertOk();
    }

    public function test_a_grant_does_not_reach_someone_elses_simulation(): void
    {
        $mine     = $this->simulation();
        $somebody = $this->simulation(['email' => 'outro@example.test', 'phone' => '913333333']);

        $this->withSession([self::GRANT_KEY => [$mine->id]])
            ->get('/publico/simulacoes/consulta/' . $somebody->id)
            ->assertNotFound();
    }

    public function test_public_lookup_is_throttled(): void
    {
        $this->simulation();

        // Feature-test requests do not carry a session cookie forward, so every
        // call lands in a fresh session bucket and the 10/min session limit
        // never fires here. What this pins down is the deliberately slack
        // hammer bucket (300/min): request->ip() is the Traefik container IP
        // for every visitor (see the LF-100138 note in AppServiceProvider), so
        // this is the ceiling a scripted enumeration actually meets today.
        for ($i = 0; $i < 300; $i++) {
            $this->postJson('/publico/simulacoes', ['phone' => '912345678'])->assertOk();
        }

        $this->postJson('/publico/simulacoes', ['phone' => '912345678'])->assertStatus(429);
    }

    // ---------------------------------------------------------------------
    // ③ agent_id is derived server-side, never taken from the caller
    // ---------------------------------------------------------------------

    public function test_supplied_agent_id_is_ignored_and_the_houses_agent_wins(): void
    {
        $realAgent   = User::factory()->create();
        $victimAgent = User::factory()->create();

        $house = $this->house(['agent_id' => $realAgent->id]);

        $this->postJson('/api/real-estate/leads', [
            'house_id' => $house->id,
            'agent_id' => $victimAgent->id,
            'source'   => 'whatsapp_contact',
        ])->assertCreated()->assertJson(['success' => true]);

        $lead = RealEstateLead::sole();
        $this->assertSame($realAgent->id, $lead->agent_id, 'the agent must come from the house');
        $this->assertNotSame($victimAgent->id, $lead->agent_id, 'the client-supplied agent must be ignored');
    }

    public function test_house_without_an_agent_yields_an_unassigned_lead(): void
    {
        $victimAgent = User::factory()->create();

        $house = $this->house(['agent_id' => null]);

        $this->postJson('/api/real-estate/leads', [
            'house_id' => $house->id,
            'agent_id' => $victimAgent->id,
        ])->assertCreated();

        $this->assertNull(RealEstateLead::sole()->agent_id);
    }

    // ---------------------------------------------------------------------
    // ③b the lead beacon is registered ONCE and is throttled
    // ---------------------------------------------------------------------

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

        // Same shape as the lookup test above: feature-test requests do not
        // carry the session cookie forward, so each call lands in a fresh
        // session bucket and the 10/min per-session limit never fires here.
        // What this pins is the deliberately slack hammer bucket (300/min),
        // which is the ceiling a scripted flood actually meets today — while
        // request->ip() is Traefik's container IP for every visitor, that IP
        // bucket IS the global one (see the LF-100143 note in
        // AppServiceProvider for why it is slack on purpose).
        for ($i = 0; $i < 300; $i++) {
            $this->postJson('/api/real-estate/leads', ['house_id' => $house->id])->assertCreated();
        }

        $this->postJson('/api/real-estate/leads', ['house_id' => $house->id])->assertStatus(429);
    }
}
