<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\MetaLeadEvent;
use App\Models\User;
use App\Notifications\MetaLeadFailedNotification;
use App\Notifications\NewMetaLeadNotification;
use App\Services\MetaLeads\MetaLeadAdsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100054 — Leads Fase 3: lead ads da Meta → Centro de Leads.
 *
 * A Meta nunca é chamada: a Graph API é um Http::fake com o fixture
 * tests/Fixtures/meta-leads/graph-lead.json e qualquer outro pedido falha
 * (preventStrayRequests). O webhook é o fixture webhook-leadgen.json, assinado
 * aqui com um segredo de teste.
 */
class MetaLeadAdsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';
    private const LEADGEN = '999000000000301';
    private const GRAPH = 'https://graph.example.test/v21.0/999000000000301*';
    private const FORM_CONSENT_TEXT = 'Aceito receber ofertas da L&F por email (texto do formulário Meta).';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'MarketingDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        config([
            'services.meta_leads.enabled' => true,
            'services.meta_leads.app_secret' => self::SECRET,
            'services.meta_leads.verify_token' => 'test-verify-token',
            'services.meta_leads.page_access_token' => 'test-page-token',
            'services.meta_leads.graph_url' => 'https://graph.example.test',
            'services.meta_leads.api_version' => 'v21.0',
            'services.meta_leads.page_ids' => '',
            'services.meta_leads.form_interests' => '',
            'services.meta_leads.default_interest' => 'seguro',
            'services.meta_leads.marketing_consent_key' => 'marketing_lf',
            'services.meta_leads.consent_texts' => json_encode(['444000000000201' => self::FORM_CONSENT_TEXT]),
        ]);

        Http::preventStrayRequests();
    }

    private function fixture(string $name): string
    {
        return file_get_contents(base_path("tests/Fixtures/meta-leads/{$name}"));
    }

    private function postWebhook(string $body, ?string $signature = 'valid')
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($signature === 'valid') {
            $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256='.hash_hmac('sha256', $body, self::SECRET);
        } elseif ($signature !== null) {
            $headers['HTTP_X_HUB_SIGNATURE_256'] = $signature;
        }

        return $this->call('POST', '/webhooks/meta-leads', [], [], [], $headers, $body);
    }

    private function fakeGraph(?array $lead = null, int $status = 200): void
    {
        Http::fake([
            self::GRAPH => Http::response($lead ?? json_decode($this->fixture('graph-lead.json'), true), $status),
        ]);
    }

    // --- aperto de mão --------------------------------------------------

    public function test_the_handshake_echoes_the_challenge_only_with_the_right_token(): void
    {
        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.verify_token=test-verify-token&hub.challenge=1158201444')
            ->assertOk()
            ->assertSee('1158201444', false)
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();
        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.challenge=1')->assertForbidden();

        config(['services.meta_leads.verify_token' => null]);
        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.verify_token=&hub.challenge=1')->assertForbidden();
    }

    /** Revisão #842 (LOW): um verify token vazio no ambiente nunca abre o aperto de mão. */
    public function test_an_empty_configured_verify_token_never_matches(): void
    {
        config(['services.meta_leads.verify_token' => '']);

        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.verify_token=&hub.challenge=1')->assertForbidden();
        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.challenge=1')->assertForbidden();
        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.verify_token[]=&hub.challenge=1')->assertForbidden();
    }

    /** Revisão #842 (LOW): com a flag desligada o comando nem é agendado a correr. */
    public function test_the_schedule_skips_the_command_with_the_flag_off(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'meta-leads:process'));
        $this->assertNotNull($event);

        $this->assertTrue($event->filtersPass($this->app));
        config(['services.meta_leads.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_with_the_flag_off_both_routes_are_a_404(): void
    {
        config(['services.meta_leads.enabled' => false]);

        $this->get('/webhooks/meta-leads?hub.mode=subscribe&hub.verify_token=test-verify-token&hub.challenge=1')->assertNotFound();
        $this->postWebhook($this->fixture('webhook-leadgen.json'))->assertNotFound();
        $this->assertSame(0, MetaLeadEvent::count());
    }

    public function test_the_flag_is_off_by_default(): void
    {
        $config = require base_path('config/services.php');
        // Sem META_LEADS_ENABLED no ambiente de testes.
        $this->assertFalse($config['meta_leads']['enabled']);
    }

    // --- assinatura -----------------------------------------------------

    public function test_a_missing_or_bad_signature_is_refused_and_records_nothing(): void
    {
        $body = $this->fixture('webhook-leadgen.json');

        $this->postWebhook($body, null)->assertForbidden();
        $this->postWebhook($body, 'sha256='.hash_hmac('sha256', $body, 'another-secret'))->assertForbidden();
        $this->postWebhook($body, 'sha1='.hash_hmac('sha1', $body, self::SECRET))->assertForbidden();
        // Assinado, mas o corpo foi alterado depois.
        $signed = 'sha256='.hash_hmac('sha256', $body, self::SECRET);
        $this->postWebhook(str_replace('999000000000301', '999000000000302', $body), $signed)->assertForbidden();

        config(['services.meta_leads.app_secret' => null]);
        $this->postWebhook($body, 'sha256='.hash_hmac('sha256', $body, ''))->assertForbidden();

        $this->assertSame(0, MetaLeadEvent::count());
    }

    public function test_an_oversized_body_is_refused_before_anything(): void
    {
        $body = json_encode(['object' => 'page', 'pad' => str_repeat('a', 300 * 1024)]);
        $this->postWebhook($body)->assertStatus(413);
        $this->assertSame(0, MetaLeadEvent::count());
    }

    // --- registo idempotente ---------------------------------------------

    public function test_a_signed_leadgen_is_recorded_once_even_when_meta_redelivers(): void
    {
        $body = $this->fixture('webhook-leadgen.json');

        $this->postWebhook($body)->assertOk()->assertJson(['received' => true, 'recorded' => 1]);
        $this->postWebhook($body)->assertOk()->assertJson(['recorded' => 0]);

        $event = MetaLeadEvent::sole();
        $this->assertSame(self::LEADGEN, $event->leadgen_id);
        $this->assertSame('444000000000201', $event->form_id);
        $this->assertSame(MetaLeadEvent::STATUS_PENDING, $event->status);
        // O webhook não lê a Graph: responde já.
        Http::assertNothingSent();
    }

    public function test_other_objects_fields_pages_and_bad_ids_are_not_recorded(): void
    {
        config(['services.meta_leads.page_ids' => '100000000000001']);
        $payload = ['object' => 'page', 'entry' => [['id' => '1', 'changes' => [
            ['field' => 'feed', 'value' => ['leadgen_id' => '1']],
            ['field' => 'leadgen', 'value' => ['leadgen_id' => '../../etc', 'page_id' => '100000000000001']],
            ['field' => 'leadgen', 'value' => ['leadgen_id' => '555', 'page_id' => '200000000000002']],
            ['field' => 'leadgen', 'value' => ['leadgen_id' => '556', 'page_id' => '100000000000001']],
        ]]]];

        $this->postWebhook(json_encode($payload))->assertOk()->assertJson(['recorded' => 1]);
        $this->postWebhook(json_encode(['object' => 'instagram'] + $payload))->assertOk()->assertJson(['recorded' => 0]);

        $this->assertSame(['556'], MetaLeadEvent::pluck('leadgen_id')->all());
    }

    public function test_the_webhook_is_throttled(): void
    {
        $body = $this->fixture('webhook-leadgen.json');
        for ($i = 0; $i < 300; $i++) {
            $this->postWebhook($body, null);
        }
        $this->postWebhook($body)->assertStatus(429);
    }

    // --- tratamento -------------------------------------------------------

    public function test_processing_creates_a_lead_centre_lead_with_consent_and_tells_management(): void
    {
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $this->fakeGraph();
        $this->postWebhook($this->fixture('webhook-leadgen.json'))->assertOk();

        $this->artisan('meta-leads:process')->assertSuccessful();

        $lead = Lead::sole();
        $this->assertSame('centro_lf', $lead->source);
        $this->assertSame(Lead::CHANNEL_META_LEAD_ADS, $lead->capture_channel);
        $this->assertSame('pool', $lead->pool_state);
        $this->assertSame('Marta Exemplo', $lead->name);
        $this->assertSame('marta.exemplo@example.invalid', $lead->email);
        $this->assertSame('912000111', $lead->phone_normalized);
        $this->assertSame('seguro', $lead->interest);
        $this->assertStringContainsString('que seguro procura: Vida Habitação', $lead->notes);

        $event = MetaLeadEvent::sole();
        $this->assertSame(MetaLeadEvent::STATUS_PROCESSED, $event->status);
        $this->assertSame($lead->id, $event->lead_id);

        $consent = MarketingConsent::sole();
        $this->assertSame(MarketingConsent::SOURCE_META_LEAD_ADS, $consent->source);
        $this->assertTrue($consent->consented);
        // Revisão #842 (MED-2): o que aconteceu de facto — o texto do
        // formulário, a hora da Meta, sem IP/UA do nosso servidor.
        $this->assertSame(self::FORM_CONSENT_TEXT, $consent->consent_text);
        $this->assertSame('2026-11-01 09:40:00', $consent->consented_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($consent->ip_address);
        $this->assertNull($consent->user_agent);
        $this->assertSame($lead->getMorphClass(), $consent->consentable_type);
        $this->assertSame($lead->id, (int) $consent->consentable_id);

        Notification::assertSentTo($ceo, NewMetaLeadNotification::class,
            fn ($n) => ($n->toArray($ceo)['data']['detail_url'] ?? null) === route('leads.show', $lead->id));
        Notification::assertNotSentTo($consultant, NewMetaLeadNotification::class);

        // Lida com o token da página e o appsecret_proof.
        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://graph.example.test/v21.0/'.self::LEADGEN)
            && $r->hasHeader('Authorization', 'Bearer test-page-token')
            && $r['appsecret_proof'] === hash_hmac('sha256', 'test-page-token', self::SECRET));
    }

    public function test_the_alert_obeys_the_email_settings_switch(): void
    {
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        EmailNotificationSetting::where('email_notification_type_id', EmailNotificationType::where('key', 'new_meta_lead')->value('id'))
            ->update(['is_enabled' => false]);
        $this->fakeGraph();
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame(1, Lead::count());
        Notification::assertNothingSent();
    }

    public function test_the_alert_email_renders(): void
    {
        $html = view('emails.notifications.new-meta-lead', ['data' => [
            'lead_name' => 'Marta', 'lead_email' => 'm@example.invalid', 'interest' => 'seguro',
            'marketing_consent' => null, 'detail_url' => 'https://app.example/leads/1',
        ]])->render();

        $this->assertStringContainsString('Facebook/Instagram', $html);
        $this->assertStringContainsString('Não perguntado no formulário', $html);
        $this->assertStringContainsString('https://app.example/leads/1', $html);
    }

    public function test_no_consent_is_recorded_when_the_form_did_not_ask(): void
    {
        config(['services.meta_leads.marketing_consent_key' => 'marketing_lf']);
        $lead = json_decode($this->fixture('graph-lead.json'), true);
        unset($lead['custom_disclaimer_responses']);
        $this->fakeGraph($lead);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame(1, Lead::count());
        $this->assertSame(0, MarketingConsent::count());
    }

    public function test_without_the_forms_checkbox_text_no_consent_is_recorded(): void
    {
        config(['services.meta_leads.consent_texts' => json_encode(['outro-formulario' => 'x'])]);
        $this->fakeGraph();
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame(1, Lead::count());
        $this->assertSame(0, MarketingConsent::count());
    }

    public function test_the_checkbox_text_sent_in_the_lead_wins(): void
    {
        config(['services.meta_leads.consent_texts' => '']);
        $lead = json_decode($this->fixture('graph-lead.json'), true);
        $lead['custom_disclaimer_responses'][0]['text'] = 'Frase vinda da Meta.';
        $this->fakeGraph($lead);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame('Frase vinda da Meta.', MarketingConsent::sole()->consent_text);
    }

    /** Revisão #842 (MED-1): uma falha da BD na captura não perde a lead. */
    public function test_a_failed_capture_stays_pending_and_the_rerun_creates_the_lead(): void
    {
        $this->fakeGraph();
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        // A captura falha uma vez (LeadCaptureService engole o erro e devolve null).
        $fail = true;
        Lead::creating(function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new \RuntimeException('SQLSTATE[HY000]: deadlock simulado');
            }
        });

        $this->artisan('meta-leads:process')->assertSuccessful();
        $event = MetaLeadEvent::sole();
        $this->assertSame(MetaLeadEvent::STATUS_PENDING, $event->status);
        $this->assertSame('capture_failed', $event->last_error);
        $this->assertSame(1, $event->attempts);
        $this->assertSame(0, Lead::count());

        // A segunda tentativa espera pelo backoff (1 min).
        $this->artisan('meta-leads:process')->assertSuccessful();
        $this->assertSame(1, $event->fresh()->attempts);
        $this->travel(2)->minutes();
        $this->artisan('meta-leads:process')->assertSuccessful();
        $event->refresh();
        $this->assertSame(MetaLeadEvent::STATUS_PROCESSED, $event->status);
        $this->assertSame(2, $event->attempts);
        $this->assertSame(Lead::sole()->id, $event->lead_id);
    }

    public function test_an_unchecked_box_is_recorded_as_a_decline(): void
    {
        $lead = json_decode($this->fixture('graph-lead.json'), true);
        $lead['custom_disclaimer_responses'][0]['is_checked'] = '';
        $this->fakeGraph($lead);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertFalse(MarketingConsent::sole()->consented);
    }

    public function test_processing_twice_creates_one_lead(): void
    {
        $graph = json_decode($this->fixture('graph-lead.json'), true);
        Http::fake([
            self::GRAPH => Http::response($graph),
            'https://graph.example.test/v21.0/999000000000399*' => Http::response(['id' => '999000000000399'] + $graph),
        ]);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();
        $this->artisan('meta-leads:process')->assertSuccessful();
        // A mesma pessoa noutro anúncio: dedupe por email/telefone, nota na timeline.
        $other = str_replace('999000000000301', '999000000000399', $this->fixture('webhook-leadgen.json'));
        $this->postWebhook($other);
        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame(1, Lead::count());
        $this->assertSame(2, MetaLeadEvent::where('status', MetaLeadEvent::STATUS_PROCESSED)->count());
        Http::assertSentCount(2);
    }

    public function test_a_graph_failure_is_retried_with_backoff_then_given_up_and_management_is_told(): void
    {
        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        Http::fake([self::GRAPH => Http::response(['error' => ['message' => 'Marta Exemplo marta@example.invalid']], 400)]);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $started = now();
        $waited = 0;
        for ($i = 1; $i <= MetaLeadEvent::MAX_ATTEMPTS; $i++) {
            $this->artisan('meta-leads:process')->assertSuccessful();
            $event = MetaLeadEvent::sole();
            $this->assertSame($i, $event->attempts);
            $this->assertSame('graph_http_400', $event->last_error);

            if ($i < MetaLeadEvent::MAX_ATTEMPTS) {
                $this->assertSame(MetaLeadEvent::STATUS_PENDING, $event->status);
                $wait = MetaLeadEvent::BACKOFF_MINUTES[$i - 1];
                $this->assertEqualsWithDelta(now()->addMinutes($wait)->getTimestamp(), $event->next_attempt_at->getTimestamp(), 2);

                // Antes da espera acabar não há nova tentativa.
                $this->travel($wait - 1)->minutes();
                $this->artisan('meta-leads:process')->assertSuccessful();
                $this->assertSame($i, $event->fresh()->attempts, "tentativa {$i}: correu antes do backoff");
                $this->travel(1)->minutes();
                $waited += $wait;
            }
        }

        $this->assertSame(MetaLeadEvent::STATUS_FAILED, $event->status);
        $this->assertNotNull($event->failed_alerted_at);
        $this->assertSame(array_sum(MetaLeadEvent::BACKOFF_MINUTES), $waited, 'as tentativas espalham-se por horas');
        $this->assertGreaterThanOrEqual(5 * 60, $started->diffInMinutes(now()));

        $this->artisan('meta-leads:process')->assertSuccessful();
        Http::assertSentCount(MetaLeadEvent::MAX_ATTEMPTS);
        $this->assertSame(0, Lead::count());

        // O aviso: só ids, pelas Definições de Email, à direção.
        Notification::assertSentTo($ceo, MetaLeadFailedNotification::class, function ($n) use ($ceo, $event) {
            $data = $n->toArray($ceo)['data'];
            $this->assertSame(['event_id', 'leadgen_id', 'form_id', 'ad_id', 'attempts', 'last_error'], array_keys($data));
            $this->assertStringNotContainsString('Marta', json_encode($data));

            return $data['event_id'] === $event->id && $data['leadgen_id'] === self::LEADGEN;
        });
        Notification::assertSentToTimes($ceo, MetaLeadFailedNotification::class, 1);
        Notification::assertNotSentTo($consultant, MetaLeadFailedNotification::class);
    }

    public function test_the_failure_alert_obeys_the_email_settings_switch_and_renders(): void
    {
        $this->assertTrue(EmailNotificationSetting::where('email_notification_type_id', EmailNotificationType::where('key', 'meta_lead_failed')->value('id'))->value('is_enabled'));

        $html = view('emails.notifications.meta-lead-failed', ['data' => [
            'event_id' => 7, 'leadgen_id' => self::LEADGEN, 'form_id' => '1', 'ad_id' => null, 'attempts' => 6, 'last_error' => 'graph_http_400',
        ]])->render();
        $this->assertStringContainsString('meta-leads:retry 7', $html);
        $this->assertStringContainsString(self::LEADGEN, $html);

        Notification::fake();
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        EmailNotificationSetting::where('email_notification_type_id', EmailNotificationType::where('key', 'meta_lead_failed')->value('id'))
            ->update(['is_enabled' => false]);
        Http::fake([self::GRAPH => Http::response([], 500)]);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));
        MetaLeadEvent::query()->update(['attempts' => MetaLeadEvent::MAX_ATTEMPTS - 1]);

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame(MetaLeadEvent::STATUS_FAILED, MetaLeadEvent::sole()->status);
        Notification::assertNothingSent();
    }

    public function test_retry_puts_failed_leads_back_in_the_queue(): void
    {
        $failed = MetaLeadEvent::create(['leadgen_id' => self::LEADGEN, 'status' => MetaLeadEvent::STATUS_FAILED, 'attempts' => 6, 'processed_at' => now(), 'failed_alerted_at' => now(), 'last_error' => 'graph_http_500']);
        $other = MetaLeadEvent::create(['leadgen_id' => '2', 'status' => MetaLeadEvent::STATUS_FAILED, 'attempts' => 6, 'processed_at' => now(), 'failed_alerted_at' => now()]);

        $this->artisan('meta-leads:retry')->assertExitCode(\Illuminate\Console\Command::INVALID);
        $this->artisan('meta-leads:retry', ['ids' => [$failed->id]])->assertSuccessful();

        $failed->refresh();
        $this->assertSame(MetaLeadEvent::STATUS_PENDING, $failed->status);
        $this->assertSame(0, $failed->attempts);
        $this->assertNull($failed->next_attempt_at);
        $this->assertNull($failed->failed_alerted_at);
        $this->assertSame(MetaLeadEvent::STATUS_FAILED, $other->fresh()->status);

        $this->fakeGraph();
        $this->artisan('meta-leads:process')->assertSuccessful();
        $this->assertSame(MetaLeadEvent::STATUS_PROCESSED, $failed->fresh()->status);
        $this->assertSame(1, Lead::count());

        $this->artisan('meta-leads:retry', ['--all' => true])->assertSuccessful();
        $this->assertSame(MetaLeadEvent::STATUS_PENDING, $other->fresh()->status);
    }

    /** Revisão #842 (LOW): a hora da Meta (UTC) grava-se na hora de Lisboa; verão = UTC+1. */
    public function test_meta_times_are_stored_in_the_app_timezone(): void
    {
        // Como em produção (APP_TIMEZONE vazio = Lisboa); o phpunit corre em UTC.
        config(['app.timezone' => 'Europe/Lisbon']);
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Lisbon');
        $this->beforeApplicationDestroyed(fn () => date_default_timezone_set($previous));
        $summer = 1784108400; // 2026-07-15 09:40:00 UTC
        $body = str_replace('1761990000', (string) $summer, $this->fixture('webhook-leadgen.json'));
        $graph = json_decode($this->fixture('graph-lead.json'), true);
        $graph['created_time'] = '2026-07-15T09:40:00+0000';
        $this->fakeGraph($graph);
        $this->postWebhook($body)->assertOk();

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame('2026-07-15 10:40:00', \Illuminate\Support\Facades\DB::table('meta_lead_events')->value('meta_created_at'));
        $this->assertSame('2026-07-15 10:40:00', \Illuminate\Support\Facades\DB::table('marketing_consents')->value('consented_at'));
    }

    public function test_a_lead_without_contact_is_ignored(): void
    {
        $this->fakeGraph(['id' => self::LEADGEN, 'field_data' => [['name' => 'full_name', 'values' => ['Sem Contacto']]]]);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame(MetaLeadEvent::STATUS_IGNORED, MetaLeadEvent::sole()->status);
        $this->assertSame(0, Lead::count());
    }

    public function test_a_graph_body_for_another_lead_is_not_used(): void
    {
        $graph = json_decode($this->fixture('graph-lead.json'), true);
        $graph['id'] = '123';
        $this->fakeGraph($graph);
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        $this->artisan('meta-leads:process')->assertSuccessful();

        $this->assertSame('graph_unexpected_body', MetaLeadEvent::sole()->last_error);
        $this->assertSame(0, Lead::count());
    }

    public function test_the_command_does_nothing_with_the_flag_off_or_without_a_token(): void
    {
        $this->postWebhook($this->fixture('webhook-leadgen.json'));

        config(['services.meta_leads.page_access_token' => null]);
        $this->artisan('meta-leads:process')->assertSuccessful();
        config(['services.meta_leads.page_access_token' => 'test-page-token', 'services.meta_leads.enabled' => false]);
        $this->artisan('meta-leads:process')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(MetaLeadEvent::STATUS_PENDING, MetaLeadEvent::sole()->status);
    }

    public function test_a_form_can_be_mapped_to_an_interest(): void
    {
        config(['services.meta_leads.form_interests' => '444000000000201:financiamento, 1:bogus']);
        $this->assertSame('financiamento', MetaLeadAdsService::interestFor('444000000000201'));
        $this->assertSame('seguro', MetaLeadAdsService::interestFor('1'));
        $this->assertSame('seguro', MetaLeadAdsService::interestFor(null));
    }

    public function test_old_handled_events_are_purged_and_pending_ones_kept(): void
    {
        $old = MetaLeadEvent::create(['leadgen_id' => '1', 'status' => MetaLeadEvent::STATUS_PROCESSED, 'processed_at' => now()->subDays(91)]);
        $recent = MetaLeadEvent::create(['leadgen_id' => '2', 'status' => MetaLeadEvent::STATUS_PROCESSED, 'processed_at' => now()->subDays(10)]);
        $pending = MetaLeadEvent::create(['leadgen_id' => '3', 'status' => MetaLeadEvent::STATUS_PENDING]);

        // Falhadas: só 90 dias depois do aviso; sem aviso registado, ficam.
        $failedOld = MetaLeadEvent::create(['leadgen_id' => '4', 'status' => MetaLeadEvent::STATUS_FAILED, 'processed_at' => now()->subDays(200), 'failed_alerted_at' => now()->subDays(91)]);
        $failedRecent = MetaLeadEvent::create(['leadgen_id' => '5', 'status' => MetaLeadEvent::STATUS_FAILED, 'processed_at' => now()->subDays(200), 'failed_alerted_at' => now()->subDays(10)]);
        $failedUnalerted = MetaLeadEvent::create(['leadgen_id' => '6', 'status' => MetaLeadEvent::STATUS_FAILED, 'processed_at' => now()->subDays(200)]);

        $this->assertSame(2, MetaLeadAdsService::purgeOldEvents());
        $this->assertNull($old->fresh());
        $this->assertNotNull($recent->fresh());
        $this->assertNotNull($pending->fresh());
        $this->assertNull($failedOld->fresh());
        $this->assertNotNull($failedRecent->fresh());
        $this->assertNotNull($failedUnalerted->fresh());
    }
}
