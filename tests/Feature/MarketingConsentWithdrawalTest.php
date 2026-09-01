<?php

namespace Tests\Feature;

use App\Models\MarketingConsent;
use App\Models\User;
use App\Notifications\MarketingConsentConfirmationNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package FF — the read/withdrawal side of marketing_consents plus double opt-in
 * (LF-100096). #195 records consent; this proves it can now be confirmed,
 * honoured, and withdrawn, that an UNCONFIRMED consent never counts, and that
 * the endpoints resist the abuse the adversarial review of #209 proved.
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
        $this->assertNotEmpty($consent->unsubscribe_token, 'and a separate unsubscribe token');
        $this->assertNotSame($consent->token, $consent->unsubscribe_token, 'the two tokens are single-purpose');
        $this->assertNull($consent->confirmed_at, 'not confirmed until double opt-in');
        $this->assertFalse($consent->isActive());
        $this->assertTrue($consent->isPending());

        $this->assertFalse(MarketingConsent::hasActiveConsent('person@example.com'));
    }

    public function test_decline_never_gets_tokens_and_is_never_active(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'no@example.com', false);

        $this->assertNotNull($consent);
        $this->assertNull($consent->token);
        $this->assertNull($consent->unsubscribe_token);
        $this->assertFalse($consent->isActive());
        $this->assertFalse(MarketingConsent::hasActiveConsent('no@example.com'));
    }

    // ---- Confirm is GET-inert, POST-effecting (scanner-safe) ----

    public function test_confirm_get_is_inert_and_post_activates(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_FINANCING, 'yes@example.com', true);

        // A GET (what an email-link scanner does) must NOT spend the token.
        $this->get(route('marketing.confirm.show', ['token' => $consent->token]))
            ->assertStatus(200);
        $this->assertNull($consent->fresh()->confirmed_at, 'GET on confirm has no side effect');
        $this->assertFalse(MarketingConsent::hasActiveConsent('yes@example.com'));

        // The POST from the page button confirms and records the confirming client.
        $this->post(route('marketing.confirm', ['token' => $consent->token]))
            ->assertStatus(200);

        $fresh = $consent->fresh();
        $this->assertNotNull($fresh->confirmed_at);
        $this->assertNotNull($fresh->confirmed_ip, 'confirming IP captured at confirm time');
        $this->assertTrue($fresh->isActive());
        $this->assertTrue(MarketingConsent::hasActiveConsent('yes@example.com'));
    }

    public function test_confirm_landing_page_posts_with_csrf(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'form@example.com', true);

        $html = $this->get(route('marketing.confirm.show', ['token' => $consent->token]))->getContent();

        $this->assertStringContainsString('method="POST"', $html);
        $this->assertStringContainsString('_token', $html, 'CSRF field present in the confirm form');
        $this->assertStringContainsString('marketing/confirmar/' . $consent->token, $html);
    }

    public function test_confirm_with_unknown_token_is_404(): void
    {
        $this->post(route('marketing.confirm', ['token' => 'does-not-exist']))
            ->assertStatus(404);
    }

    public function test_expired_confirm_token_cannot_activate(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'old@example.com', true);
        // Age it past the TTL.
        $consent->forceFill([
            'consented_at' => now()->subDays(MarketingConsent::CONFIRM_TOKEN_TTL_DAYS + 1),
            'created_at' => now()->subDays(MarketingConsent::CONFIRM_TOKEN_TTL_DAYS + 1),
        ])->saveQuietly();

        $this->post(route('marketing.confirm', ['token' => $consent->token]))->assertStatus(410);
        $this->assertNull($consent->fresh()->confirmed_at);
    }

    /**
     * The TTL governs how long an UNCONFIRMED opt-in may still be confirmed. It
     * must not be read back onto one already confirmed: the anchor is the
     * opt-in date, so an active subscriber returning to the link in their old
     * email a month later would otherwise be told the link expired and that
     * they should subscribe again — telling a live subscriber they are not one.
     */
    public function test_an_already_confirmed_link_never_reads_as_expired(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'longtime@example.com', true);
        $consent->confirm();
        $consent->forceFill([
            'consented_at' => now()->subDays(MarketingConsent::CONFIRM_TOKEN_TTL_DAYS + 10),
            'created_at' => now()->subDays(MarketingConsent::CONFIRM_TOKEN_TTL_DAYS + 10),
        ])->saveQuietly();

        $this->assertTrue($consent->fresh()->isActive());

        $this->get(route('marketing.confirm.show', ['token' => $consent->token]))
            ->assertStatus(200)
            ->assertSee('longtime@example.com');

        $this->post(route('marketing.confirm', ['token' => $consent->token]))->assertStatus(200);
        $this->assertTrue(MarketingConsent::hasActiveConsent('longtime@example.com'));
    }

    // ---- Unsubscribe / withdrawal ----

    public function test_unsubscribe_get_is_inert_and_post_withdraws(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'live@example.com', true);
        $consent->confirm();
        $this->assertTrue(MarketingConsent::hasActiveConsent('live@example.com'));

        // GET shows the page, does not withdraw.
        $this->get(route('marketing.unsubscribe.show', ['token' => $consent->unsubscribe_token]))
            ->assertStatus(200);
        $this->assertTrue(MarketingConsent::hasActiveConsent('live@example.com'), 'GET on unsubscribe has no side effect');

        // POST withdraws.
        $this->post(route('marketing.unsubscribe', ['token' => $consent->unsubscribe_token]))
            ->assertStatus(200);
        $this->assertNotNull($consent->fresh()->withdrawn_at);
        $this->assertFalse(MarketingConsent::hasActiveConsent('live@example.com'));
    }

    public function test_unsubscribe_withdraws_every_consent_for_the_address(): void
    {
        $a = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'multi@example.com', true);
        $a->confirm();
        $b = MarketingConsent::record(MarketingConsent::SOURCE_FINANCING, 'multi@example.com', true);
        $b->confirm();

        $this->post(route('marketing.unsubscribe', ['token' => $a->unsubscribe_token]))->assertStatus(200);

        $this->assertNotNull($a->fresh()->withdrawn_at);
        $this->assertNotNull($b->fresh()->withdrawn_at);
        $this->assertFalse(MarketingConsent::hasActiveConsent('multi@example.com'));
    }

    /**
     * #195 keeps declines as the evidence that this address said no. An
     * unsubscribe must not stamp them: every status read tests withdrawn_at
     * first, so a stamped decline reports itself as «Retirado» — a withdrawal
     * of a consent that was never given — and drops out of the declined filter.
     */
    public function test_unsubscribe_leaves_a_decline_reading_as_declined(): void
    {
        $decline = MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'said.no@example.com', false);
        $optIn = MarketingConsent::record(MarketingConsent::SOURCE_FINANCING, 'said.no@example.com', true);
        $optIn->confirm();

        $affected = MarketingConsent::withdrawAll('said.no@example.com');

        $this->assertSame(1, $affected, 'Só o consentimento devia ter sido retirado, não a recusa.');
        $this->assertNull($decline->fresh()->withdrawn_at, 'Uma recusa nunca é "retirada".');
        $this->assertNotNull($optIn->fresh()->withdrawn_at);
        $this->assertFalse(MarketingConsent::hasActiveConsent('said.no@example.com'));
    }

    public function test_confirm_after_withdraw_does_not_reactivate(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'gone@example.com', true);
        MarketingConsent::withdrawAll('gone@example.com');

        $this->post(route('marketing.confirm', ['token' => $consent->token]))->assertStatus(410);
        $this->assertFalse(MarketingConsent::hasActiveConsent('gone@example.com'));
    }

    // ---- Anti-abuse: sends, dedupe, suppression, throttle ----

    public function test_confirmation_email_is_sent_on_a_fresh_optin(): void
    {
        $this->seed(EmailNotificationTypesSeeder::class);
        Notification::fake();

        MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'sent@example.com', true);

        Notification::assertSentOnDemand(
            MarketingConsentConfirmationNotification::class,
            fn ($n, $channels, $notifiable) => in_array('sent@example.com', (array) ($notifiable->routes['mail'] ?? []))
        );
    }

    public function test_repeat_submissions_do_not_re_blast_the_address(): void
    {
        $this->seed(EmailNotificationTypesSeeder::class);
        Notification::fake();

        // Ten submissions for one victim address.
        for ($i = 0; $i < 10; $i++) {
            MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'victim@example.com', true);
        }

        // Only the first turns into an email (cooldown collapses the rest).
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 1);
    }

    public function test_withdrawn_address_is_suppressed_from_new_confirmations(): void
    {
        $this->seed(EmailNotificationTypesSeeder::class);

        // A prior withdrawal for this address.
        $prior = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'quiet@example.com', true);
        MarketingConsent::withdrawAll('quiet@example.com');

        Notification::fake();
        MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'quiet@example.com', true);

        Notification::assertNothingSent();
        $this->assertTrue(MarketingConsent::isSuppressed('quiet@example.com'));
    }

    public function test_confirm_and_unsubscribe_are_throttled(): void
    {
        $consent = MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'rl@example.com', true);

        // 30/min keyed by token; the 31st in a window is rejected.
        $last = null;
        for ($i = 0; $i < 31; $i++) {
            $last = $this->get(route('marketing.confirm.show', ['token' => $consent->token]));
        }
        $last->assertStatus(429);
    }

    // ---- Admin view + admin withdrawal path ----

    public function test_admin_consents_view_visible_to_marketing_director(): void
    {
        MarketingConsent::record(MarketingConsent::SOURCE_SIMULATOR, 'shown@example.com', true);

        $md = User::factory()->create();
        $md->assignRole('MarketingDirector');

        $this->withoutVite();

        $this->actingAs($md)
            ->get(route('admin.marketing-consents.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/MarketingConsents')
                ->has('consents')
                ->has('stats')
                ->where('confirmationEmailEnabled', false));
    }

    public function test_admin_consents_view_forbidden_to_plain_user(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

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
