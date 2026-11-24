<?php

namespace Tests\Feature;

use App\Notifications\BaseNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * LF-100912 — queue hygiene, ahead of any queue worker being switched on.
 *
 * LOW-1: failed_jobs (full exception text and trace) is pruned daily.
 * LOW-2: a queued client notification (token links, personal data) is stored
 *        encrypted in `jobs`, not in clear text.
 */
class QueueHygieneTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_jobs_are_pruned_daily_after_30_days(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'queue:prune-failed'));

        $this->assertNotNull($event, 'queue:prune-failed is scheduled');
        $this->assertStringContainsString('--hours=720', $event->command);
        $this->assertSame('25 4 * * *', $event->expression);
    }

    public function test_a_queued_notification_is_stored_encrypted(): void
    {
        config(['queue.default' => 'database']);
        $secret = 'https://lf.test/rgpd/TOKEN-'.str_repeat('q', 40);

        Notification::route('mail', 'cliente@test.local')
            ->notify(new QueueHygieneProbeNotification(['signing_url' => $secret, 'client_name' => 'Maria Secreta']));

        $payload = DB::table('jobs')->value('payload');
        $this->assertNotNull($payload, 'the notification went to the jobs table');
        $this->assertStringNotContainsString('TOKEN-', $payload);
        $this->assertStringNotContainsString('Maria Secreta', $payload);

        // And it is still a job the worker can read (encrypted, not lost).
        $command = json_decode($payload, true)['data']['command'];
        $this->assertStringContainsString('TOKEN-', decrypt($command, false));
    }
}

/** A real BaseNotification subclass: only the abstract hooks are filled in. */
class QueueHygieneProbeNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        return ['mail'];
    }

    protected function getSubject(): string
    {
        return 'Teste';
    }

    protected function getView(): string
    {
        return 'emails.notifications.generic';
    }

    protected function getTypeKey(): string
    {
        return 'queue_hygiene_probe';
    }
}
