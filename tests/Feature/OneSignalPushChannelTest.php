<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\Channels\OneSignalChannel;
use App\Notifications\NewCreditSimulationLeadNotification;
use App\Notifications\ProcessNoteAddedNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1468 — push (OneSignal) como 3.º canal, ligado por tipo nas Definições de
 * Email, só em produção, sem dados do cliente.
 */
class OneSignalPushChannelTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = 'Maria Confidencial Titular';
    private const NOTE = 'texto privado do cliente 987654321';

    /** A resposta do OneSignal falso (o Http::fake fica com o primeiro stub que casa). */
    private ?\Closure $oneSignal = null;

    /** As opções (timeouts) do último pedido ao OneSignal falso. */
    private array $lastOptions = [];

    /**
     * Pedidos que chegaram ao OneSignal falso, incluindo os que «falharam na
     * rede»: um ConnectionException lançado pelo fake não fica no
     * Http::recorded(), por isso o assertSentCount não os conta.
     */
    private int $oneSignalCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('CEO', 'web');
        $this->seed(EmailNotificationTypesSeeder::class);
        Mail::fake();
        Http::preventStrayRequests();
        // O push corre no terminate() (defer): por omissão corre já; o teste
        // do adiamento chama withDefer().
        $this->withoutDefer();
        Http::fake(['api.onesignal.com/*' => function ($request, $options = []) {
            $this->lastOptions = $options;
            $this->oneSignalCalls++;

            return $this->oneSignal ? ($this->oneSignal)() : Http::response(['id' => 'abc-123'], 200);
        }]);
    }

    /** O servidor de produção: APP_ENV=production, APP_URL lfimovida.pt, chave presente. */
    private function asProduction(): void
    {
        $this->app['env'] = 'production';
        config([
            'app.url' => 'https://lfimovida.pt',
            'services.onesignal.rest_key' => 'test-rest-key',
        ]);
    }

    private function push(string $key, bool $on, bool $enabled = true): void
    {
        $type = EmailNotificationType::where('key', $key)->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)
            ->update(['push_enabled' => $on, 'is_enabled' => $enabled]);
    }

    private function noteNotification(?Proposal $proposal = null): ProcessNoteAddedNotification
    {
        return new ProcessNoteAddedNotification([
            'proposal_id' => $proposal?->id ?? 1,
            'proposal_number' => $proposal?->number ?? 'LFS.10.042',
            'client_name' => self::CLIENT,
            'author_name' => 'Autor',
            'note' => self::NOTE,
        ], $proposal);
    }

    private function user(): User
    {
        $u = User::factory()->create();
        $u->assignRole('CEO');

        return $u;
    }

    public function test_push_on_sends_one_call_to_the_users_external_id_with_the_link_in_data(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $user = $this->user();
        $proposal = Proposal::factory()->create(['number' => 'LFS.10.042']);

        $user->notify($this->noteNotification($proposal));

        Http::assertSentCount(1);
        $notificationId = $user->notifications()->firstOrFail()->id;
        Http::assertSent(function (Request $r) use ($user, $notificationId) {
            $body = $r->data();

            return $r->url() === 'https://api.onesignal.com/notifications'
                && $r->method() === 'POST'
                && $r->hasHeader('Authorization', 'Key test-rest-key')
                && $body['app_id'] === 'c5dac825-5bd0-4508-bcc1-859820e3d54e'
                && $body['target_channel'] === 'push'
                && $body['include_aliases'] === ['external_id' => [(string) $user->id]]
                && $body['data'] === ['url' => 'https://lfimovida.pt/notificacoes?id=' . $notificationId]
                && ! array_key_exists('url', $body)
                && ! array_key_exists('web_url', $body)
                && ! array_key_exists('app_url', $body)
                && str_contains($body['contents']['pt'], 'LFS.10.042');
        });
        // O push não tirou o email nem o sininho.
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_push_off_sends_nothing(): void
    {
        $this->asProduction();
        $this->push('process_note_added', false);

        $this->user()->notify($this->noteNotification());

        Http::assertNothingSent();
    }

    public function test_type_disabled_sends_no_push_even_with_push_on(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true, enabled: false);

        $this->user()->notify($this->noteNotification());

        Http::assertNothingSent();
    }

    public function test_outside_production_nothing_is_sent_and_nothing_fails(): void
    {
        $this->asProduction();
        $this->app['env'] = 'local';
        $this->push('process_note_added', true);
        $user = $this->user();

        $user->notify($this->noteNotification());

        Http::assertNothingSent();
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_production_env_on_another_host_sends_nothing(): void
    {
        // O DEV é uma cópia de prod: mesmo com APP_ENV=production e a chave,
        // um APP_URL que não é lfimovida.pt não envia.
        $this->asProduction();
        config(['app.url' => 'https://lf.outsmartis.dev']);
        $this->push('process_note_added', true);

        $this->user()->notify($this->noteNotification());

        Http::assertNothingSent();
    }

    public function test_without_the_rest_key_nothing_is_sent_and_nothing_fails(): void
    {
        $this->asProduction();
        config(['services.onesignal.rest_key' => null]);
        $this->push('process_note_added', true);
        $user = $this->user();

        $user->notify($this->noteNotification());

        Http::assertNothingSent();
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_rgpd_withdrawn_process_sends_no_push(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $proposal = Proposal::factory()->create(['number' => 'LFS.10.043', 'stage' => 'Recusado RGPD']);

        // Pelo via() (dispatch) ...
        $this->user()->notify($this->noteNotification($proposal));
        // ... e pelo shouldSend() (job que já estava na fila com o canal escolhido).
        $this->user()->notifyNow($this->noteNotification($proposal), [OneSignalChannel::class]);

        Http::assertNothingSent();
    }

    public function test_payload_never_carries_client_text_or_names(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $this->push('new_credit_simulation_lead', true);
        $user = $this->user();

        $lead = new NewCreditSimulationLeadNotification(['lead_name' => self::CLIENT]);
        // A premissa: o assunto (título do sininho) leva o nome do lead.
        $this->assertStringContainsString(self::CLIENT, $lead->logSubject());

        $user->notify($this->noteNotification());
        $user->notify($lead);

        Http::assertSentCount(2);
        Http::assertSent(function (Request $r) {
            $json = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return ! str_contains($json, 'Confidencial')
                && ! str_contains($json, '987654321')
                && ! str_contains($json, 'Autor');
        });
        Http::assertNotSent(function (Request $r) {
            $json = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($json, 'Confidencial') || str_contains($json, '987654321');
        });
    }

    public function test_a_free_text_number_never_reaches_the_push(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);

        $n = new ProcessNoteAddedNotification([
            'proposal_number' => self::CLIENT,
            'client_name' => self::CLIENT,
            'author_name' => 'Autor',
            'note' => self::NOTE,
        ]);
        $this->user()->notify($n);

        Http::assertNotSent(fn (Request $r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'Confidencial'));
        Http::assertSentCount(1);
    }

    public function test_401_is_a_logged_skip_and_mail_and_bell_still_go(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $this->oneSignal = fn () => Http::response(['errors' => ['nope']], 401);
        Log::spy();
        $user = $this->user();

        $user->notify($this->noteNotification());

        Http::assertSentCount(1);
        $this->assertSame(1, $user->notifications()->count());
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'allowlist') && ($ctx['status'] ?? null) === 401
                && ! str_contains(json_encode($ctx), 'Confidencial'))
            ->once();
    }

    public function test_a_network_failure_never_blocks_the_bell(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $calls = 0;
        $this->oneSignal = function () use (&$calls) {
            $calls++;
            throw new \Illuminate\Http\Client\ConnectionException('down');
        };
        $user = $this->user();

        $user->notify($this->noteNotification());

        $this->assertSame(1, $calls, 'o push foi tentado');
        $this->assertSame(1, $user->notifications()->count());
    }

    public function test_the_same_notification_is_pushed_once_per_user(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $user = $this->user();
        $n = $this->noteNotification();
        $n->id = (string) \Illuminate\Support\Str::uuid();

        $user->notifyNow($n, [OneSignalChannel::class]);
        $user->notifyNow($n, [OneSignalChannel::class]);

        Http::assertSentCount(1);
    }

    public function test_email_only_recipients_never_get_push(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);

        \Illuminate\Support\Facades\Notification::route('mail', 'someone@example.com')
            ->notify($this->noteNotification());

        Http::assertNothingSent();
    }

    public function test_push_test_command_refuses_outside_production(): void
    {
        config(['services.onesignal.rest_key' => 'test-rest-key']);
        $user = $this->user();

        $this->artisan('push:test', ['user' => $user->id])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_push_test_command_names_the_breaker_instead_of_blaming_the_key(): void
    {
        $this->asProduction();
        $user = $this->user();
        \Illuminate\Support\Facades\Cache::put(\App\Services\OneSignalPushService::DOWN_KEY, '2026-10-06T02:00:00+01:00', 60);

        $this->artisan('push:test', ['user' => $user->id])
            ->expectsOutputToContain('indisponível até 2026-10-06T02:00:00+01:00')
            ->expectsOutputToContain('cache:forget onesignal:down')
            ->doesntExpectOutputToContain('recusou a chave')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_push_test_command_sends_in_production(): void
    {
        $this->asProduction();
        $user = $this->user();

        $this->artisan('push:test', ['user' => $user->id, '--title' => 'Olá'])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->data()['include_aliases'] === ['external_id' => [(string) $user->id]]
            && $r->data()['headings']['pt'] === 'Olá'
            && $r->data()['data'] === ['url' => 'https://lfimovida.pt/notificacoes']
            && ! array_key_exists('url', $r->data()));
    }

    public function test_push_flag_is_saved_through_the_single_and_bulk_endpoints(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $admin = $this->user();
        $type = EmailNotificationType::where('key', 'process_note_added')->firstOrFail();
        $this->assertFalse($type->setting()->first()->push_enabled, 'desligado por omissão');
        $base = ['is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => ['CEO']];

        $this->actingAs($admin)->put(route('admin.email-settings.update', $type->id), $base + ['push_enabled' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue($type->setting()->first()->push_enabled);

        $this->actingAs($admin)->put(route('admin.email-settings.update', $type->id), $base)
            ->assertSessionHasNoErrors();
        $this->assertFalse($type->setting()->first()->push_enabled, 'ausente = desligado');

        $this->actingAs($admin)->post(route('admin.email-settings.bulk-update'), [
            'settings' => [$base + ['id' => $type->id, 'push_enabled' => true]],
        ])->assertSessionHasNoErrors();
        $this->assertTrue($type->setting()->first()->push_enabled);

        $this->actingAs($admin)->post(route('admin.email-settings.bulk-update'), [
            'settings' => [$base + ['id' => $type->id]],
        ])->assertSessionHasNoErrors();
        $this->assertFalse($type->setting()->first()->push_enabled);

        $this->actingAs($admin)->get(route('admin.email-settings.index'))
            ->assertInertia(fn ($page) => $page->where(
                'notificationTypes',
                fn ($types) => collect($types)->firstWhere('key', 'process_note_added')['setting']['push_enabled'] === false
            ));
    }

    public function test_the_push_runs_at_terminate_even_when_the_response_is_an_error(): void
    {
        // Pelo kernel a sério: o pedido notifica e responde 422. O push não sai
        // dentro do controller, sai no terminate(), e sai apesar do 4xx
        // (always: true; sem isso o Laravel descarta o defer num erro).
        $this->withDefer();
        $this->asProduction();
        $this->push('process_note_added', true);
        $user = $this->user();
        $sentInsideTheController = null;

        \Illuminate\Support\Facades\Route::get('/__lf1468-push-probe', function () use ($user, &$sentInsideTheController) {
            $user->notify($this->noteNotification());
            $sentInsideTheController = count(Http::recorded());

            return response('erro de validação', 422);
        });

        // Em mod_php a resposta tem de se auto-delimitar para o browser não
        // esperar pelos envios (ReleaseClientEarly).
        \App\Support\ReleaseClientEarly::$sapi = 'apache2handler';
        try {
            $response = $this->get('/__lf1468-push-probe')->assertStatus(422);
        } finally {
            \App\Support\ReleaseClientEarly::$sapi = null;
        }

        $this->assertSame(0, $sentInsideTheController, 'nada sai dentro do controller');
        Http::assertSentCount(1);
        $this->assertSame(1, $user->notifications()->count());
        $response->assertHeader('Content-Length', (string) strlen('erro de validação'));
        $response->assertHeader('Connection', 'close');
    }

    public function test_a_connection_failure_trips_the_breaker_and_the_next_push_is_skipped(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $this->oneSignal = fn () => throw new \Illuminate\Http\Client\ConnectionException('down ' . self::CLIENT);
        Log::spy();
        $user = $this->user();

        $user->notify($this->noteNotification());
        $user->notify($this->noteNotification());
        $this->user()->notify($this->noteNotification());

        $this->assertSame(1, $this->oneSignalCalls, 'só o primeiro tentou; os outros saltaram');
        $this->assertSame(2, $user->notifications()->count(), 'o sininho continua');
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'sem resposta')
                && ($ctx['error'] ?? null) === \Illuminate\Http\Client\ConnectionException::class
                && ! str_contains(json_encode($ctx), 'Confidencial'))
            ->once();
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'indisponível até')
                && array_keys($ctx) === ['user_id', 'type', 'notification_id']
                && ! str_contains($msg . json_encode($ctx), 'Confidencial'))
            ->twice();
    }

    public function test_a_5xx_trips_the_breaker(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $this->oneSignal = fn () => Http::response(['errors' => ['boom']], 503);
        $user = $this->user();

        $user->notify($this->noteNotification());
        $user->notify($this->noteNotification());

        Http::assertSentCount(1);
        $this->assertNotNull(\Illuminate\Support\Facades\Cache::get(\App\Services\OneSignalPushService::DOWN_KEY));
    }

    public function test_a_4xx_does_not_trip_the_breaker(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $this->oneSignal = fn () => Http::response(['errors' => ['bad payload']], 400);
        $user = $this->user();

        $user->notify($this->noteNotification());
        $user->notify($this->noteNotification());

        Http::assertSentCount(2);
        $this->assertNull(\Illuminate\Support\Facades\Cache::get(\App\Services\OneSignalPushService::DOWN_KEY));
    }

    public function test_sends_resume_after_the_breaker_expires(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);
        $down = true;
        $this->oneSignal = function () use (&$down) {
            if ($down) {
                throw new \Illuminate\Http\Client\ConnectionException('down');
            }

            return Http::response(['id' => 'abc-123'], 200);
        };
        $user = $this->user();

        $user->notify($this->noteNotification());
        $user->notify($this->noteNotification());
        $this->assertSame(1, $this->oneSignalCalls);

        $down = false;
        $this->travel(\App\Services\OneSignalPushService::DOWN_SECONDS + 1)->seconds();
        $user->notify($this->noteNotification());

        $this->assertSame(2, $this->oneSignalCalls, 'expirado o disjuntor, volta a enviar');
        Http::assertSentCount(1);
        $this->assertNull(\Illuminate\Support\Facades\Cache::get(\App\Services\OneSignalPushService::DOWN_KEY));
    }

    public function test_the_call_has_short_timeouts(): void
    {
        $this->asProduction();
        $this->push('process_note_added', true);

        $this->user()->notify($this->noteNotification());

        $this->assertSame(2, $this->lastOptions['connect_timeout'] ?? null);
        $this->assertSame(3, $this->lastOptions['timeout'] ?? null);
    }

    public function test_the_title_drops_the_parenthesised_suffix_of_the_type_name(): void
    {
        $this->asProduction();
        $user = $this->user();
        EmailNotificationType::where('key', 'process_note_added')->update(['name' => 'Nova Nota (Notificação ao Staff)']);

        $this->assertSame('Nova Nota', $this->noteNotification()->toPush($user)['title']);
    }

    public function test_the_bell_link_opens_an_old_notification_and_marks_it_read(): void
    {
        $user = $this->user();
        for ($i = 0; $i < 25; $i++) {
            $user->notify($this->noteNotification());
        }
        $old = $user->notifications()->firstOrFail();
        $old->forceFill(['created_at' => now()->subYear()])->save();

        $this->actingAs($user)->get(route('notifications.index', ['id' => $old->id]))
            ->assertInertia(fn ($page) => $page
                ->where('highlightId', $old->id)
                ->where('notifications.data', fn ($rows) => collect($rows)->pluck('id')->contains($old->id)));

        $this->assertNotNull($old->fresh()->read_at);
    }

    public function test_a_foreign_notification_id_is_ignored_without_a_leak(): void
    {
        $user = $this->user();
        $other = $this->user();
        $other->notify($this->noteNotification());
        $foreign = $other->notifications()->firstOrFail();

        $this->actingAs($user)->get(route('notifications.index', ['id' => $foreign->id]))
            ->assertInertia(fn ($page) => $page
                ->where('highlightId', null)
                ->where('notifications.data', fn ($rows) => ! collect($rows)->pluck('id')->contains($foreign->id)));

        $this->assertNull($foreign->fresh()->read_at);
    }
}
