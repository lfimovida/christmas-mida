<?php

namespace Tests\Feature;

use App\Models\EmailNotificationType;
use App\Models\Lead;
use App\Models\Simulation;
use App\Notifications\PublicSimulationAccessLinkNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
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
        $path = parse_url($url, PHP_URL_PATH);

        // Opening the link (or a mail scanner fetching it) does not use it up.
        $this->get($path)->assertOk();
        $this->get($path)->assertOk();

        $response = $this->postJson($path)->assertOk()->assertJson(['success' => true]);
        $this->assertSame([$mine->id], collect($response->json('simulations'))->pluck('id')->all());
        // The listing keeps the LF-100143 projection: four fields, no token.
        $this->assertSame(
            ['created_at', 'id', 'premium_fractioned', 'simulation_type'],
            collect(array_keys($response->json('simulations.0')))->sort()->values()->all()
        );
        $this->assertStringNotContainsString('299999998', $response->getContent());

        $this->get('/publico/simulacoes/consulta/' . $mine->id)->assertOk();
        $this->get('/publico/simulacoes/consulta/' . $other->id)->assertNotFound();

        // One time only.
        $this->postJson($path)->assertStatus(410);
    }

    public function test_the_link_expires(): void
    {
        Notification::fake();
        $this->simulation();

        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();
        $path = parse_url($this->mailedAccessUrl('cliente@example.test'), PHP_URL_PATH);

        $this->travel(31)->minutes();
        $this->postJson($path)->assertStatus(410);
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

        $this->postJson('/publico/simulacoes', ['email' => 'cliente@example.test'])->assertOk();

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
