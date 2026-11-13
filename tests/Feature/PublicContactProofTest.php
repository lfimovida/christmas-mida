<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\House;
use App\Models\Lead;
use App\Models\Simulation;
use App\Models\User;
use App\Notifications\NewFinancingRequestLeadNotification;
use App\Notifications\LeadWantsContactNotification;
use App\Notifications\NewLeadCreatedNotification;
use App\Notifications\PublicSimulationAccessLinkNotification;
use App\Support\ReleaseClientEarly;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100637 — os formulários públicos tratavam um email ou um telefone como
 * prova de que quem submete é o dono desse contacto.
 *
 *  #7  POST publico/simulacoes abria, nesta sessão, as simulações públicas do
 *      contacto indicado — e a página de detalhe mostrava form_data (NIF, data
 *      de nascimento, respostas de saúde) e api_response.
 *  #60 POST /financiamento reescrevia a lead aberta de um email/telefone
 *      conhecido (capital, tipo, canal, interesse e a nota escrita à mão).
 */
class PublicContactProofTest extends TestCase
{
    use RefreshDatabase;

    private const GRANT_KEY = 'public_simulation_lookup_grants';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->withoutVite();
    }

    private function simulation(array $overrides = []): Simulation
    {
        return Simulation::create(array_merge([
            'simulation_type' => 'vp',
            'is_public' => true,
            'email' => 'cliente@example.test',
            'phone' => '910000000',
            'form_data' => [
                'policyHolderNIF' => '299999998',
                'birthDate' => '1980-01-01',
                'healthAnswers' => ['fumador' => true],
            ],
            'api_response' => ['premioTotalAnual' => '250.00'],
            'premium_total' => 250.00,
            'premium_fractioned' => 20.83,
        ], $overrides));
    }

    /** The access URL of the link mailed to $email (fails if none went out). */
    private function mailedAccessUrl(string $email): string
    {
        $url = null;
        Notification::assertSentTo(
            new AnonymousNotifiable,
            PublicSimulationAccessLinkNotification::class,
            function ($notification, $channels, $notifiable) use ($email, &$url) {
                if (($notifiable->routes['mail'] ?? null) !== $email) {
                    return false;
                }
                $url = $notification->toArray($notifiable)['data']['access_url'] ?? null;

                return true;
            }
        );
        $this->assertNotNull($url);

        return $url;
    }

    // --- #7: the lookup proves nothing, the mailbox does ----------------------

    public function test_a_lookup_by_phone_or_email_alone_opens_nothing_in_this_session(): void
    {
        Notification::fake();
        $simulation = $this->simulation();

        foreach ([['phone' => '910000000'], ['email' => 'cliente@example.test']] as $payload) {
            $body = $this->postJson('/publico/simulacoes', $payload)->getContent();
            $this->assertStringNotContainsString('"simulations"', $body);
        }

        $this->get('/publico/simulacoes/consulta/' . $simulation->id)->assertNotFound();
        $this->assertEmpty(session(self::GRANT_KEY, []));
    }

    public function test_the_detail_pages_never_ship_form_data_or_api_response(): void
    {
        $simulation = $this->simulation();

        foreach ([
            $this->withSession([self::GRANT_KEY => [$simulation->id]])->get('/publico/simulacoes/consulta/' . $simulation->id),
            $this->get('/publico/simulacoes/' . $simulation->public_token),
        ] as $response) {
            $response->assertOk();
            $props = $response->viewData('page')['props']['simulation'];
            $this->assertArrayNotHasKey('form_data', $props);
            $this->assertArrayNotHasKey('api_response', $props);
            $this->assertStringNotContainsString('299999998', json_encode($props));
            $this->assertSame('vp', $props['simulation_type']);
        }
    }

    public function test_the_owner_gets_a_one_time_link_that_opens_her_simulations(): void
    {
        Notification::fake();
        $mine = $this->simulation();
        $other = $this->simulation(['email' => 'outra@example.test', 'phone' => '919999999']);

        $this->postJson('/publico/simulacoes', ['email' => 'Cliente@Example.test'])
            ->assertOk()->assertJson(['success' => true]);
        $url = $this->mailedAccessUrl('cliente@example.test');

        // Opening the link (or a mail scanner fetching it) does not use it up.
        $this->get($url)->assertRedirect(route('simulations.public', ['ligacao' => 1]));
        $this->get($url)->assertRedirect(route('simulations.public', ['ligacao' => 1]));

        $response = $this->postJson(route('simulations.public.access.use'))->assertOk()->assertJson(['success' => true]);
        $this->assertSame([$mine->id], collect($response->json('simulations'))->pluck('id')->all());
        // The listing keeps the LF-100143 projection: four fields, no token.
        $this->assertSame(
            ['created_at', 'id', 'premium_fractioned', 'simulation_type'],
            collect(array_keys($response->json('simulations.0')))->sort()->values()->all()
        );
        $this->assertStringNotContainsString('299999998', $response->getContent());

        $this->get('/publico/simulacoes/consulta/' . $mine->id)->assertOk();
        $this->get('/publico/simulacoes/consulta/' . $other->id)->assertNotFound();

        // One time only: neither this session nor the same link again.
        $this->postJson(route('simulations.public.access.use'))->assertStatus(410);
        $this->get($url)->assertRedirect(route('simulations.public', ['ligacao' => 1]));
        $this->postJson(route('simulations.public.access.use'))->assertStatus(410);
    }

    public function test_no_page_script_ever_runs_with_the_token_in_the_address(): void
    {
        Notification::fake();
        $this->simulation();

        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $url = $this->mailedAccessUrl('cliente@example.test');
        $token = basename(parse_url($url, PHP_URL_PATH));

        // The link answers with a redirect, not a page, and carries no referrer.
        $redirect = $this->get($url)->assertRedirect(route('simulations.public', ['ligacao' => 1]));
        $redirect->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringNotContainsString($token, (string) $redirect->headers->get('Location'));

        $page = $this->get('/publico/simulacoes')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertTrue($page->viewData('page')['props']['accessPending']);
        $this->assertStringNotContainsString($token, $page->getContent());
        // Nor is the usable link kept in the session.
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
    }

    public function test_the_link_expires(): void
    {
        Notification::fake();
        $this->simulation();

        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $this->get($this->mailedAccessUrl('cliente@example.test'));

        $this->travel(31)->minutes();
        $this->postJson(route('simulations.public.access.use'))->assertStatus(410);
    }

    public function test_a_new_link_invalidates_the_older_one(): void
    {
        Notification::fake();
        $this->simulation();

        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $old = $this->mailedAccessUrl('cliente@example.test');

        $this->travel(4)->minutes();
        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $new = $this->mailedAccessUrl('cliente@example.test');
        $this->assertNotSame($old, $new);

        $this->get($old);
        $this->postJson(route('simulations.public.access.use'))->assertStatus(410);

        $this->get($new);
        $this->postJson(route('simulations.public.access.use'))->assertOk();
    }

    public function test_an_invalid_link_lands_on_the_page_saying_so(): void
    {
        $this->get(route('simulations.public.access', 'nao-e-um-token'))->assertRedirect(route('simulations.public', ['ligacao' => 1]));

        $props = $this->get('/publico/simulacoes')->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['accessLinkInvalid']);
        $this->assertFalse($props['accessPending']);
    }

    public function test_the_lookup_releases_the_client_before_sending_on_a_hit_and_on_a_miss(): void
    {
        Notification::fake();
        $this->simulation();
        ReleaseClientEarly::$sapi = 'apache2handler';

        try {
            foreach (['cliente@example.test', 'ninguem@example.test'] as $email) {
                $this->postJson('/publico/simulacoes', ['email' => $email])
                    ->assertOk()->assertHeader('Connection', 'close');
            }
        } finally {
            ReleaseClientEarly::$sapi = null;
            ignore_user_abort(false);
        }
    }

    /**
     * LF-100799 — one lookup, as its own request. The test app is reused between requests and
     * Application::terminate() re-runs EVERY callback registered so far, so an earlier lookup's
     * deferred send would run again on each later request (in prod each request terminates its
     * own). Same reset as RvsOutageCreditSimulatorAlertTest.
     */
    private function lookup(string $email): \Illuminate\Testing\TestResponse
    {
        $response = $this->postJson('/publico/simulacoes', ['email' => $email]);
        $this->forgetTerminatingCallbacks();

        return $response;
    }

    private function forgetTerminatingCallbacks(): void
    {
        (new \ReflectionProperty($this->app, 'terminatingCallbacks'))->setValue($this->app, []);
    }

    /** LF-100799: 3 links per address per 2 h (was 5 per 24 h): a stranger costs the owner at most 2 h. */
    public function test_an_address_gets_at_most_three_links_per_two_hours(): void
    {
        Notification::fake();
        $this->simulation();
        $this->withoutMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < 4; $i++) {
            $this->lookup('cliente@example.test')
                ->assertOk()->assertJson(['success' => true]);
            $this->travel(4)->minutes();
        }
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 3);

        $this->travel(121)->minutes();
        $this->lookup('cliente@example.test')->assertOk();
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 4);
    }

    /** LF-100799 review (#1121): on top of 3 per 2 h, at most 6 per 24 h per address; a used link clears it. */
    public function test_an_address_gets_at_most_six_links_a_day_until_one_is_used(): void
    {
        Notification::fake();
        $this->simulation();
        $this->simulation(['email' => 'outro@example.test']);
        $this->withoutMiddleware(ThrottleRequests::class);

        // Three 2-hour windows of 3 lookups each, all within 24 h: only 6 links go out.
        for ($window = 0; $window < 3; $window++) {
            for ($i = 0; $i < 3; $i++) {
                $this->lookup('cliente@example.test')->assertOk();
                $this->travel(4)->minutes();
            }
            $this->travel(121)->minutes();
        }
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 6);

        // A second address: 6 links in two windows, the owner uses the newest (links last
        // 30 min) and the next window sends again, which the day cap alone would refuse.
        for ($window = 0; $window < 2; $window++) {
            if ($window > 0) {
                $this->travel(121)->minutes();
            }
            for ($i = 0; $i < 3; $i++) {
                $this->lookup('outro@example.test')->assertOk();
                $this->travel(4)->minutes();
            }
        }
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 12);
        $this->get($this->mailedAccessUrl('outro@example.test'))->assertRedirect();
        $this->postJson(route('simulations.public.access.use'))->assertOk()->assertJson(['success' => true]);
        $this->forgetTerminatingCallbacks();
        $this->travel(121)->minutes();
        $this->lookup('outro@example.test')->assertOk();
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 13);
    }

    /** LF-100799: the owner using a link frees the address cap someone else may have spent. */
    public function test_using_a_link_frees_the_address_cap(): void
    {
        Notification::fake();
        $this->simulation();
        $this->withoutMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < 3; $i++) {
            $this->lookup('cliente@example.test')->assertOk();
            $this->travel(4)->minutes();
        }
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 3);
        // Cap reached: a 4th lookup sends nothing.
        $this->lookup('cliente@example.test')->assertOk();
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 3);

        // The owner opens and uses the newest link.
        $this->get($this->mailedAccessUrl('cliente@example.test'))->assertRedirect();
        $this->postJson(route('simulations.public.access.use'))->assertOk()->assertJson(['success' => true]);
        $this->forgetTerminatingCallbacks();

        $this->travel(4)->minutes();
        $this->lookup('cliente@example.test')->assertOk();
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 4);
    }

    /** LF-100799: the overall cap stops every link, so it is an error (GlitchTip), once an hour. */
    public function test_the_global_cap_logs_one_error_an_hour(): void
    {
        Notification::fake();
        $this->simulation();
        $this->withoutMiddleware(ThrottleRequests::class);
        $answer = $this->lookup('ninguem@example.test')->assertOk()->json();

        Log::spy();
        for ($i = 0; $i < 200; $i++) {
            RateLimiter::hit('public-simulation-access-global', 3600);
        }
        $this->assertSame($answer, $this->lookup('cliente@example.test')->assertOk()->json());
        $this->travel(4)->minutes();
        $this->assertSame($answer, $this->lookup('cliente@example.test')->assertOk()->json());

        Notification::assertNothingSent();
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => str_contains($message, 'overall hourly cap reached') && ! str_contains($message, '@'))
            ->once();
    }

    public function test_the_hourly_caps_stop_the_send_and_not_the_answer(): void
    {
        Notification::fake();
        $this->simulation();
        $this->withoutMiddleware(ThrottleRequests::class);

        $answer = $this->postJson('/publico/simulacoes', ['email' => 'ninguem@example.test'])->assertOk()->json();

        foreach (['public-simulation-access-ip:127.0.0.1' => 20, 'public-simulation-access-global' => 200] as $key => $max) {
            RateLimiter::clear($key);
            for ($i = 0; $i < $max; $i++) {
                RateLimiter::hit($key, 3600);
            }
            $this->assertSame($answer, $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk()->json());
            Notification::assertNothingSent();
            RateLimiter::clear($key);
        }
    }

    public function test_the_answer_is_the_same_whether_or_not_the_email_has_simulations(): void
    {
        Notification::fake();
        $this->simulation();

        $hit = $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk()->json();
        $miss = $this->postJson('/publico/simulacoes', ['email' => 'ninguem@example.test'])->assertOk()->json();

        $this->assertSame($hit, $miss);
        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 1);
    }

    public function test_repeated_lookups_do_not_flood_the_mailbox(): void
    {
        Notification::fake();
        $this->simulation();

        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();

        Notification::assertSentTimes(PublicSimulationAccessLinkNotification::class, 1);
    }

    public function test_the_link_goes_through_email_settings(): void
    {
        Notification::fake();
        $this->simulation();
        EmailNotificationType::where('key', 'public_simulation_access_link')->sole()
            ->setting->update(['is_enabled' => false]);

        // Nothing goes out, so the page must not say a link may be on its way.
        $response = $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])
            ->assertStatus(503)->assertJson(['success' => false]);
        $this->assertStringContainsString('indisponível', $response->json('error'));

        Notification::assertNothingSent();
    }

    public function test_a_lookup_without_an_email_is_refused(): void
    {
        $this->simulation();

        $this->postJson('/publico/simulacoes', ['phone' => '910000000'])->assertStatus(400);
    }

    // --- #60: an unproven contact match adds to the lead, never rewrites it ---

    public function test_a_financing_request_with_someone_elses_email_leaves_the_lead_alone(): void
    {
        Notification::fake();
        $lead = Lead::create([
            'source' => 'centro_lf',
            'name' => 'Cliente Real',
            'email' => 'vitima@example.test',
            'phone' => '911111111',
            'interest' => 'seguro',
            'status' => 'novo',
            'notes' => 'Nota escrita à mão.',
        ]);

        $this->post(route('financiamento.store'), [
            'requested_capital' => 999999,
            'financing_type' => 'Transferência',
            'client_name' => 'Outra Pessoa',
            'client_email' => 'vitima@example.test',
            'client_phone' => '922222222',
        ])->assertSessionHasNoErrors();

        $lead->refresh();
        $this->assertSame(1, Lead::count());
        $this->assertNull($lead->requested_capital);
        $this->assertNull($lead->financing_type);
        $this->assertSame('seguro', $lead->interest);
        $this->assertNull($lead->capture_channel);
        $this->assertSame('Nota escrita à mão.', $lead->notes);
        $this->assertSame('911111111', $lead->phone_normalized);
        // The submission is not lost: it is on the timeline for staff.
        $this->assertTrue($lead->activities()->where('note', 'like', '%999 999,00%')->exists());
    }

    public function test_a_blank_contact_cannot_be_planted_to_pass_the_check_later(): void
    {
        Notification::fake();
        $lead = Lead::create([
            'source' => 'centro_lf',
            'name' => 'Cliente Real',
            'email' => 'vitima@example.test',
            'interest' => 'seguro',
            'status' => 'novo',
            'notes' => 'Nota escrita à mão.',
        ]);
        $submit = fn () => $this->post(route('financiamento.store'), [
            'requested_capital' => 999999,
            'financing_type' => 'Transferência',
            'client_name' => 'Outra Pessoa',
            'client_email' => 'vitima@example.test',
            'client_phone' => '922222222',
        ])->assertSessionHasNoErrors();

        // Twice: the first must not leave the attacker's phone on the lead, or
        // the second would carry both contacts and rewrite it.
        $submit();
        $submit();

        $lead->refresh();
        $this->assertNull($lead->phone_normalized);
        $this->assertNull($lead->requested_capital);
        $this->assertSame('seguro', $lead->interest);
        $this->assertSame('Nota escrita à mão.', $lead->notes);
        $this->assertTrue($lead->activities()->where('note', 'like', '%não confirmados%922222222%')->exists());
    }

    public function test_the_staff_alert_flags_unconfirmed_contacts(): void
    {
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole(Role::findOrCreate('CEO', 'web'));
        EmailNotificationType::where('key', 'new_financing_request_lead')->first()
            ?->setting->update(['is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => ['CEO']]);
        Lead::create([
            'source' => 'centro_lf', 'name' => 'Cliente Real', 'email' => 'vitima@example.test',
            'phone' => '911111111', 'interest' => 'seguro', 'status' => 'novo',
        ]);

        $this->post(route('financiamento.store'), [
            'requested_capital' => 999999,
            'financing_type' => 'Transferência',
            'client_name' => 'Outra Pessoa',
            'client_email' => 'vitima@example.test',
            'client_phone' => '922222222',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($ceo, NewFinancingRequestLeadNotification::class,
            fn ($n) => ($n->toArray($ceo)['data']['contacts_unconfirmed'] ?? null) === true);

        $html = view('emails.notifications.new-financing-request-lead', ['data' => [
            'lead_name' => 'Outra Pessoa', 'assigned_name' => 'Consultor', 'contacts_unconfirmed' => true,
        ]])->render();
        $this->assertStringContainsString('contactos não confirmados', $html);
        $this->assertStringNotContainsString('foram atualizados', $html);
    }

    public function test_a_new_lead_from_an_unproven_contact_adds_nothing_to_the_person(): void
    {
        Notification::fake();
        $closed = Lead::create([
            'source' => 'centro_lf', 'name' => 'Cliente Real', 'email' => 'vitima@example.test',
            'interest' => 'seguro', 'status' => 'perdido',
        ]);
        $person = $closed->person;
        $person->update(['name' => null]);

        $this->post(route('financiamento.store'), [
            'requested_capital' => 999999,
            'financing_type' => 'Transferência',
            'client_name' => 'Outra Pessoa',
            'client_email' => 'vitima@example.test',
            'client_phone' => '922222222',
        ])->assertSessionHasNoErrors();

        $person->refresh();
        $this->assertNull($person->phone_normalized);
        $this->assertNull($person->name);
        // The new card still links to the person, with the contacts it was given.
        $new = Lead::latest('id')->first();
        $this->assertNotSame($closed->id, $new->id);
        $this->assertSame($person->id, $new->person_id);
    }

    public function test_a_logged_in_agents_real_estate_lead_still_fills_blanks(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(Role::findOrCreate('RealEstateAgent', 'web'));
        $lead = Lead::create([
            'source' => 'centro_lf', 'name' => 'Cliente Real', 'email' => 'cliente@example.test',
            'interest' => 'imobiliario', 'status' => 'novo',
        ]);
        $house = House::create([
            'title' => 'T2', 'listing_type' => 'buy', 'location' => 'Centro', 'city' => 'Tomar',
            'property_type' => 'apartamento', 'price' => 150000, 'bedrooms' => 2, 'bathrooms' => 1,
            'area' => 90, 'is_active' => true, 'agent_id' => $agent->id,
        ]);

        $this->actingAs($agent)->post('/agente-imobiliario/leads', [
            'house_id' => $house->id, 'name' => 'Cliente Real', 'email' => 'cliente@example.test',
            'phone' => '933333333', 'inquiry_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame('933333333', $lead->fresh()->phone_normalized);
    }

    public function test_an_insurance_simulation_with_an_unproven_contact_stays_off_the_lead(): void
    {
        // The real default recipients: they overlap between both alert types.
        $this->seed(EmailNotificationTypesSeeder::class);
        Notification::fake();
        $roles = EmailNotificationType::where('key', 'new_lead_created')->sole()->setting->recipient_roles;
        $this->assertNotEmpty($roles);
        $director = User::factory()->create();
        $director->assignRole(Role::findOrCreate($roles[0], 'web'));
        $consultant = User::factory()->create();
        $consultant->assignRole(Role::findOrCreate('Consultant', 'web'));

        $lead = Lead::create([
            'source' => 'centro_lf', 'name' => 'Cliente Real', 'email' => 'vitima@example.test',
            'phone' => '911111111', 'interest' => 'seguro', 'status' => 'novo',
        ]);
        $submit = function () {
            $simulation = $this->simulation(['email' => null, 'phone' => null, 'wants_contact' => false]);
            $this->postJson('/publico/simulacoes/' . $simulation->public_token . '/atualizar-contacto', [
                'wants_contact' => true, 'email' => 'vitima@example.test', 'phone' => '922222222',
            ])->assertOk();

            return $simulation;
        };

        $mine = $submit();
        $other = $submit();

        $this->assertNull($mine->fresh()->lead_id);
        $this->assertSame($lead->id, $mine->fresh()->unconfirmed_lead_id);
        $this->assertNull($other->fresh()->lead_id);
        $this->assertSame('911111111', $lead->fresh()->phone_normalized);
        // Nothing "asked to be contacted" on her lead; two entries, one alert.
        $this->assertFalse($lead->activities()->where('note', 'like', 'Pediu para ser contactado%')->exists());
        $this->assertSame(2, $lead->activities()->where('note', 'like', '%não confirmados%')->count());
        Notification::assertSentToTimes($director, NewLeadCreatedNotification::class, 1);
        Notification::assertSentTo($director, NewLeadCreatedNotification::class, function ($n) use ($director) {
            return ($n->toArray($director)['data']['contacts_unconfirmed'] ?? null) === true
                && ! str_contains($n->toArray($director)['title'], 'Nova Lead');
        });
        // And never the unflagged alert.
        Notification::assertNotSentTo($director, LeadWantsContactNotification::class);

        $html = view('emails.notifications.new-lead-created', ['data' => ['contacts_unconfirmed' => true, 'simulation_type' => 'vp']])->render();
        $this->assertStringContainsString('contactos não confirmados', $html);
        $this->assertStringNotContainsString('Nova Lead', $html);

        // The lead's consultant hears it too, flagged.
        $this->travel(61)->minutes();
        $lead->update(['assigned_consultant_id' => $consultant->id]);
        $submit();
        Notification::assertSentTo($consultant, NewLeadCreatedNotification::class,
            fn ($n) => ($n->toArray($consultant)['data']['contacts_unconfirmed'] ?? null) === true);
        Notification::assertNotSentTo($consultant, LeadWantsContactNotification::class);
    }

    private function ownerLead(array $overrides = []): Lead
    {
        return Lead::create(array_merge([
            'source' => 'centro_lf', 'name' => 'Cliente Real', 'email' => 'cliente@example.test',
            'phone' => '911111111', 'interest' => 'seguro', 'status' => 'novo',
        ], $overrides));
    }

    private function askContact(Simulation $simulation, array $contacts): void
    {
        $this->postJson('/publico/simulacoes/' . $simulation->public_token . '/atualizar-contacto', $contacts + ['wants_contact' => true])
            ->assertOk();
    }

    private function eraseLead(Lead $lead): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole(Role::findOrCreate('CEO', 'web'));
        $this->actingAs($ceo)->delete(route('leads.destroy', $lead->id), ['reason' => 'Pedido do titular'])
            ->assertSessionHasNoErrors();
        $this->assertNull(Lead::find($lead->id));
    }

    public function test_erasing_a_lead_takes_the_simulations_that_matched_it_unproven(): void
    {
        Notification::fake();
        $lead = $this->ownerLead();
        $visitor = $this->simulation(['email' => null, 'phone' => null]);
        $loggedIn = $this->simulation(['email' => null, 'phone' => null, 'user_id' => User::factory()->create()->id]);
        $stranger = $this->simulation(['email' => 'outra@example.test', 'phone' => '933333333']);

        $this->askContact($visitor, ['email' => 'cliente@example.test', 'phone' => '922222222']);
        $this->askContact($loggedIn, ['email' => 'cliente@example.test', 'phone' => '922222223']);

        // Off the lead, so staff screens do not change; tied to it for erasure.
        foreach ([$visitor, $loggedIn] as $simulation) {
            $this->assertNull($simulation->fresh()->lead_id);
            $this->assertSame($lead->id, $simulation->fresh()->unconfirmed_lead_id);
        }
        $this->assertArrayNotHasKey('unconfirmed_lead_id', $visitor->fresh()->toArray());

        $this->eraseLead($lead);

        $this->assertNull(Simulation::find($visitor->id));
        $this->assertNull(Simulation::find($loggedIn->id));
        $this->assertNotNull(Simulation::find($stranger->id));
    }

    public function test_the_husbands_simulation_with_a_shared_phone_survives_his_wifes_erasure(): void
    {
        $wife = $this->ownerLead(['email' => 'esposa@example.test']);
        $husbandLead = $this->ownerLead(['name' => 'Marido', 'email' => 'marido@example.test']);
        $onHisLead = $this->simulation(['email' => 'marido@example.test', 'phone' => '911111111']);
        $onHisLead->forceFill(['lead_id' => $husbandLead->id])->save();
        // Nothing ties this one to her: same phone, and even her email.
        $untied = $this->simulation(['email' => 'esposa@example.test', 'phone' => '911111111']);

        $this->eraseLead($wife);

        $this->assertNotNull(Simulation::find($onHisLead->id));
        $this->assertNotNull(Simulation::find($untied->id));
    }

    public function test_repeating_the_same_contacts_adds_no_second_timeline_entry(): void
    {
        Notification::fake();
        $lead = $this->ownerLead();
        $simulation = $this->simulation(['email' => null, 'phone' => null]);
        $contacts = ['email' => 'cliente@example.test', 'phone' => '922222222'];
        $entries = fn () => $lead->activities()->where('note', 'like', '%não confirmados%')->count();

        $this->askContact($simulation, $contacts);
        $this->assertSame(1, $entries());

        $this->askContact($simulation, ['email' => 'Cliente@Example.test', 'phone' => '+351 922 222 222']);
        $this->assertSame(1, $entries());
        $this->assertSame($lead->id, $simulation->fresh()->unconfirmed_lead_id);

        // New contacts are a new submission.
        $this->askContact($simulation, ['email' => 'cliente@example.test', 'phone' => '922222229']);
        $this->assertSame(2, $entries());
    }

    public function test_repeating_the_same_contacts_after_the_lead_closed_is_a_new_request(): void
    {
        Notification::fake();
        $lead = $this->ownerLead();
        $simulation = $this->simulation(['email' => null, 'phone' => null]);
        $contacts = ['email' => 'cliente@example.test', 'phone' => '922222222'];

        $this->askContact($simulation, $contacts);
        $this->assertSame($lead->id, $simulation->fresh()->unconfirmed_lead_id);
        $lead->update(['status' => 'perdido']);

        $this->askContact($simulation, $contacts);

        // Like any request that matches only a closed lead: a lead of its own.
        $new = Lead::where('id', '!=', $lead->id)->sole();
        $this->assertSame($new->id, $simulation->fresh()->lead_id);
        $this->assertNull($simulation->fresh()->unconfirmed_lead_id);
    }

    public function test_proving_the_lead_later_moves_the_simulation_onto_it(): void
    {
        Notification::fake();
        $lead = $this->ownerLead();
        $simulation = $this->simulation(['email' => null, 'phone' => null]);

        $this->askContact($simulation, ['email' => 'cliente@example.test', 'phone' => '922222222']);
        $this->askContact($simulation, ['email' => 'cliente@example.test', 'phone' => '911111111']);

        $this->assertSame($lead->id, $simulation->fresh()->lead_id);
        $this->assertNull($simulation->fresh()->unconfirmed_lead_id);
    }

    public function test_a_failed_send_costs_no_slot_and_keeps_the_older_link(): void
    {
        Notification::fake();
        $this->simulation();

        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $old = $this->mailedAccessUrl('cliente@example.test');

        $this->travel(4)->minutes();
        // A mail that fails: EmailNotificationService counts it and returns false.
        Notification::shouldReceive('route')->andThrow(new \RuntimeException('relay down'));
        $attempts = RateLimiter::attempts('public-simulation-access-global');
        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $this->assertSame($attempts, RateLimiter::attempts('public-simulation-access-global'));

        $this->get($old);
        $this->postJson(route('simulations.public.access.use'))->assertOk();
    }

    public function test_a_browser_without_cookies_is_told_why_the_link_does_not_open(): void
    {
        $this->assertTrue($this->get('/publico/simulacoes?ligacao=1')->assertOk()->viewData('page')['props']['accessNeedsCookies']);

        // With cookies the marker is there, whatever the link's state.
        $this->get(route('simulations.public.access', 'nao-e-um-token'));
        $this->assertFalse($this->get('/publico/simulacoes?ligacao=1')->assertOk()->viewData('page')['props']['accessNeedsCookies']);
    }

    public function test_staff_open_a_public_simulation_on_the_staff_page_with_its_data(): void
    {
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole(Role::findOrCreate('CEO', 'web'));
        $simulation = $this->simulation();

        $list = $this->actingAs($ceo)->get(route('simulations.index', ['tab' => 'public']));
        $list->assertOk();
        $this->assertStringNotContainsString($simulation->public_token, $list->getContent());

        $props = $this->get(route('simulation.view', $simulation->id))->assertOk()->viewData('page')['props']['simulation'];
        $this->assertSame('299999998', $props['form_data']['policyHolderNIF']);

        // The list's only link is that staff page; the public one lost the data.
        $page = file_get_contents(resource_path('js/Pages/Simulations/Index.jsx'));
        $this->assertStringContainsString('route("simulation.view", simulation.id)', $page);
        $this->assertStringNotContainsString('simulation.view.public', $page);
    }

    public function test_the_same_person_coming_back_still_updates_her_lead(): void
    {
        $submit = fn (array $o) => $this->post(route('financiamento.store'), array_merge([
            'requested_capital' => 150000,
            'financing_type' => 'Nova Aquisição',
            'client_name' => 'Cliente Real',
            'client_email' => 'cliente@example.test',
            'client_phone' => '912 000 111',
        ], $o))->assertSessionHasNoErrors();

        $submit([]);
        $submit(['requested_capital' => 200000, 'client_phone' => '+351912000111']);

        $this->assertSame('200000.00', Lead::sole()->requested_capital);
    }
}
