<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeSupportTicket;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\ProjectsTasksTicketSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * LF-100391 Slice 2, PR-1: a ticket Mida analyses gets its ProjectsTasks card only when a human
 * is needed. Everything else, and every ticket from before Slice 2, keeps today's behaviour.
 * Synthetic data only; the board is Http::fake.
 */
class SupportTicketCardModeTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->author = User::factory()->create(['name' => 'Autor Sintético']);
        $this->author->assignRole('Consultant');
        $this->ceo = User::factory()->create(['name' => 'Gestora Sintética']);
        $this->ceo->assignRole('CEO');
        Notification::fake();
        // No Queue::fake (it would also swallow the after-response push): the Mida job lands in the
        // mida_tickets jobs table and no worker runs it. These tests are about the card.
        config(['mida_ticket_support.enabled' => true,
            'services.projectstasks.tickets_url' => 'https://board.test/api/ingest/tickets',
            'services.projectstasks.tickets_secret' => 'segredo-sintetico',
            'services.projectstasks.tickets_project' => 'lf-seguros']);
    }

    private function boardCreates(string $taskId = 'LF-9001'): void
    {
        Http::fake(['board.test/*' => Http::response(['ok' => true, 'status' => 'created', 'taskId' => $taskId], 201)]);
    }

    private function open(string $category = 'duvida'): SupportTicket
    {
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => $category,
            'title' => 'Como guardo um rascunho?', 'description' => 'Quero guardar e continuar depois.'])
            ->assertSessionHasNoErrors();

        return SupportTicket::where('user_id', $this->author->id)->latest('id')->firstOrFail();
    }

    private function sweep(int $exit = 0): void
    {
        $this->artisan('tickets:sync-projectstasks')->assertExitCode($exit);
    }

    /** A Mida answer the author can give feedback on (what process() writes when it publishes). */
    private function answered(SupportTicket $ticket): SupportTicketComment
    {
        $fingerprint = MidaAutomaticTicketSupport::fingerprint($ticket);
        $comment = new SupportTicketComment;
        $comment->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'synthetic:'.$ticket->id),
            'mida_provenance' => ['kind' => 'answer', 'fingerprint' => $fingerprint, 'rule_id' => null, 'sources' => []],
            'body' => 'Resposta sintética.'])->save();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered',
            'fingerprint' => $fingerprint, 'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => true])]);

        return $comment;
    }

    public function test_an_eligible_ticket_gets_no_card_at_creation_nor_from_the_sweep(): void
    {
        $this->boardCreates();
        $ticket = $this->open();

        $this->assertSame(SupportTicket::CARD_ON_ESCALATION, $ticket->projectstasks_card_mode);
        $this->assertSame('queued', $ticket->mida_automation['state']);
        $this->sweep();
        Http::assertNothingSent();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
    }

    public static function notEligible(): array
    {
        return collect(array_keys(SupportTicket::CATEGORIES))->reject(fn ($c) => $c === 'duvida')
            ->mapWithKeys(fn ($c) => [$c => [$c]])->all();
    }

    #[DataProvider('notEligible')]
    public function test_categories_mida_does_not_analyse_keep_the_card_at_creation(string $category): void
    {
        $this->boardCreates();
        $ticket = $this->open($category);

        $this->assertSame(SupportTicket::CARD_IMMEDIATE, $ticket->projectstasks_card_mode);
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        Http::assertSentCount(1);
    }

    public function test_with_the_flag_off_a_question_keeps_the_card_at_creation(): void
    {
        config(['mida_ticket_support.enabled' => false]);
        $this->boardCreates();
        $ticket = $this->open();

        $this->assertSame(SupportTicket::CARD_IMMEDIATE, $ticket->projectstasks_card_mode);
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_a_ticket_resolved_by_mida_never_gets_a_card(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $comment = $this->answered($ticket);

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id),
            ['comment_id' => $comment->id, 'feedback' => 'resolved'])->assertSessionHasNoErrors();
        $this->sweep();

        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->status);
        Http::assertNothingSent();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
    }

    public function test_not_resolved_hands_the_deferred_ticket_to_a_human_with_a_card(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $comment = $this->answered($ticket);

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id),
            ['comment_id' => $comment->id, 'feedback' => 'unresolved'])->assertSessionHasNoErrors();

        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        Http::assertSentCount(1);
    }

    public static function humanStates(): array
    {
        return ['Mida escalated, failed or needs review' => ['escalated'], 'a human edited it while queued' => ['invalidated']];
    }

    #[DataProvider('humanStates')]
    public function test_a_deferred_ticket_a_human_must_handle_gets_its_card_from_the_sweep(string $state): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => $state])]);

        $this->sweep();

        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        Http::assertSentCount(1);
    }

    public function test_a_manager_status_change_on_a_queued_ticket_creates_the_card(): void
    {
        // The edit invalidates the queued Mida work, so a human now owns the ticket.
        $this->boardCreates();
        $ticket = $this->open();

        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_IN_REVIEW])
            ->assertSessionHasNoErrors();

        $this->assertSame('invalidated', $ticket->fresh()->mida_automation['state']);
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_escalated_at_opens_the_gate(): void
    {
        // Written by PR-2's TicketEscalation; the gate already honours it.
        $this->boardCreates();
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['escalated_at' => now()]);

        $this->sweep();

        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_tickets_from_before_slice_2_keep_their_behaviour(): void
    {
        // NULL card mode (no backfill): an old «Dúvida» without a card is still sent by the sweep.
        $this->boardCreates();
        $old = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Antigo',
            'description' => 'Sintético.', 'status' => SupportTicket::STATUS_OPEN]);
        SupportTicket::whereKey($old->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered'])]);
        $this->assertNull($old->fresh()->projectstasks_card_mode);

        $this->sweep();

        $this->assertSame('LF-9001', $old->fresh()->projectstasks_task_id);
        $this->assertNull($old->fresh()->projectstasks_card_mode);
    }

    public function test_the_sweep_selects_exactly_the_tickets_the_gate_allows(): void
    {
        $this->boardCreates();
        $rows = [];
        foreach ([null, SupportTicket::CARD_IMMEDIATE, SupportTicket::CARD_ON_ESCALATION] as $mode) {
            foreach ([null, 'queued', 'answered', 'escalated', 'invalidated'] as $state) {
                foreach ([null, now()] as $escalatedAt) {
                    $rows[] = SupportTicket::forceCreate(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Sintético',
                        'description' => 'Sintético.', 'status' => SupportTicket::STATUS_OPEN, 'projectstasks_card_mode' => $mode,
                        'mida_automation' => $state ? ['state' => $state] : null, 'escalated_at' => $escalatedAt]);
                }
            }
        }
        $expected = collect($rows)->filter(fn ($t) => ProjectsTasksTicketSync::allowsCard($t->fresh()))->pluck('id')->sort()->values()->all();
        $sql = ProjectsTasksTicketSync::whereAllowsCard(SupportTicket::query())->pluck('id')->sort()->values()->all();
        $this->assertSame($expected, $sql);
        // 30 rows; on_escalation without a human signal: queued/answered/none, no escalated_at = 3 held back.
        $this->assertCount(27, $expected);

        $this->sweep();

        Http::assertSentCount(27);
        $held = collect($rows)->reject(fn ($t) => in_array($t->id, $expected, true));
        $this->assertCount(3, $held);
        foreach ($held as $t) {
            $this->assertNull($t->fresh()->projectstasks_task_id);
        }
    }

    public static function unconfirmed(): array
    {
        return [
            'board down' => [fn () => Http::response(['error' => 'down'], 503)],
            'ok without a taskId' => [fn () => Http::response(['ok' => true], 200)],
            'empty taskId' => [fn () => Http::response(['ok' => true, 'taskId' => ''], 201)],
            'timeout' => [fn () => throw new ConnectionException('timed out')],
        ];
    }

    #[DataProvider('unconfirmed')]
    public function test_an_unconfirmed_push_is_never_taken_as_a_created_card(\Closure $reply): void
    {
        Http::fake(['board.test/*' => fn () => $reply()]);
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated'])]);

        $this->sweep(1);

        $this->assertNull($ticket->fresh()->projectstasks_task_id);
        $this->assertNull($ticket->fresh()->projectstasks_synced_status);
    }

    public function test_a_push_waits_for_the_ticket_lock_and_rereads_the_row(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated'])]);
        $stale = $ticket->fresh();

        // Another push holds the ticket: this one sends nothing and leaves it to the sweep.
        $lock = Cache::lock('projectstasks-ticket:'.$ticket->id, 60);
        $this->assertTrue($lock->get());
        $this->assertFalse(ProjectsTasksTicketSync::push($stale));
        Http::assertNothingSent();
        $lock->release();

        // The first push stores the card; a second one holding the same stale model sends nothing.
        $this->assertTrue(ProjectsTasksTicketSync::push($stale));
        $this->assertTrue(ProjectsTasksTicketSync::push($stale));
        Http::assertSentCount(1);
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_the_gate_is_read_on_the_current_row_not_the_callers_model(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $stale = $ticket->fresh();
        $stale->setRawAttributes([...$stale->getAttributes(), 'mida_automation' => json_encode(['state' => 'escalated'])]);

        // The caller's copy says «escalated»; the row says «queued»: no card.
        $this->assertTrue(ProjectsTasksTicketSync::push($stale));
        Http::assertNothingSent();
    }

    public function test_the_card_mode_never_changes_after_creation(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $old = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Antigo',
            'description' => 'Sintético.', 'status' => SupportTicket::STATUS_OPEN]);

        foreach ([[$ticket, SupportTicket::CARD_IMMEDIATE], [$old, SupportTicket::CARD_ON_ESCALATION]] as [$t, $mode]) {
            try {
                $t->fresh()->forceFill(['projectstasks_card_mode' => $mode])->save();
                $this->fail('the card mode changed');
            } catch (\LogicException) {
            }
        }
        // Ordinary edits keep it.
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED]);
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $old->id), ['status' => SupportTicket::STATUS_RESOLVED]);
        $this->assertSame(SupportTicket::CARD_ON_ESCALATION, $ticket->fresh()->projectstasks_card_mode);
        $this->assertNull($old->fresh()->projectstasks_card_mode);
    }

    public function test_the_card_payload_and_the_pages_are_unchanged(): void
    {
        $this->boardCreates();
        $ticket = $this->open('tecnico');

        Http::assertSent(fn ($request) => array_keys($request->data()) === ['source', 'project', 'event', 'ticket']
            && array_keys($request->data()['ticket']) === ['id', 'reference', 'title', 'category', 'category_label', 'technical',
                'kind', 'status', 'status_label', 'url', 'author_role', 'created_at', 'has_attachment']
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Como guardo')
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Autor Sintético'));
        foreach ([$this->author, $this->ceo] as $viewer) {
            $this->actingAs($viewer)->get(route('tickets.show', $ticket->id))->assertInertia(fn (Assert $page) => $page
                ->missing('ticket.projectstasks_card_mode')->missing('ticket.escalated_at')->missing('ticket.closure_reason'));
        }
    }

    // ── Review of 366f7d5a0: HIGH-1 transitional fail-safe (until PR-4) ──────────────

    /** The Mida job's enqueue throws; every other job (the after-response push) runs for real. */
    private function failingMidaQueue(): void
    {
        $real = app('queue');
        Queue::swap(new class($this->app, $real) extends QueueFake
        {
            public function __construct($app, private $real)
            {
                parent::__construct($app);
            }

            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof AnalyzeSupportTicket) {
                    throw new \RuntimeException('queue down');
                }

                return $this->real->connection('sync')->push($job, $data, $queue);
            }
        });
    }

    /** A real DB error on the UPDATE that would write this Mida state. */
    private function failWriteOf(string $state): void
    {
        DB::beforeExecuting(function (string $sql, array $bindings) use ($state) {
            if (str_starts_with($sql, 'update') && str_contains($sql, 'mida_automation')
                && str_contains(implode('|', array_map('strval', $bindings)), '"state":"'.$state.'"')) {
                throw new \RuntimeException('injected write failure');
            }
        });
    }

    private function assertCardOnlyAfter30Minutes(SupportTicket $ticket, ?string $state): void
    {
        $before = $ticket->fresh()->mida_automation;
        $this->assertSame($state, $before['state'] ?? null);
        $this->travelTo($ticket->created_at->copy()->addMinutes(29)->addSeconds(59));
        $this->sweep();
        Http::assertNothingSent();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);

        $this->travelTo($ticket->created_at->copy()->addMinutes(30));
        $this->sweep();
        Http::assertSentCount(1);
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        // Only the card: the Mida state, comments and notifications are untouched.
        $this->assertSame($before, $ticket->fresh()->mida_automation);
        $this->assertSame(0, $ticket->comments()->count());
        $this->sweep();
        Http::assertSentCount(1);
    }

    public function test_R1_the_queued_write_fails_and_the_card_comes_after_30_minutes(): void
    {
        $this->boardCreates();
        $this->failWriteOf('queued');
        $ticket = $this->open();

        $this->assertNull($ticket->mida_automation);
        $this->assertSame(0, DB::table('jobs')->count(), 'no Mida job exists');
        $this->assertCardOnlyAfter30Minutes($ticket, null);
    }

    public function test_R2_no_worker_and_the_card_comes_after_30_minutes(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        Notification::fake();

        $this->assertCardOnlyAfter30Minutes($ticket, 'queued');
        Notification::assertNothingSent();
    }

    public function test_R3_flag_off_after_creation_even_with_a_worker_gets_the_card_at_once(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        config(['mida_ticket_support.enabled' => false]);
        // A dedicated worker still drains the job: process() returns «done» and leaves «queued».
        $this->artisan('queue:work', ['connection' => 'mida_tickets', '--queue' => 'mida-tickets',
            '--stop-when-empty' => true, '--memory' => 2048])->assertExitCode(0);
        $this->assertSame('queued', $ticket->fresh()->mida_automation['state']);

        $this->sweep();

        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        $this->assertSame('queued', $ticket->fresh()->mida_automation['state']);
    }

    public function test_R3_flag_off_lets_a_direct_push_sync_the_pending_ticket(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->assertFalse(ProjectsTasksTicketSync::allowsCard($ticket->fresh()));
        config(['mida_ticket_support.enabled' => false]);

        $this->assertTrue(ProjectsTasksTicketSync::push($ticket));
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_R4a_an_enqueue_failure_gets_its_card_through_the_fallback(): void
    {
        $this->boardCreates();
        $this->failingMidaQueue();
        $ticket = $this->open();

        $this->assertSame('escalated', $ticket->fresh()->mida_automation['state']);
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_R4b_enqueue_and_fallback_both_fail_and_the_card_comes_after_30_minutes(): void
    {
        $this->boardCreates();
        $this->failingMidaQueue();
        $this->failWriteOf('escalated');
        $ticket = $this->open();

        $this->assertCardOnlyAfter30Minutes($ticket, 'queued');
    }

    public static function closedMeanwhile(): array
    {
        return ['resolvido' => [SupportTicket::STATUS_RESOLVED], 'fechado' => [SupportTicket::STATUS_CLOSED]];
    }

    #[DataProvider('closedMeanwhile')]
    public function test_the_fail_safe_never_creates_a_card_for_a_resolved_or_closed_ticket(string $status): void
    {
        $this->boardCreates();
        $this->failWriteOf('queued');
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['status' => $status]);

        $this->travel(2)->hours();
        $this->sweep();
        config(['mida_ticket_support.enabled' => false]);
        $this->sweep();
        $this->assertTrue(ProjectsTasksTicketSync::push($ticket));

        Http::assertNothingSent();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
    }

    public function test_a_ticket_resolved_while_the_push_waits_for_the_lock_gets_no_card(): void
    {
        // The gate is read again under the lock, right before sending.
        $this->boardCreates();
        $ticket = $this->open();
        $this->travel(31)->minutes();
        $this->assertTrue(ProjectsTasksTicketSync::allowsCard($ticket->fresh()));
        SupportTicket::whereKey($ticket->id)->toBase()->update(['status' => SupportTicket::STATUS_RESOLVED]);

        $this->assertTrue(ProjectsTasksTicketSync::push($ticket));
        Http::assertNothingSent();
    }

    public function test_a_later_mida_answer_keeps_the_card(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->travel(31)->minutes();
        $this->sweep();
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);

        $this->answered($ticket);
        $this->sweep();

        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        $this->assertTrue(ProjectsTasksTicketSync::allowsCard($ticket->fresh()));
        Http::assertSentCount(1);
    }

    public function test_an_answered_ticket_is_never_taken_by_the_fail_safe(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->answered($ticket);
        $this->travel(30)->days();
        $this->sweep();
        config(['mida_ticket_support.enabled' => false]);
        $this->sweep();

        Http::assertNothingSent();
    }

    public function test_two_concurrent_fail_safe_pushes_create_one_card(): void
    {
        $ticket = $this->open();
        $this->travel(31)->minutes();
        $events = [];
        Http::fake(['board.test/*' => function ($request) use ($ticket, &$events) {
            $events[] = $request->data()['event'];
            if (count($events) === 1) {
                // A second process (the sweep) arrives while the first push is in flight.
                $this->assertFalse(ProjectsTasksTicketSync::push($ticket->fresh()));
                $this->artisan('tickets:sync-projectstasks')->assertExitCode(1);
            }

            return Http::response(['ok' => true, 'taskId' => 'LF-9001'], 201);
        }]);

        $this->assertTrue(ProjectsTasksTicketSync::push($ticket->fresh()));
        $this->sweep();

        $this->assertSame(['created'], $events);
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_a_failing_board_keeps_the_fail_safe_ticket_pending_until_one_confirmed_card(): void
    {
        $ticket = $this->open();
        $this->travel(31)->minutes();
        Http::fake(['board.test/*' => Http::sequence()
            ->push(['error' => 'down'], 503)
            ->pushFailedConnection()
            ->push(['ok' => true], 200)
            ->push(['ok' => true, 'taskId' => 'LF-9002'], 201)]);

        foreach ([1, 1, 1] as $exit) {
            $this->sweep($exit);
            $this->assertNull($ticket->fresh()->projectstasks_task_id);
        }
        $this->sweep();
        $this->sweep();

        Http::assertSentCount(4);
        $this->assertSame('LF-9002', $ticket->fresh()->projectstasks_task_id);
        $this->assertSame('queued', $ticket->fresh()->mida_automation['state']);
    }

    public function test_a_fail_safe_card_carries_no_extra_personal_data(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->travel(31)->minutes();
        $this->sweep();

        Http::assertSent(fn ($request) => array_keys($request->data()) === ['source', 'project', 'event', 'ticket']
            && array_keys($request->data()['ticket']) === ['id', 'reference', 'title', 'category', 'category_label', 'technical',
                'kind', 'status', 'status_label', 'url', 'author_role', 'created_at', 'has_attachment']
            && $request->data()['ticket']['title'] === 'Dúvida'
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Como guardo')
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), 'Quero guardar')
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), $this->author->name)
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_UNICODE), $this->author->email));
    }

    // ── Review of 366f7d5a0: LOW-1 PHP/SQL equivalence on invalid and legacy values ───

    public function test_P1_the_php_gate_and_the_sql_filter_agree_on_every_stored_value(): void
    {
        $this->boardCreates();
        $rows = [];
        $modes = [null, '', ' ', 'immediate', 'on_escalation', 'ON_ESCALATION', 'On_Escalation', 'on_escalation ', 'other'];
        $autos = [null, [], ['x' => 1], ['state' => null], ['state' => ['x']], ['state' => 1], ['state' => 'queued'], ['state' => 'QUEUED'],
            ['state' => 'answered'], ['state' => 'escalated'], ['state' => 'ESCALATED'], ['state' => 'invalidated'], ['state' => 'null']];
        $tasks = [null, '', ' ', '  ', "\t", 'LF-1'];
        foreach ($modes as $mode) {
            foreach ($autos as $auto) {
                foreach ($tasks as $task) {
                    foreach ([SupportTicket::STATUS_OPEN, SupportTicket::STATUS_RESOLVED, 'ABERTO'] as $status) {
                        foreach ([0, 45] as $ageMinutes) {
                            $rows[] = ['created_at' => now()->subMinutes($ageMinutes), 'user_id' => $this->author->id, 'category' => 'duvida',
                                'title' => 'S', 'description' => 'S', 'status' => $status, 'projectstasks_card_mode' => $mode,
                                'mida_automation' => $auto === null ? null : json_encode($auto), 'projectstasks_task_id' => $task,
                                'updated_at' => now()];
                        }
                    }
                }
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('support_tickets')->insert($chunk);
        }
        foreach ([true, false] as $flag) {
            config(['mida_ticket_support.enabled' => $flag]);
            $php = SupportTicket::query()->get()->filter(fn ($t) => ProjectsTasksTicketSync::allowsCard($t))->pluck('id')->sort()->values()->all();
            $sql = ProjectsTasksTicketSync::whereAllowsCard(SupportTicket::query())->pluck('id')->sort()->values()->all();
            $diff = array_values(array_merge(array_diff($php, $sql), array_diff($sql, $php)));
            $this->assertSame([], $diff, 'flag '.($flag ? 'on' : 'off').': '.json_encode(DB::table('support_tickets')->whereIn('id', array_slice($diff, 0, 5))
                ->get(['projectstasks_card_mode', 'mida_automation', 'projectstasks_task_id', 'status', 'created_at'])));
        }
        // Valid modes keep their meaning: only the exact `on_escalation` defers.
        $deferred = SupportTicket::query()->get()->filter(fn ($t) => ! ProjectsTasksTicketSync::allowsCard($t));
        $this->assertNotEmpty($deferred);
        $this->assertSame([SupportTicket::CARD_ON_ESCALATION], $deferred->pluck('projectstasks_card_mode')->unique()->values()->all());
    }
}
