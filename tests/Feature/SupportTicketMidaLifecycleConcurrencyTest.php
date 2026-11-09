<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\Tickets\TicketEscalation;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Support\MidaTestDatabase;
use Tests\TestCase;

/**
 * LF-100391 PR-4: the lifecycle command against other processes with their own connections and
 * committed rows (no test transaction): parallel schedulers, and the author replying at the
 * same moment. Needs LF_TEST_DATABASE (a disposable test_ database).
 */
class SupportTicketMidaLifecycleConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private bool $isolatedDatabaseConfirmed = false;

    private User $author;

    protected function beforeTruncatingDatabase(): void
    {
        MidaTestDatabase::confirm(app());
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->author = User::factory()->create();
        $this->author->assignRole('Consultant');
        User::factory()->create()->assignRole('CEO');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            RefreshDatabaseState::$migrated = false;
            parent::tearDown();
        }
    }

    /** A deferred ticket whose Mida answer was published $hours of real time ago. */
    private function answered(int $hours): SupportTicket
    {
        $ticket = new SupportTicket;
        $ticket->forceFill(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Dúvida sintética',
            'description' => 'Texto sintético.', 'status' => SupportTicket::STATUS_OPEN,
            'projectstasks_card_mode' => SupportTicket::CARD_ON_ESCALATION])->save();
        $answer = new SupportTicketComment;
        $answer->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'c'.$ticket->id),
            'mida_provenance' => ['kind' => 'answer', 'fingerprint' => 'fp'.$ticket->id], 'body' => 'Resposta sintética.'])->save();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered',
            'fingerprint' => 'fp'.$ticket->id, 'completed_at' => now()->subHours($hours)->subMinute()->toISOString(),
            'notified' => true, 'author_informed' => true])]);

        return $ticket;
    }

    private function worker(string ...$args): Process
    {
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/TicketLifecycleWorker.php'), ...$args], base_path(),
            MidaTestDatabase::workerEnvironment(app()), timeout: 60);
        $process->start();

        return $process;
    }

    private function waitFor(Process $process, string $marker): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getOutput(), $marker) && $process->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertStringContainsString($marker, $process->getOutput(), $process->getErrorOutput());
    }

    private function reminderRows(int $ticketId): int
    {
        return DB::table('notifications')->where('notifiable_id', $this->author->id)
            ->where('data->type', SupportTicketSiteAlertNotification::REMINDER)
            ->where('data->data->ticket_id', $ticketId)->count();
    }

    public function test_parallel_schedulers_send_one_reminder_per_ticket(): void
    {
        $tickets = collect(range(1, 15))->map(fn () => $this->answered(121));
        $start = (string) (microtime(true) + 1.5);
        $workers = [$this->worker('command', $start), $this->worker('command', $start), $this->worker('command', $start)];

        foreach ($workers as $w) {
            $w->wait();
            $this->assertStringContainsString('EXIT 0', $w->getOutput(), $w->getErrorOutput());
        }

        foreach ($tickets as $ticket) {
            $this->assertSame(1, $this->reminderRows($ticket->id), "ticket {$ticket->id}");
            $this->assertNotNull($ticket->fresh()->mida_automation['reminded_at'] ?? null);
            $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
        }
    }

    public function test_parallel_schedulers_close_each_ticket_once(): void
    {
        $tickets = collect(range(1, 15))->map(fn () => $this->answered(169));
        $start = (string) (microtime(true) + 1.5);
        $workers = [$this->worker('command', $start), $this->worker('command', $start), $this->worker('command', $start)];

        foreach ($workers as $w) {
            $w->wait();
            $this->assertStringContainsString('EXIT 0', $w->getOutput(), $w->getErrorOutput());
        }

        foreach ($tickets as $ticket) {
            $this->assertSame('no_reply', $ticket->fresh()->closure_reason);
            $this->assertSame(1, $ticket->comments()->where('status_to', SupportTicket::STATUS_CLOSED)->count());
            $this->assertSame(0, $this->reminderRows($ticket->id), 'late: no reminder');
        }
    }

    public function test_an_author_reply_holding_the_row_wins_over_the_closure(): void
    {
        $ticket = $this->answered(169);
        $worker = $this->worker('hold-reply', (string) $ticket->id, '2');
        $this->waitFor($worker, 'HOLDING');

        $started = microtime(true);
        Artisan::call('tickets:close-unanswered-mida');
        $waited = microtime(true) - $started;
        $worker->wait();

        $this->assertStringContainsString('REPLIED', $worker->getOutput(), $worker->getErrorOutput());
        $this->assertGreaterThan(1.0, $waited, 'the command waited for the row lock');
        $fresh = $ticket->fresh();
        $this->assertSame(SupportTicket::STATUS_OPEN, $fresh->status);
        $this->assertNull($fresh->closure_reason);
        $this->assertSame(TicketEscalation::AUTHOR_COMMENT, $fresh->escalation_reason);
        $this->assertSame(0, $this->reminderRows($ticket->id));
    }

    public function test_an_author_reply_arriving_during_the_closure_is_refused(): void
    {
        $ticket = $this->answered(169);
        DB::beginTransaction();
        try {
            // The closure holds the row; the author's reply starts meanwhile and must wait.
            SupportTicket::whereKey($ticket->id)->lockForUpdate()->first();
            $worker = $this->worker('reply', (string) $ticket->id);
            usleep(800_000);
            $this->assertTrue($worker->isRunning(), 'the reply waits for the row lock');
            Artisan::call('tickets:close-unanswered-mida');
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $worker->wait();

        $this->assertStringContainsString('REFUSED', $worker->getOutput(), $worker->getErrorOutput());
        $this->assertSame('no_reply', $ticket->fresh()->closure_reason);
        $this->assertNull($ticket->fresh()->escalated_at);
        $this->assertSame(0, $ticket->comments()->whereNotNull('user_id')->count());
    }
}
