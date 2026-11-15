<?php

namespace Tests\Feature;

use App\Models\PortalRobotRun;
use App\Models\PortalRobotSession;
use App\Models\Proposal;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\MakesPropertyDocsProcesses;
use Tests\TestCase;

/**
 * LF-100706 — os avisos do robô dos portais no Discord lf-alerts: só com a
 * flag ligada e o webhook definido, uma mensagem quando a condição começa e
 * outra quando acaba, e nunca dados do cliente.
 */
class PortalRobotMonitorTest extends TestCase
{
    use MakesPropertyDocsProcesses;
    use RefreshDatabase;

    private const WEBHOOK = 'https://discord.test/api/webhooks/1/abc';

    private bool $streamDown = false;

    /** Discord answers, in order (then 204). */
    private array $discordAnswers = [];

    private Proposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPropertyDocs();
        config([
            'portal_robot.enabled'                 => true,
            'portal_robot.stream.url'              => 'http://stream.test',
            'portal_robot.stream.public_url'       => 'wss://stream.test/ws',
            'portal_robot.stream.secret'           => str_repeat('s', 40),
            'services.rvs_alerts.discord_webhook'  => self::WEBHOOK,
        ]);
        Http::fake([
            'stream.test/healthz' => function () {
                if ($this->streamDown) {
                    throw new ConnectionException('down');
                }

                return Http::response(['ok' => true, 'sessions' => 0]);
            },
            'discord.test/*' => fn () => Http::response('', array_shift($this->discordAnswers) ?? 204),
        ]);
        $this->proposal = $this->makeProcess(stage: 'Documentos requisitados', financingType: 'Financiamento a 100%');
    }

    /** @return array<int, string> */
    private function posts(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_starts_with($pair[0]->url(), 'https://discord.test'))
            ->map(fn ($pair) => (string) $pair[0]['content'])
            ->values()->all();
    }

    private function monitor(array $options = []): void
    {
        $this->artisan('portal-robot:monitor', $options)->assertExitCode(0);
    }

    private function robotSession(array $attributes): PortalRobotSession
    {
        return PortalRobotSession::create($attributes + [
            'uuid'        => (string) Str::uuid(),
            'proposal_id' => $this->proposal->id,
            'portal'      => 'at',
            'documents'   => ['at_irs'],
            'status'      => 'done',
            'expires_at'  => now()->addMinutes(20),
        ]);
    }

    private function robotRun(array $rows, ?string $refusal = null): PortalRobotRun
    {
        return PortalRobotRun::create([
            'proposal_id' => $this->proposal->id,
            'source'      => 'session',
            'status'      => 'failed',
            'refusal'     => $refusal,
            'documents'   => $rows,
        ]);
    }

    public function test_silent_without_the_flag_or_the_webhook(): void
    {
        $this->streamDown = true;
        config(['portal_robot.enabled' => false]);
        $this->monitor();
        $this->monitor();
        config(['portal_robot.enabled' => true, 'services.rvs_alerts.discord_webhook' => '']);
        $this->monitor();
        $this->monitor();

        Http::assertNothingSent();
    }

    public function test_an_unreachable_service_alerts_on_the_second_miss_once_and_then_recovers(): void
    {
        $this->streamDown = true;
        $this->monitor();
        $this->assertSame([], $this->posts(), 'one miss is not an alert');

        $this->monitor();
        $this->monitor();
        $this->assertCount(1, $this->posts());
        $this->assertStringContainsString('a plataforma não chega ao serviço', $this->posts()[0]);
        $this->assertStringNotContainsString('stream.test', $this->posts()[0], 'no internal URL in the alert');

        $this->streamDown = false;
        $this->monitor();
        $this->monitor();
        $this->assertCount(2, $this->posts());
        $this->assertStringContainsString('outra vez acessível', $this->posts()[1]);
    }

    public function test_an_unconfirmed_exit_alerts_once_per_session_with_ids_only(): void
    {
        $this->robotSession(['authenticated_at' => now()->subMinutes(30), 'finished_at' => now()->subMinutes(20), 'exit_logged_at' => now()->subMinutes(10), 'logout_status' => null]);
        // never logged in, sweep-closed: nothing to confirm
        $this->robotSession(['status' => 'expired', 'finished_at' => now()->subMinutes(20), 'exit_logged_at' => now()->subMinutes(10), 'logout_status' => null]);
        // confirmed exit
        $this->robotSession(['authenticated_at' => now()->subMinutes(30), 'exit_logged_at' => now(), 'logout_status' => 'ok']);

        $this->monitor();
        $this->monitor();
        $this->assertCount(1, $this->posts());
        $this->assertStringContainsString('saída não confirmada', $this->posts()[0]);
        $this->assertStringContainsString('processo #' . $this->proposal->id, $this->posts()[0]);

        $failed = $this->robotSession(['authenticated_at' => now(), 'exit_logged_at' => now(), 'logout_status' => 'failed']);
        $this->monitor();
        $this->assertCount(2, $this->posts());
        $this->assertStringContainsString(substr($failed->uuid, 0, 8) . ' · processo', $this->posts()[1]);
        $this->assertStringContainsString('logout falhou', $this->posts()[1]);
        $this->assertSame(1, substr_count($this->posts()[1], '· sessão '), 'only the new session');
    }

    public function test_an_entry_known_only_from_the_history_still_counts_for_an_unconfirmed_exit(): void
    {
        // the `authenticated` callback was lost: result() logged the entry, then `closed` was lost too
        $lostAuth = $this->robotSession(['authenticated_at' => null, 'entry_logged_at' => now()->subMinutes(30), 'finished_at' => now()->subMinutes(20), 'exit_logged_at' => now()->subMinutes(10), 'logout_status' => null]);
        // entered, but the service said there was no portal session to end
        $none = $this->robotSession(['authenticated_at' => now()->subMinutes(30), 'exit_logged_at' => now(), 'logout_status' => 'none']);
        // never entered, nothing to end: not an alert
        $this->robotSession(['status' => 'cancelled', 'exit_logged_at' => now(), 'logout_status' => 'none']);

        $this->monitor();

        $this->assertCount(1, $this->posts());
        $this->assertStringContainsString(substr($lostAuth->uuid, 0, 8), $this->posts()[0]);
        $this->assertStringContainsString(substr($none->uuid, 0, 8), $this->posts()[0]);
        $this->assertSame(2, substr_count($this->posts()[0], '· sessão '));

        $this->monitor(['--digest' => true]);
        $this->assertStringContainsString('saídas não confirmadas / logout falhado: 2', $this->posts()[1]);
    }

    public function test_sessions_that_do_not_open_alert_from_two_in_fifteen_minutes_and_recover(): void
    {
        $one = $this->robotSession(['status' => 'failed', 'reason' => 'start_failed', 'finished_at' => now()->subMinutes(3)]);
        $this->monitor();
        $this->assertSame([], $this->posts());

        $two = $this->robotSession(['status' => 'failed', 'reason' => 'busy', 'finished_at' => now()->subMinute()]);
        $this->monitor();
        $this->monitor();
        $this->assertCount(1, $this->posts());
        $this->assertStringContainsString('sessões que não abrem', $this->posts()[0]);

        $this->travel(20)->minutes();
        $this->monitor();
        $this->assertCount(2, $this->posts());
        $this->assertStringContainsString('sem novas falhas de arranque', $this->posts()[1]);
    }

    public function test_the_same_document_on_an_unexpected_screen_in_two_sessions_means_the_portal_changed(): void
    {
        $this->robotRun([['doc' => 'at_irs', 'robot_status' => 'unexpected_screen', 'outcome' => 'unexpected_screen']]);
        $this->robotRun([['doc' => 'at_domicilio', 'robot_status' => 'unexpected_screen', 'outcome' => 'unexpected_screen']]);
        $this->monitor();
        $this->assertSame([], $this->posts(), 'different documents');

        $this->robotRun([['doc' => 'at_irs', 'robot_status' => 'unexpected_screen', 'outcome' => 'unexpected_screen']]);
        $this->monitor();
        $this->monitor();
        $this->assertCount(1, $this->posts());
        $this->assertStringContainsString('o portal pode ter mudado', $this->posts()[0]);
        $this->assertStringContainsString('at_irs', $this->posts()[0]);

        $this->travel(25)->hours();
        $this->monitor();
        $this->assertCount(2, $this->posts());
        $this->assertStringContainsString('sem ecrãs inesperados', $this->posts()[1]);
    }

    public function test_repeated_identity_refusals_alert_from_three(): void
    {
        $this->robotRun([['doc' => 'at_irs', 'robot_status' => 'ok', 'outcome' => 'identity_mismatch']]);
        $this->robotRun([], 'identity_unknown');
        $this->monitor();
        $this->assertSame([], $this->posts());

        $this->robotRun([], 'identity_mismatch');
        $this->monitor();
        $this->assertCount(1, $this->posts());
        $this->assertStringContainsString('identidade recusada', $this->posts()[0]);
    }

    public function test_a_failed_discord_post_is_retried_on_the_next_round(): void
    {
        $this->discordAnswers = [500];
        $this->robotSession(['authenticated_at' => now(), 'exit_logged_at' => now(), 'logout_status' => 'failed']);

        $this->monitor();
        $this->monitor();
        $this->monitor();

        $discord = Http::recorded()->filter(fn ($pair) => str_starts_with($pair[0]->url(), 'https://discord.test'));
        $this->assertCount(2, $discord, 'the failed post is retried once, then the session counts as alerted');
    }

    public function test_the_digest_counts_sessions_documents_and_email_settings_without_client_data(): void
    {
        $this->robotSession(['status' => 'done', 'reason' => null, 'client_notified_at' => now(), 'authenticated_at' => now(), 'exit_logged_at' => now(), 'logout_status' => 'ok']);
        $this->robotSession(['portal' => 'ss', 'status' => 'failed', 'reason' => 'login_timeout']);
        $this->robotRun([
            ['doc' => 'at_irs', 'robot_status' => 'ok', 'outcome' => 'filed'],
            ['doc' => 'at_domicilio', 'robot_status' => 'not_available', 'outcome' => 'not_available'],
        ]);

        $this->monitor(['--digest' => true]);

        $this->assertCount(1, $this->posts());
        $digest = $this->posts()[0];
        $this->assertStringContainsString('AT: 1 sessões (done 1)', $digest);
        $this->assertStringContainsString('SS: 1 sessões (failed 1)', $digest);
        $this->assertStringContainsString('at_irs 1 ok / 0 falhou', $digest);
        $this->assertStringContainsString('at_domicilio 0 ok / 1 falhou', $digest);
        $this->assertStringContainsString('login_timeout 1', $digest);
        $this->assertStringContainsString('emails de fecho ao cliente: 1 tentados, 0 falhados', $digest);
        $holder = $this->proposal->proposalDetails()->first()->accountHolders()->first();
        foreach (array_filter([$holder?->nif, $holder?->email, $holder?->name]) as $pii) {
            $this->assertStringNotContainsString((string) $pii, $digest);
        }
    }

    public function test_dry_run_prints_without_sending_or_keeping_state(): void
    {
        $this->streamDown = true;
        $this->robotSession(['authenticated_at' => now(), 'exit_logged_at' => now(), 'logout_status' => 'failed']);
        $this->robotSession(['status' => 'failed', 'reason' => 'busy', 'finished_at' => now()]);
        $this->robotSession(['status' => 'failed', 'reason' => 'busy', 'finished_at' => now()]);

        $this->artisan('portal-robot:monitor', ['--dry-run' => true])
            ->expectsOutputToContain('a plataforma não chega ao serviço')
            ->expectsOutputToContain('saída da conta do portal não confirmada')
            ->expectsOutputToContain('sessões que não abrem')
            ->assertExitCode(0);

        $this->assertSame([], $this->posts(), 'nothing reaches Discord');
        foreach (['health', 'exits', 'no_start', 'identity', 'portal_changes'] as $key) {
            $this->assertNull(\App\Support\MailGuardStore::cache()->get('portal_robot_monitor:' . $key), "no state for {$key}");
        }

        // and the real run afterwards still alerts: dry-run did not mark anything as alerted
        $this->monitor();
        $this->assertNotEmpty(collect($this->posts())->filter(fn ($p) => str_contains($p, 'saída da conta do portal não confirmada')));
    }

    public function test_it_is_scheduled_every_five_minutes_and_the_digest_at_eight_lisbon(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'portal-robot:monitor'));

        $this->assertSame(['*/5 * * * *', '0 8 * * *'], $events->pluck('expression')->values()->all());
        $this->assertSame('Europe/Lisbon', $events->last()->timezone);
    }
}
