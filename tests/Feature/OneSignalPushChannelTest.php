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

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('CEO', 'web');
        $this->seed(EmailNotificationTypesSeeder::class);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(['api.onesignal.com/*' => fn () => $this->oneSignal
            ? ($this->oneSignal)()
            : Http::response(['id' => 'abc-123'], 200)]);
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
}
