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
        // PR-3 (D4): taking it into review hands the queued ticket to a human (manager_status).
        $this->boardCreates();
        $ticket = $this->open();

        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_IN_REVIEW])
            ->assertSessionHasNoErrors();

        $this->assertSame('escalated', $ticket->fresh()->mida_automation['state']);
        $this->assertSame('manager_status', $ticket->fresh()->escalation_reason);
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

    public function test_the_sweep_sends_exactly_the_tickets_the_rule_allows(): void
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
        // The SQL only narrows: it keeps every ticket the rule allows (here, all 30: they are open).
        $prefilter = ProjectsTasksTicketSync::whereMaySync(SupportTicket::query())->pluck('id')->all();
        $this->assertSame([], array_values(array_diff($expected, $prefilter)));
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

    // ── Review of 366f7d5a0 (LOW-1) and 7e18c8d0b (LOW-5): one rule, the SQL only narrows ──

    public function test_P1_the_sweep_prefilter_keeps_every_ticket_the_rule_would_send(): void
    {
        $this->boardCreates();
        $rows = [];
        $modes = [null, '', ' ', 'immediate', 'on_escalation', 'ON_ESCALATION', 'On_Escalation', 'on_escalation ', 'other'];
        // Raw JSON, duplicate keys included (PHP keeps the last one).
        $autos = [null, '[]', '{"x":1}', '{"state":null}', '{"state":["x"]}', '{"state":1}', '{"state":"queued"}', '{"state":"QUEUED"}',
            '{"state":"answered"}', '{"state":"escalated"}', '{"state":"ESCALATED"}', '{"state":"invalidated"}', '{"state":"null"}',
            '{"state":"answered","state":"escalated"}', '{"state":"escalated","state":"answered"}'];
        $tasks = [null, '', ' ', "\t", "\u{00A0}", "\u{2003}", "\u{200B}", "LF-1\u{0007}", "LF\u{0000}1", ' LF-1', 'LF-1', 'TK_1.a:b', 'ação-1'];
        foreach ($modes as $mode) {
            foreach ($autos as $auto) {
                foreach ($tasks as $task) {
                    foreach ([SupportTicket::STATUS_OPEN, SupportTicket::STATUS_RESOLVED, 'ABERTO'] as $status) {
                        foreach ([null, 'same'] as $synced) {
                            $rows[] = ['created_at' => now()->subMinutes(45)->format('Y-m-d H:i:s'), 'updated_at' => now()->format('Y-m-d H:i:s'),
                                'user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'S', 'description' => 'S', 'status' => $status,
                                'projectstasks_card_mode' => $mode, 'mida_automation' => $auto, 'projectstasks_task_id' => $task,
                                'projectstasks_synced_status' => $synced ? $status : null];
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
            $sendable = SupportTicket::query()->get()
                ->filter(fn ($t) => ProjectsTasksTicketSync::allowsCard($t) && ProjectsTasksTicketSync::needsSync($t))->pluck('id')->all();
            $prefilter = ProjectsTasksTicketSync::whereMaySync(SupportTicket::query())->pluck('id')->all();
            $missed = array_values(array_diff($sendable, $prefilter));
            $this->assertSame([], $missed, 'flag '.($flag ? 'on' : 'off').': '.json_encode(DB::table('support_tickets')->whereIn('id', array_slice($missed, 0, 5))
                ->get(['projectstasks_card_mode', 'mida_automation', 'projectstasks_task_id', 'status', 'projectstasks_synced_status'])));
        }
        // Valid modes keep their meaning: only the exact `on_escalation` defers.
        $deferred = SupportTicket::query()->get()->filter(fn ($t) => ! ProjectsTasksTicketSync::allowsCard($t));
        $this->assertNotEmpty($deferred);
        $this->assertSame([SupportTicket::CARD_ON_ESCALATION], $deferred->pluck('projectstasks_card_mode')->unique()->values()->all());
    }

    // ── Review of 7e18c8d0b, HIGH: the sweep makes progress past tickets that keep failing ──

    /** @return list<int> ids of $count deferred tickets a human must handle (allowed, no card) */
    private function escalatedTickets(int $count): array
    {
        $ids = [];
        foreach (range(1, $count) as $i) {
            $ids[] = SupportTicket::forceCreate(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'S', 'description' => 'S',
                'status' => SupportTicket::STATUS_OPEN, 'projectstasks_card_mode' => SupportTicket::CARD_ON_ESCALATION,
                'mida_automation' => ['state' => 'escalated']])->id;
        }

        return $ids;
    }

    public function test_the_51st_ticket_gets_its_card_although_the_first_50_always_fail(): void
    {
        $ids = $this->escalatedTickets(51);
        $last = end($ids);
        $tries = [];
        Http::fake(['board.test/*' => function ($request) use ($last, &$tries) {
            $id = $request->data()['ticket']['id'];
            $tries[$id] = ($tries[$id] ?? 0) + 1;

            return $id === $last ? Http::response(['ok' => true, 'taskId' => 'LF-51'], 201) : Http::response(['error' => 'down'], 503);
        }]);

        // Wherever the first window starts (cursor, or the clock when there is none), two runs
        // cover all 51.
        $this->artisan('tickets:sync-projectstasks');
        $this->artisan('tickets:sync-projectstasks');

        $this->assertSame('LF-51', SupportTicket::find($last)->projectstasks_task_id);
        // The failing ones stay pending and are retried: every one of them was tried at least once.
        $this->assertCount(51, $tries);
        $this->assertSame(1, $tries[$last]);
        foreach (array_slice($ids, 0, 50) as $id) {
            $this->assertNull(SupportTicket::find($id)->projectstasks_task_id);
        }
        $this->assertLessThanOrEqual(100, array_sum($tries), 'the limit stays 50 per run');
    }

    public function test_every_candidate_is_tried_within_ceil_n_over_limit_runs_and_failures_keep_retrying(): void
    {
        $ids = $this->escalatedTickets(120);
        $tries = [];
        Http::fake(['board.test/*' => function ($request) use (&$tries) {
            $id = $request->data()['ticket']['id'];
            $tries[$id] = ($tries[$id] ?? 0) + 1;

            return Http::response(['error' => 'down'], 503);
        }]);

        foreach (range(1, 3) as $run) {
            $before = array_sum($tries);
            $this->sweep(1);
            $this->assertSame(50, array_sum($tries) - $before, "run {$run} uses the whole window of 50");
        }
        $this->assertSame($ids, collect(array_keys($tries))->sort()->values()->all(), 'all 120 tried in 3 runs');
        foreach (range(4, 5) as $run) {
            $this->sweep(1);
        }
        // After wrapping, the failing tickets are tried again, evenly (250 tries over 120 tickets).
        $this->assertSame(250, array_sum($tries));
        $this->assertGreaterThanOrEqual(2, min($tries));
        $this->assertLessThanOrEqual(3, max($tries));
    }

    public function test_tickets_that_need_nothing_do_not_take_the_window(): void
    {
        // Deferred tickets that can never be sent (no card, no longer open) are left out in SQL.
        foreach (range(1, 60) as $i) {
            SupportTicket::forceCreate(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'S', 'description' => 'S',
                'status' => SupportTicket::STATUS_CLOSED, 'projectstasks_card_mode' => SupportTicket::CARD_ON_ESCALATION,
                'mida_automation' => ['state' => 'invalidated']]);
        }
        $ids = $this->escalatedTickets(1);
        $this->boardCreates();

        $this->sweep();

        Http::assertSentCount(1);
        $this->assertSame('LF-9001', SupportTicket::find($ids[0])->projectstasks_task_id);
    }

    // ── Review of 7e18c8d0b, MEDIUM-2: 30 real minutes across the Europe/Lisbon clock change ──

    private function inLisbon(\Closure $test): void
    {
        $tz = date_default_timezone_get();
        $app = config('app.timezone');
        config(['app.timezone' => 'Europe/Lisbon']);
        date_default_timezone_set('Europe/Lisbon');
        try {
            $test();
        } finally {
            config(['app.timezone' => $app]);
            date_default_timezone_set($tz);
        }
    }

    /** Created at $createdUtc (real instant); no card until $cardUtc - 1 s, card at $cardUtc. */
    private function assertFailsafeAt(string $createdUtc, string $cardUtc): void
    {
        $this->inLisbon(function () use ($createdUtc, $cardUtc) {
            $this->boardCreates();
            $this->travelTo(\Carbon\CarbonImmutable::parse($createdUtc, 'UTC'));
            $ticket = $this->open();
            $this->assertSame('queued', $ticket->mida_automation['state']);

            $this->travelTo(\Carbon\CarbonImmutable::parse($cardUtc, 'UTC')->subSecond());
            $this->sweep();
            $this->assertTrue(ProjectsTasksTicketSync::push($ticket));
            Http::assertNothingSent();

            $this->travelTo(\Carbon\CarbonImmutable::parse($cardUtc, 'UTC'));
            $this->sweep();
            $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        });
    }

    // Carbon's setTestNow() moves any instant inside the FIRST repeated hour one hour on (checked
    // on Carbon 3.11.4), so no checkpoint below is set inside 00:00-00:59 UTC on 2026-10-25.

    public function test_dst_end_a_ticket_from_the_second_repeated_hour_waits_30_real_minutes(): void
    {
        // 2026-10-25: 02:00 WEST -> 01:00 WET. 01:10 UTC is the SECOND 01:10 on the wall clock.
        $this->assertFailsafeAt('2026-10-25 01:10:00', '2026-10-25 01:40:00');
    }

    public function test_dst_end_a_repeated_wall_time_is_read_as_its_later_instant(): void
    {
        // A ticket from the FIRST 01:10 (WEST, 00:10 UTC) stores the same «01:10:00» as one from the
        // second: the value cannot tell them apart. It is read as the later instant, so the card
        // is never early (one hour late for the first-hour ticket).
        $latest = new \ReflectionMethod(ProjectsTasksTicketSync::class, 'latestInstant');
        $this->inLisbon(function () use ($latest) {
            foreach (['2026-10-25 01:10:00' => '2026-10-25 01:10:00', '2026-10-25 01:59:59' => '2026-10-25 01:59:59',
                '2026-10-25 00:59:59' => '2026-10-24 23:59:59', '2026-10-25 02:00:00' => '2026-10-25 02:00:00',
                '2026-03-29 00:59:59' => '2026-03-29 00:59:59', '2026-03-29 02:00:00' => '2026-03-29 01:00:00',
                '2026-07-15 12:00:00' => '2026-07-15 11:00:00'] as $wall => $utc) {
                $this->assertSame($utc, $latest->invoke(null, $wall)->utc()->format('Y-m-d H:i:s'), $wall);
            }
        });
        $this->inLisbon(function () {
            $this->boardCreates();
            $ticket = $this->open();
            SupportTicket::whereKey($ticket->id)->toBase()->update(['created_at' => '2026-10-25 01:10:00']);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-25 01:39:59', 'UTC'));
            $this->sweep();
            Http::assertNothingSent();
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-25 01:40:00', 'UTC'));
            $this->sweep();
            $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        });
    }

    public function test_dst_end_just_before_the_repeated_hour(): void
    {
        $this->assertFailsafeAt('2026-10-24 23:20:00', '2026-10-24 23:50:00');
    }

    public function test_dst_end_after_the_repeated_hour(): void
    {
        $this->assertFailsafeAt('2026-10-25 02:05:00', '2026-10-25 02:35:00');
    }

    public function test_dst_start_waits_30_real_minutes_across_the_skipped_hour(): void
    {
        // 2026-03-29: 01:00 WET -> 02:00 WEST. 00:50 UTC + 30 min = 01:20 UTC (02:20 on the wall).
        $this->assertFailsafeAt('2026-03-29 00:50:00', '2026-03-29 01:20:00');
    }

    public function test_an_ordinary_day_waits_exactly_30_minutes(): void
    {
        $this->assertFailsafeAt('2026-07-15 10:00:00', '2026-07-15 10:30:00');
    }

    // ── Review of 7e18c8d0b, MEDIUM-3: a 2xx without a valid task id is not a confirmation ───

    public static function invalidTaskIds(): array
    {
        return ['empty' => [''], 'spaces' => ['   '], 'no-break space' => ["\u{00A0}"], 'em space' => ["\u{2003}"],
            'ideographic space' => ["\u{3000}"], 'zero-width space' => ["\u{200B}"], 'tab' => ["\t"], 'newline inside' => ["LF-1\n"],
            'NUL inside' => ["LF\u{0000}1"], 'bell' => ["LF-1\u{0007}"], 'leading space' => [' LF-1'], 'too long' => [str_repeat('A', 41)],
            'number' => [1500], 'null' => [null], 'array' => [['LF-1']]];
    }

    #[DataProvider('invalidTaskIds')]
    public function test_an_invalid_task_id_is_never_stored_and_the_ticket_is_retried(mixed $taskId): void
    {
        $ticket = $this->open('tecnico');
        Http::fake(['board.test/*' => Http::sequence()
            ->push(['ok' => true, 'status' => 'created', 'taskId' => $taskId], 201)
            ->push(['ok' => true, 'status' => 'created', 'taskId' => 'LF-77'], 201)]);
        $this->assertTrue(ProjectsTasksTicketSync::push($ticket) === false);
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
        $this->assertNull($ticket->fresh()->projectstasks_synced_status);

        $this->sweep();

        $this->assertSame('LF-77', $ticket->fresh()->projectstasks_task_id);
        Http::assertSentCount(2);
    }

    public function test_valid_task_ids_are_stored_and_the_rule_is_the_same_everywhere(): void
    {
        foreach (['LF-1500', 'TK_1.a:b', 'ação-1', str_repeat('A', 40)] as $valid) {
            $this->assertTrue(ProjectsTasksTicketSync::validTaskId($valid), $valid);
        }
        foreach (array_column(self::invalidTaskIds(), 0) as $invalid) {
            $this->assertFalse(ProjectsTasksTicketSync::validTaskId($invalid), json_encode($invalid));
        }
    }

    public function test_a_legacy_blank_task_id_counts_as_no_card_and_is_sent_again(): void
    {
        $this->boardCreates('LF-88');
        $legacy = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'tecnico', 'title' => 'Antigo',
            'description' => 'S', 'status' => SupportTicket::STATUS_OPEN]);
        SupportTicket::whereKey($legacy->id)->toBase()->update(['projectstasks_task_id' => '   ', 'projectstasks_synced_status' => 'aberto']);

        $this->sweep();

        Http::assertSent(fn ($request) => $request->data()['event'] === 'created');
        $this->assertSame('LF-88', $legacy->fresh()->projectstasks_task_id);
    }

    public function test_a_legacy_valid_task_id_is_kept_and_not_sent_again(): void
    {
        $this->boardCreates();
        $legacy = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'tecnico', 'title' => 'Antigo',
            'description' => 'S', 'status' => SupportTicket::STATUS_OPEN]);
        SupportTicket::whereKey($legacy->id)->toBase()->update(['projectstasks_task_id' => 'LF-1500', 'projectstasks_synced_status' => 'aberto']);

        $this->sweep();

        Http::assertNothingSent();
        $this->assertSame('LF-1500', $legacy->fresh()->projectstasks_task_id);
    }

    // ── Review of 7e18c8d0b, MEDIUM-4: a manager's resolution or closure needs no card ────

    #[DataProvider('closedMeanwhile')]
    public function test_a_manager_resolving_or_closing_a_queued_deferred_ticket_creates_no_card(string $status): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        Notification::fake();

        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => $status])->assertSessionHasNoErrors();

        $this->assertSame('invalidated', $ticket->fresh()->mida_automation['state']);
        $this->travel(2)->hours();
        $this->sweep();
        config(['mida_ticket_support.enabled' => false]);
        $this->sweep();
        Http::assertNothingSent();
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
        // The author still gets the one status notice; no manager is alerted as for an escalation.
        Notification::assertSentToTimes($this->author, \App\Notifications\SupportTicketSiteAlertNotification::class, 1);
        Notification::assertNotSentTo($this->ceo, \App\Notifications\SupportTicketSiteAlertNotification::class);
    }

    public function test_a_deferred_ticket_reopened_by_a_manager_gets_its_card(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED]);
        Http::assertNothingSent();

        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_IN_REVIEW]);

        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
    }

    public function test_a_resolution_while_the_push_waits_for_the_lock_creates_no_card(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'invalidated'])]);
        $this->assertTrue(ProjectsTasksTicketSync::allowsCard($ticket->fresh()));
        SupportTicket::whereKey($ticket->id)->toBase()->update(['status' => SupportTicket::STATUS_CLOSED]);

        $this->assertTrue(ProjectsTasksTicketSync::push($ticket));
        Http::assertNothingSent();
    }

    public function test_an_immediate_ticket_resolved_by_a_manager_still_reaches_the_board(): void
    {
        $this->boardCreates();
        $ticket = $this->open('tecnico');
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);

        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED]);

        Http::assertSent(fn ($request) => $request->data()['event'] === 'status_changed' && $request->data()['ticket']['status'] === 'resolvido');
        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->projectstasks_synced_status);
    }

    public function test_a_deferred_ticket_with_a_card_keeps_its_status_in_sync_when_resolved(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated'])]);
        $this->sweep();
        $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);

        $this->actingAs($this->ceo)->patch(route('admin.tickets.update', $ticket->id), ['status' => SupportTicket::STATUS_RESOLVED]);

        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->projectstasks_synced_status);
        Http::assertSentCount(2);
    }
    // ── Round 4: the fail-safe is never early in any app × SQL-session timezone combination ──

    public static function timezoneCombos(): array
    {
        // [app timezone, SQL session time_zone, created at (UTC), extra minutes it may be late]
        // LF-100830: the session is named explicitly. This used to say «SYSTEM is Europe/Lisbon on
        // the test server», but the suite's MariaDB containers run with system_time_zone=UTC, so
        // every «session Lisbon» case silently tested UTC. The named zone needs the tz tables, which
        // the mariadb image loads (requireNamedTimezones()).
        $cases = [];
        foreach (['Europe/Lisbon' => 'app Lisbon', 'UTC' => 'app UTC'] as $app => $appLabel) {
            foreach (['Europe/Lisbon' => 'session Lisbon', '+00:00' => 'session UTC'] as $session => $sessionLabel) {
                foreach (['autumn, second repeated hour' => '2026-10-25 01:10:00', 'autumn, just before' => '2026-10-24 23:20:00',
                    'autumn, after' => '2026-10-25 02:05:00', 'spring, before the skipped hour' => '2026-03-29 00:50:00',
                    'spring, UTC wall time inside the skipped Lisbon hour' => '2026-03-29 01:30:00', 'ordinary day' => '2026-07-15 10:00:00'] as $when => $utc) {
                    // App UTC + session Lisbon on the spring day: see the dedicated test below.
                    if ($app === 'UTC' && $session === 'Europe/Lisbon' && str_starts_with($utc, '2026-03-29')) {
                        continue;
                    }
                    $cases["{$appLabel}, {$sessionLabel}, {$when}"] = [$app, $session, $utc, 0];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('timezoneCombos')]
    public function test_the_fail_safe_is_never_early_whatever_the_timezones(string $app, string $session, string $createdUtc, int $late): void
    {
        $tz = date_default_timezone_get();
        $appTz = config('app.timezone');
        config(['app.timezone' => $app]);
        date_default_timezone_set($app);
        if ($session === 'Europe/Lisbon') {
            $this->requireNamedTimezones();
        }
        DB::statement("SET time_zone = '{$session}'");
        try {
            $this->boardCreates();
            $created = \Carbon\CarbonImmutable::parse($createdUtc, 'UTC');
            $this->travelTo($created);
            $ticket = $this->open();

            $this->travelTo($created->addMinutes(30)->subSecond());
            $this->sweep();
            $this->assertTrue(ProjectsTasksTicketSync::push($ticket));
            Http::assertNothingSent();

            $this->travelTo($created->addMinutes(30 + $late));
            $this->sweep();
            $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id, 'stored created_at: '.$ticket->fresh()->getRawOriginal('created_at'));
        } finally {
            DB::statement("SET time_zone = 'SYSTEM'");
            config(['app.timezone' => $appTz]);
            date_default_timezone_set($tz);
        }
    }

    public function test_app_utc_with_a_lisbon_sql_session_cannot_write_inside_the_skipped_hour_and_the_card_is_late_not_early(): void
    {
        // PRE-EXISTING, platform-wide (not this PR): with APP_TIMEZONE=UTC and a Europe/Lisbon SQL
        // session, a UTC wall time of 01:xx on the spring day does not exist in Lisbon, so EVERY
        // TIMESTAMP write in that hour fails (1292), ticket creation included. For the fail-safe it
        // means late, never early: the card write fails at 01:20 UTC and goes through after 02:00.
        $tz = date_default_timezone_get();
        $appTz = config('app.timezone');
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        $this->requireNamedTimezones();
        // LF-100830: Lisbon by name, not SYSTEM (UTC on the suite's MariaDB containers).
        DB::statement("SET time_zone = 'Europe/Lisbon'");
        try {
            $this->boardCreates();
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-03-29 00:50:00', 'UTC'));
            $ticket = $this->open();
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-03-29 01:19:59', 'UTC'));
            $this->sweep();
            Http::assertNothingSent();
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-03-29 01:20:00', 'UTC'));
            try {
                ProjectsTasksTicketSync::push($ticket);
                $this->fail('expected the pre-existing 1292 write failure');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('1292', $e->getMessage());
            }
            $this->assertNull($ticket->fresh()->projectstasks_task_id);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-03-29 02:00:00', 'UTC'));
            $this->sweep();
            $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        } finally {
            DB::statement("SET time_zone = 'SYSTEM'");
            config(['app.timezone' => $appTz]);
            date_default_timezone_set($tz);
        }
    }

    // ── Round 4: the window keeps moving when the cursor is lost, with mixed candidates ──────

    /** Records which ticket ids reached the board; every reply is a failure. */
    private function failingBoard(array &$tries): void
    {
        Http::fake(['board.test/*' => function ($request) use (&$tries) {
            $tries[] = $request->data()['ticket']['id'];

            return Http::response(['error' => 'down'], 503);
        }]);
    }

    public function test_without_a_cursor_successive_scheduled_runs_still_cover_every_candidate(): void
    {
        // As with a cache that does not persist: the cursor is gone before every run.
        $ids = $this->escalatedTickets(120);
        $tries = [];
        $this->failingBoard($tries);
        foreach (range(1, 3) as $run) {
            \Illuminate\Support\Facades\Cache::forget(\App\Console\Commands\SyncSupportTicketsToProjectsTasks::CURSOR);
            $this->travel(15)->minutes();
            $this->sweep(1);
        }

        $this->assertCount(150, $tries);
        $this->assertSame($ids, collect($tries)->unique()->sort()->values()->all(), 'all 120 tried in 3 scheduled runs');
    }

    public function test_not_yet_eligible_candidates_take_slots_but_every_eligible_ticket_is_reached(): void
    {
        // 60 young deferred tickets (candidates, not yet eligible) interleaved with 60 eligible ones
        // that always fail: C = 120 candidates, so ceil(120 / 50) = 3 runs reach every eligible one.
        $eligible = [];
        foreach (range(1, 60) as $i) {
            SupportTicket::forceCreate(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'S', 'description' => 'S',
                'status' => SupportTicket::STATUS_OPEN, 'projectstasks_card_mode' => SupportTicket::CARD_ON_ESCALATION,
                'mida_automation' => ['state' => 'queued']]);
            $eligible[] = $this->escalatedTickets(1)[0];
        }
        $tries = [];
        $this->failingBoard($tries);
        foreach (range(1, 3) as $run) {
            $this->sweep(1);
        }

        $this->assertSame($eligible, collect($tries)->unique()->sort()->values()->all());
        // Fewer than 150 sends: the young tickets took slots without reaching the board.
        $this->assertLessThan(150, count($tries));
    }

    public function test_new_tickets_and_state_changes_while_the_cursor_moves(): void
    {
        $ids = $this->escalatedTickets(100);
        $tries = [];
        $this->failingBoard($tries);
        $this->sweep(1);
        // While the cursor is half-way: 5 are resolved (no longer sent) and 10 new ones arrive.
        $resolved = array_slice($ids, 70, 5);
        SupportTicket::whereKey($resolved)->update(['status' => SupportTicket::STATUS_RESOLVED]);
        $new = $this->escalatedTickets(10);
        $tries = [];
        foreach (range(1, 3) as $run) {
            $this->sweep(1);
        }

        $expected = collect([...array_diff($ids, $resolved), ...$new])->sort()->values()->all();
        $this->assertSame($expected, collect($tries)->unique()->sort()->values()->all());
        $this->assertSame([], array_values(array_intersect($resolved, $tries)), 'resolved deferred tickets get no card');
    }
    // ── Review of 2ccf1f952, HIGH-1: one ticket that throws must not cut the window ──────

    /** A real DB error on the card write of these tickets, after the board has answered 201. */
    private function failCardWriteOf(array $ids): void
    {
        DB::beforeExecuting(function (string $sql, array $bindings) use ($ids) {
            if (str_starts_with($sql, 'update `support_tickets`') && str_contains($sql, 'projectstasks_task_id')
                // The ticket id is the only integer binding (the write also carries the anonymisation markers).
                && array_filter($bindings, fn ($binding) => in_array($binding, $ids, true)) !== []) {
                throw new \RuntimeException('injected card write failure');
            }
        });
    }

    public static function throwingPositions(): array
    {
        return ['one ticket, first of its window' => [[0]], 'one ticket, mid-window' => [[24]],
            'three tickets at different positions' => [[0, 75, 149]], 'three adjacent tickets' => [[50, 51, 52]]];
    }

    #[DataProvider('throwingPositions')]
    public function test_a_ticket_that_throws_does_not_starve_the_rest_of_its_window(array $positions): void
    {
        $ids = $this->escalatedTickets(150);
        $bad = array_map(fn ($i) => $ids[$i], $positions);
        $this->boardCreates();
        $this->failCardWriteOf($bad);
        $logged = [];
        $this->app['events']->listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });

        foreach (range(1, 3) as $run) {
            $this->artisan('tickets:sync-projectstasks');
        }

        $carded = SupportTicket::whereKey($ids)->whereNotNull('projectstasks_task_id')->pluck('id')->all();
        $this->assertSame(array_values(array_diff($ids, $bad)), collect($carded)->sort()->values()->all(), 'every healthy ticket got its card');
        foreach ($bad as $id) {
            $this->assertNull(SupportTicket::find($id)->projectstasks_task_id, 'a failed write is never taken as created');
            $this->assertNull(SupportTicket::find($id)->projectstasks_synced_status);
        }
        $this->assertCount(150, Http::recorded(), 'each candidate was tried once in 3 runs');
        // Logged by id and exception class only.
        $failures = array_values(array_filter($logged, fn ($l) => str_contains($l, 'ticket failed')));
        $this->assertCount(count($bad), $failures);
        foreach ($failures as $line) {
            $this->assertStringContainsString('RuntimeException', $line);
            $this->assertStringNotContainsString('injected', $line);
        }
    }

    public function test_a_ticket_that_failed_is_retried_and_recovers_in_a_later_run(): void
    {
        $ids = $this->escalatedTickets(150);
        $bad = $ids[10];
        $this->boardCreates();
        $fail = true;
        DB::beforeExecuting(function (string $sql, array $bindings) use ($bad, &$fail) {
            if ($fail && str_starts_with($sql, 'update `support_tickets`') && str_contains($sql, 'projectstasks_task_id') && in_array($bad, $bindings, true)) {
                throw new \RuntimeException('injected card write failure');
            }
        });
        foreach (range(1, 3) as $run) {
            $this->artisan('tickets:sync-projectstasks');
        }
        $this->assertNull(SupportTicket::find($bad)->projectstasks_task_id);

        // The write works again: the next pass over its window stores the card.
        $fail = false;
        foreach (range(1, 3) as $run) {
            $this->artisan('tickets:sync-projectstasks');
        }

        $this->assertSame('LF-9001', SupportTicket::find($bad)->projectstasks_task_id);
        $this->assertSame(150, SupportTicket::whereKey($ids)->whereNotNull('projectstasks_task_id')->count());
        // The board saw it twice (the first reply was lost on our side): only LF-100507's upsert
        // by source + ticket id avoids a second card there (PR-5).
        $this->assertSame(2, collect(Http::recorded())->filter(fn ($r) => $r[0]->data()['ticket']['id'] === $bad)->count());
    }

    public function test_throwing_tickets_and_a_lost_cursor_still_reach_every_healthy_ticket(): void
    {
        $ids = $this->escalatedTickets(150);
        $bad = [$ids[0], $ids[75], $ids[149]];
        $this->boardCreates();
        $this->failCardWriteOf($bad);
        // With no cursor the start comes from the clock over a list that shrinks as tickets get
        // their card, so coverage is eventual rather than exactly 3 runs; it must not stall.
        $runs = 0;
        while (SupportTicket::whereKey($ids)->whereNotNull('projectstasks_task_id')->count() < 147 && $runs < 10) {
            \Illuminate\Support\Facades\Cache::forget(\App\Console\Commands\SyncSupportTicketsToProjectsTasks::CURSOR);
            $this->travel(15)->minutes();
            $this->artisan('tickets:sync-projectstasks');
            $runs++;
        }

        $this->assertSame(147, SupportTicket::whereKey($ids)->whereNotNull('projectstasks_task_id')->count(), "after {$runs} runs");
        $this->assertLessThanOrEqual(5, $runs);
        fwrite(STDERR, "lost-cursor coverage: 147 healthy tickets in {$runs} runs
");
    }

    public function test_a_window_in_which_every_ticket_throws_is_reported_not_hidden(): void
    {
        $ids = $this->escalatedTickets(3);
        $this->boardCreates();
        $this->failCardWriteOf($ids);

        $this->expectException(\RuntimeException::class);
        try {
            $this->artisan('tickets:sync-projectstasks');
        } finally {
            Http::assertSentCount(3);
            $this->assertSame(0, SupportTicket::whereKey($ids)->whereNotNull('projectstasks_task_id')->count());
        }
    }

    public function test_a_lost_database_connection_stops_the_run_at_once(): void
    {
        $ids = $this->escalatedTickets(5);
        $this->boardCreates();
        DB::beforeExecuting(function (string $sql, array $bindings) use ($ids) {
            if (str_starts_with($sql, 'update `support_tickets`') && in_array($ids[1], $bindings, true)) {
                throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        });

        try {
            $this->artisan('tickets:sync-projectstasks');
            $this->fail('a lost connection must not be swallowed');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('gone away', $e->getMessage());
        }
        // It stopped at the second ticket: the third and later were not sent in this run.
        Http::assertSentCount(2);
    }

    // ── Review of 2ccf1f952, MEDIUM-2: fixed-offset timezones have no transitions ──────────

    public static function fixedOffsetZones(): array
    {
        return ['GMT' => ['GMT', 0], 'UTC' => ['UTC', 0], '+01:00' => ['+01:00', 3600], '-03:30' => ['-03:30', -12600],
            'Etc/GMT-2 (= UTC+2)' => ['Etc/GMT-2', 7200], 'Asia/Kolkata (no DST)' => ['Asia/Kolkata', 19800]];
    }

    #[DataProvider('fixedOffsetZones')]
    public function test_latest_instant_supports_zones_without_transitions(string $zone, int $offset): void
    {
        $appTz = config('app.timezone');
        config(['app.timezone' => $zone]);
        try {
            $instant = (new \ReflectionMethod(ProjectsTasksTicketSync::class, 'latestInstant'))->invoke(null, '2026-10-25 01:10:00');
            $this->assertSame(\Carbon\CarbonImmutable::parse('2026-10-25 01:10:00', 'UTC')->getTimestamp() - $offset, $instant->getTimestamp());
        } finally {
            config(['app.timezone' => $appTz]);
        }
    }

    public function test_the_fail_safe_waits_exactly_30_minutes_with_app_timezone_gmt(): void
    {
        $tz = date_default_timezone_get();
        $appTz = config('app.timezone');
        config(['app.timezone' => 'GMT']);
        date_default_timezone_set('GMT');
        try {
            $this->boardCreates();
            $created = \Carbon\CarbonImmutable::parse('2026-10-25 01:10:00', 'UTC');
            $this->travelTo($created);
            $ticket = $this->open();
            $this->travelTo($created->addMinutes(30)->subSecond());
            $this->sweep();
            Http::assertNothingSent();
            $this->travelTo($created->addMinutes(30));
            $this->sweep();
            $this->assertSame('LF-9001', $ticket->fresh()->projectstasks_task_id);
        } finally {
            config(['app.timezone' => $appTz]);
            date_default_timezone_set($tz);
        }
    }

    public function test_lisbon_keeps_the_conservative_reading_after_the_fixed_offset_fix(): void
    {
        $latest = new \ReflectionMethod(ProjectsTasksTicketSync::class, 'latestInstant');
        $this->inLisbon(function () use ($latest) {
            $this->assertSame('2026-10-25 01:10:00', $latest->invoke(null, '2026-10-25 01:10:00')->utc()->format('Y-m-d H:i:s'));
            $this->assertSame('2026-07-15 10:00:00', $latest->invoke(null, '2026-07-15 11:00:00')->utc()->format('Y-m-d H:i:s'));
        });
    }

    /**
     * LF-100830: a named SQL time zone needs the server's tz tables. Fail loudly when they are
     * missing instead of letting `SET time_zone` error out somewhere less obvious.
     */
    private function requireNamedTimezones(): void
    {
        $converted = DB::selectOne("SELECT CONVERT_TZ('2026-03-29 01:20:00', 'UTC', 'Europe/Lisbon') AS t")->t;
        $this->assertSame('2026-03-29 02:20:00', $converted,
            'This test needs MariaDB/MySQL time zone tables (mysql_tzinfo_to_sql); the mariadb image loads them.');
    }
}
