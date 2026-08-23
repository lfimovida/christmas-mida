<?php

namespace Tests\Feature;

use App\Models\MarketingConsent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package FF — the read/withdrawal side of marketing_consents plus double opt-in
 * (LF-100096). #195 records consent; this proves it can now be confirmed,
 * honoured, and withdrawn, and that an UNCONFIRMED consent never counts.
 */
class MarketingConsentWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    // ---- Double opt-in: an unconfirmed consent does not count ----

    public function test_recorded_optin_starts_pending_and_is_not_active(): void
    {
        $consent = MarketingConsent::record(
            MarketingConsent::SOURCE_SIMULATOR,
            'Person@Example.com',
            true
        );

        $this->assertNotNull($consent);
        $this->assertNotEmpty($consent->token, 'a pending opt-in gets a confirmation token');
        $this->assertNull($consent->confirmed_at, 'not confirmed until double opt-in');
        $this->assertFalse($consent->isActive());
        $this->assertTrue($consent->isPending());

        // The gate the first marketing send has to pass: unconfirmed = not sendable.
        $this->assertFalse(MarketingConsent::hasActiveConsent('person@example.com'));
    }

    public function test_decline_never_gets_a_token_and_is_never_active(): void
    {
        $consent = MarketingConsent::record(
            MarketingConsent::SOURCE_CONTACT,
            'no@example.com',
            false
        );

        $this->assertNotNull($consent);
        $this->assertNull($consent->token);
        $this->assertFalse($consent->isActive());
        $this->assertFalse(MarketingConsent::hasActiveConsent('no@example.com'));
    }

    // ---- Confirmation activates ----

    public function test_confirm_link_activates_the_consent(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_FINANCING, 'yes@example.com', true);
        $this->assertFalse(MarketingConsent::hasActiveConsent('yes@example.com'));

        $response = $this->get(route('marketing.confirm', ['token' => $consent->token]));
        $response->assertStatus(200);

        $consent->refresh();
        $this->assertNotNull($consent->confirmed_at);
        $this->assertTrue($consent->isActive());
        $this->assertTrue(MarketingConsent::hasActiveConsent('yes@example.com'));
    }

    public function test_confirm_with_unknown_token_is_404(): void
    {
        $this->get(route('marketing.confirm', ['token' => 'does-not-exist']))
            ->assertStatus(404);
    }

    // ---- Unsubscribe / withdrawal ----

    public function test_unsubscribe_link_withdraws_and_stops_future_sends(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'live@example.com', true);
        $consent->confirm();
        $this->assertTrue(MarketingConsent::hasActiveConsent('live@example.com'));

        $response = $this->get(route('marketing.unsubscribe', ['token' => $consent->token]));
        $response->assertStatus(200);

        $consent->refresh();
        $this->assertNotNull($consent->withdrawn_at);
        $this->assertFalse($consent->isActive());
        $this->assertFalse(MarketingConsent::hasActiveConsent('live@example.com'));
    }

    public function test_unsubscribe_withdraws_every_consent_for_the_address(): void
    {
        // Same person, two different forms, both active.
        $a = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'multi@example.com', true);
        $a->confirm();
        $b = MarketingConsent::record(MarketingConsent::SOURCE_FINANCING, 'multi@example.com', true);
        $b->confirm();

        // Unsubscribing via ONE token clears the whole address.
        $this->get(route('marketing.unsubscribe', ['token' => $a->token]))->assertStatus(200);

        $this->assertNotNull($a->fresh()->withdrawn_at);
        $this->assertNotNull($b->fresh()->withdrawn_at);
        $this->assertFalse(MarketingConsent::hasActiveConsent('multi@example.com'));
    }

    public function test_confirm_after_withdraw_does_not_reactivate(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'gone@example.com', true);
        MarketingConsent::withdrawAll('gone@example.com');

        $this->get(route('marketing.confirm', ['token' => $consent->token]))
            ->assertStatus(410);

        $this->assertFalse(MarketingConsent::hasActiveConsent('gone@example.com'));
    }

    // ---- Admin view + admin withdrawal path ----

    public function test_admin_consents_view_visible_to_marketing_director(): void
    {
        MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'shown@example.com', true);

        $md = User::factory()->create();
        $md->assignRole('MarketingDirector');

        // Stub Vite: the frontend isn't built in the test env, so without this the
        // Inertia root blade throws "Vite manifest not found".
        $this->withoutVite();

        $this->actingAs($md)
            ->get(route('admin.marketing-consents.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/MarketingConsents')
                ->has('consents')
                ->has('stats'));
    }

    public function test_admin_consents_view_forbidden_to_plain_user(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        // EmailSettingsAccess redirects unauthorised users away.
        $this->actingAs($user)
            ->get(route('admin.marketing-consents.index'))
            ->assertRedirect();
    }

    public function test_admin_can_withdraw_a_consent(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_FINANCING, 'admin-drop@example.com', true);
        $consent->confirm();
        $this->assertTrue(MarketingConsent::hasActiveConsent('admin-drop@example.com'));

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)
            ->post(route('admin.marketing-consents.withdraw', $consent->id))
            ->assertRedirect();

        $this->assertFalse(MarketingConsent::hasActiveConsent('admin-drop@example.com'));
    }
}
