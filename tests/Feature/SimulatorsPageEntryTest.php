<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-100246 — the homepage «Simular» button is the single simulation entry: it
 * always opens the Simuladores page (insurance + credit). The Real Vida agent
 * portal the button used to redirect to (setting `homepage_simulate_url_normal`,
 * set to the portal on dev) is offered on that page as a fallback link, and
 * credit-only users only get the credit section.
 */
class SimulatorsPageEntryTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = 'https://online.realvidaseguros.pt/AreaReservada/Login/defaultAgente.aspx';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        GeneralSetting::updateOrCreate(
            ['key' => 'homepage_simulate_url_normal'],
            ['value' => self::PORTAL, 'type' => 'string']
        );
    }

    public function test_an_insurance_user_gets_the_real_vida_portal_as_a_fallback(): void
    {
        $user = User::factory()->create(['can_access_insurance' => true]);

        $this->actingAs($user)->get(route('simulate'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Simulate/Index')
                ->where('canAccessInsurance', true)
                ->where('realVidaPortalUrl', self::PORTAL)
            );
    }

    public function test_a_credit_only_user_gets_neither_insurance_nor_the_portal(): void
    {
        $user = User::factory()->create(['can_access_insurance' => false]);

        $this->actingAs($user)->get(route('simulate'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canAccessInsurance', false)
                ->where('realVidaPortalUrl', null)
            );

        // What the page hides is what the server refuses — and the credit
        // simulator the page still offers opens.
        $this->actingAs($user)->get(route('simulate.vh'))->assertNotFound();
        $this->actingAs($user)->get(route('credit-simulator.internal'))->assertOk();
    }

    public function test_a_guest_never_gets_the_agent_portal(): void
    {
        $this->get(route('simulate'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('realVidaPortalUrl', null));
    }

    /**
     * The setting's factory value is a route name ("simulate"): there is no
     * portal to offer. Anything that is not an http(s) address never becomes a
     * link either.
     */
    public function test_only_an_external_http_address_becomes_the_fallback_link(): void
    {
        $user = User::factory()->create(['can_access_insurance' => true]);

        foreach (['simulate', '', 'javascript:alert(1)', '//evil.example', 'ftp://example.com/x'] as $value) {
            GeneralSetting::setValue('homepage_simulate_url_normal', $value);

            $this->actingAs($user)->get(route('simulate'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('realVidaPortalUrl', null));
        }

        GeneralSetting::setValue('homepage_simulate_url_normal', '  http://portal.example.com/login  ');
        $this->actingAs($user)->get(route('simulate'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('realVidaPortalUrl', 'http://portal.example.com/login'));
    }

    /** The homepage no longer ships the redirect setting — «Simular» has one destination. */
    public function test_the_homepage_no_longer_carries_the_simulate_redirect(): void
    {
        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole(\Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Consultant', 'guard_name' => 'web']));

        $this->actingAs($user)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('homepageSimulateUrlNormal')
                ->missing('homepageSimulateUrlGod')
            );
    }
}
