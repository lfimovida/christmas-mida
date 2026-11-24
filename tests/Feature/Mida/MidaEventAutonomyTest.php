<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Support\MidaEventMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1737 — the dinner runs with nobody from us there (André 24/11: «I won't be
 * there, needs to be autonomous»): the mode turns itself on and off with a time
 * window, and the event account is entered through a signed link, no password.
 */
class MidaEventAutonomyTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT_EMAIL = 'evento-natal@synthetic.test';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (['CEO', 'Consultant', 'Inactive'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        config([
            'app.timezone' => 'Europe/Lisbon',
            'services.mida.enabled' => true,
            'services.mida.event_mode_enabled' => true,
            'services.mida.event_accounts' => self::EVENT_EMAIL,
            'services.mida.event_from' => '2026-11-26 12:00',
            'services.mida.event_until' => '2026-11-27',
            'services.mida.event_link_nonce' => 'n1',
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $lisbon): void
    {
        $now = CarbonImmutable::parse($lisbon, 'Europe/Lisbon');
        CarbonImmutable::setTestNow($now);
        \Illuminate\Support\Carbon::setTestNow($now);
    }

    private function account(string $role = 'Consultant', string $email = self::EVENT_EMAIL): User
    {
        $user = User::factory()->create(['email' => $email, 'email_verified_at' => now(), 'can_access_insurance' => true,
            'name' => $role === 'Consultant' ? MidaEventMode::ACCOUNT_NAME : 'Pessoa Real']);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function link(): string
    {
        Artisan::call('mida:event-link');
        preg_match('#https?://\S+#', Artisan::output(), $m);
        $this->assertNotEmpty($m, Artisan::output());

        return parse_url($m[0], PHP_URL_PATH).'?'.parse_url($m[0], PHP_URL_QUERY);
    }

    // ------------------------------------------------------------ window --

    public function test_the_window_opens_and_closes_by_itself_in_lisbon_time(): void
    {
        $this->assertFalse(MidaEventMode::enabled(CarbonImmutable::parse('2026-11-26 11:59', 'Europe/Lisbon')), 'before FROM');
        $this->assertTrue(MidaEventMode::enabled(CarbonImmutable::parse('2026-11-26 12:00', 'Europe/Lisbon')), 'rehearsal');
        $this->assertTrue(MidaEventMode::enabled(CarbonImmutable::parse('2026-11-27 23:59:59', 'Europe/Lisbon')), 'a date-only UNTIL is the whole day');
        $this->assertFalse(MidaEventMode::enabled(CarbonImmutable::parse('2026-11-28 00:00', 'Europe/Lisbon')), '28/11: off, nobody acts');

        config(['services.mida.event_until' => 'sexta à noite']);
        $this->assertFalse(MidaEventMode::enabled(CarbonImmutable::parse('2026-11-27 20:00', 'Europe/Lisbon')), 'unreadable closes, never opens');

        config(['services.mida.event_from' => '', 'services.mida.event_until' => '']);
        $this->assertTrue(MidaEventMode::enabled(), 'no window: the flag alone, as before');
        config(['services.mida.event_mode_enabled' => false]);
        $this->assertFalse(MidaEventMode::enabled(CarbonImmutable::parse('2026-11-27 20:00', 'Europe/Lisbon')), 'the flag still gates');
    }

    public function test_after_the_window_the_event_account_is_closed_and_the_page_is_gone(): void
    {
        $event = $this->account();
        $this->at('2026-11-27 21:00');
        $this->actingAs($event)->get(route('mida.event.show'))->assertOk();

        $this->at('2026-11-28 09:00');
        $this->actingAs($event)->get(route('mida.event.show'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // -------------------------------------------------------------- link --

    public function test_the_link_enters_the_event_account_without_a_password_inside_the_window(): void
    {
        $event = $this->account();
        $this->at('2026-11-27 14:00');
        $url = $this->link();

        $response = $this->get($url)->assertRedirect(route('mida.event.show'));
        $this->assertAuthenticatedAs($event);
        // no remember-me cookie: nothing outlives the event account leaving the list (t43)
        $this->assertEmpty(array_filter($response->headers->getCookies(), fn ($c) => str_starts_with($c->getName(), 'remember_')));
        $this->get(route('mida.event.show'))->assertOk();
        // usable again (the laptop restarted mid-dinner)
        auth()->logout();
        $this->get($url)->assertRedirect(route('mida.event.show'));
        $this->assertAuthenticatedAs($event);
    }

    public function test_the_link_opens_only_the_event_account_and_is_refused_when_tampered_expired_or_revoked(): void
    {
        $event = $this->account();
        $other = $this->account('CEO', 'ceo@synthetic.test');
        $this->at('2026-11-27 14:00');
        $url = $this->link();

        // someone else logged in on that browser ends up on the event account, never the reverse
        $this->actingAs($other)->get($url)->assertRedirect(route('mida.event.show'));
        $this->assertAuthenticatedAs($event);
        auth()->logout();

        $this->get(str_replace('k=', 'k=x', $url))->assertForbidden();               // signature broken
        $this->get(route('mida.event.enter', ['k' => MidaEventMode::linkKey()], false))->assertForbidden();   // unsigned
        $this->assertGuest();

        config(['services.mida.event_link_nonce' => 'n2']);                           // revoked
        $this->get($url)->assertNotFound();
        config(['services.mida.event_link_nonce' => 'n1']);

        $this->at('2026-11-28 00:01');                                               // after the window
        $this->get($url)->assertForbidden();
        $this->assertGuest();
    }

    public function test_the_link_does_nothing_with_the_mode_off_or_for_an_inactive_account(): void
    {
        $event = $this->account();
        $this->at('2026-11-27 14:00');
        $url = $this->link();

        config(['services.mida.event_mode_enabled' => false]);
        $this->get($url)->assertNotFound();
        config(['services.mida.event_mode_enabled' => true]);

        $event->assignRole('Inactive');
        $this->get($url)->assertNotFound();
        $this->assertGuest();
    }

    public function test_the_command_refuses_without_an_end_or_an_account(): void
    {
        $this->at('2026-11-27 14:00');
        $this->assertSame(1, Artisan::call('mida:event-link'), 'no account yet');
        $this->assertStringContainsString('não existe', Artisan::output());

        $this->account();
        config(['services.mida.event_until' => '']);
        $this->assertSame(1, Artisan::call('mida:event-link'));
        $this->assertStringContainsString('MIDA_EVENT_UNTIL', Artisan::output());

        config(['services.mida.event_until' => '2026-11-27']);
        $this->assertSame(0, Artisan::call('mida:event-link'));
        $out = Artisan::output();
        $this->assertStringContainsString('/mida/evento/entrar?', $out);
        $this->assertStringContainsString('27/11/2026 23:59', $out);
    }

    public function test_create_makes_a_minimal_event_account_once_and_never_touches_an_existing_one(): void
    {
        $this->at('2026-11-27 14:00');
        $this->assertSame(0, Artisan::call('mida:event-link', ['--create' => true]));
        $this->assertStringContainsString('/mida/evento/entrar?', Artisan::output());
        $event = User::where('email', self::EVENT_EMAIL)->firstOrFail();
        $this->assertSame(['Consultant'], $event->getRoleNames()->all());
        $this->assertNull($event->microsite_slug, 'no public microsite for the event account');
        $hash = $event->getAuthPassword();

        $this->assertSame(0, Artisan::call('mida:event-link', ['--create' => true]));
        $this->assertSame(1, User::where('email', self::EVENT_EMAIL)->count());
        $this->assertSame($hash, $event->fresh()->getAuthPassword(), 'an existing account is left alone');
    }

    public function test_the_link_never_opens_a_real_persons_account_listed_by_mistake(): void
    {
        $this->at('2026-11-27 14:00');
        $ceo = $this->account('CEO');                       // a real CEO put first in the list by mistake
        $this->assertSame(1, Artisan::call('mida:event-link'));
        $this->assertStringContainsString('não é uma conta de evento', Artisan::output());
        $key = MidaEventMode::linkKey();
        $url = URL::temporarySignedRoute('mida.event.enter', MidaEventMode::until(), ['k' => $key], false);
        $this->get($url)->assertNotFound();
        $this->assertGuest();

        // Consultant plus another role: refused
        $ceo->syncRoles(['Consultant', 'CEO']);
        $this->get($url)->assertNotFound();
        // Consultant with someone under them (a real consultant with a team): refused
        $ceo->syncRoles(['Consultant']);
        User::factory()->create(['supervisor_id' => $ceo->id]);
        $this->get($url)->assertNotFound();
        $this->assertSame(1, Artisan::call('mida:event-link'));
        $this->assertGuest();

        // the inactive case stays refused (Inactive is a second role)
        $ceo->subordinates()->update(['supervisor_id' => null]);
        $ceo->assignRole('Inactive');
        $this->get($url)->assertNotFound();
        $ceo->removeRole('Inactive');
        $this->get($url)->assertNotFound();                            // still a real person's name
        $ceo->forceFill(['name' => MidaEventMode::ACCOUNT_NAME])->save();
        $this->get($url)->assertRedirect(route('mida.event.show'));   // a proper event account opens
        $this->assertAuthenticatedAs($ceo);
    }

    public function test_a_real_consultant_or_one_with_direct_permissions_is_never_opened(): void
    {
        $this->at('2026-11-27 14:00');
        $event = $this->account();
        $url = URL::temporarySignedRoute('mida.event.enter', MidaEventMode::until(), ['k' => MidaEventMode::linkKey()], false);

        $event->forceFill(['name' => 'Ana Consultora'])->save();            // a real consultant, no team
        $this->get($url)->assertNotFound();
        $this->assertSame(1, Artisan::call('mida:event-link'));
        $event->forceFill(['name' => MidaEventMode::ACCOUNT_NAME])->save();

        \Spatie\Permission\Models\Permission::findOrCreate('manage mida visual assets', 'web');
        $event->givePermissionTo('manage mida visual assets');
        $this->get($url)->assertNotFound();
        $event->revokePermissionTo('manage mida visual assets');

        $this->get($url)->assertRedirect(route('mida.event.show'));
        $this->assertAuthenticatedAs($event);
    }
}
