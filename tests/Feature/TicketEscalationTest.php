<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeSupportTicket;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaManualService;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\ProjectsTasksTicketSync;
use App\Services\Tickets\TicketEscalation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

/**
 * LF-100391 Slice 2, PR-2: every hand-off of a ticket to a human goes through TicketEscalation:
 * escalated_at + escalation_reason once, one alert to support, and the ProjectsTasks card (the
 * PR-1 gate). Synthetic data only; the board is Http::fake; no worker runs the Mida queue.
 */
class TicketEscalationTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $ceo;

    private User $admin;

    private object $manual;

    private object $provider;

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
        $this->admin = User::factory()->create(['name' => 'Admin Sintético']);
        $this->admin->assignRole('SuperAdmin');
        Notification::fake();
        config(['mida_ticket_support.enabled' => true, 'services.mida.enabled' => true,
            'mida_ticket_support.publish_answers' => true, 'mida_ticket_support.general_knowledge' => false,
            'mida_ticket_support.inform_escalation' => false,
            'services.projectstasks.tickets_url' => 'https://board.test/api/ingest/tickets',
            'services.projectstasks.tickets_secret' => 'segredo-sintetico', 'services.projectstasks.tickets_project' => 'lf-seguros']);
        $this->manual = Mockery::mock(MidaManualService::class);
        $this->manual->shouldReceive('search')->byDefault()->andReturn([]);
        $this->provider = new class implements MidaProvider
        {
            public int $calls = 0;

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                throw new \RuntimeException('synthetic provider down');
            }

            public function name(): string
            {
                return 'synthetic';
            }
        };
        $this->app->instance(MidaManualService::class, $this->manual);
        $this->app->instance(MidaProvider::class, $this->provider);
        // These tests are about escalating a deferred ticket (no card until a human is needed),
        // which PR-3 turns on for good; the PR-1 interlock (TalkBawt #90) would give every ticket
        // its card at submission. The interlock-on tests below set it back explicitly.
        $this->interlock = ProjectsTasksTicketSync::$interlockUntilPr3;
        ProjectsTasksTicketSync::$interlockUntilPr3 = false;
    }

    private bool $interlock;

    protected function tearDown(): void
    {
        ProjectsTasksTicketSync::$interlockUntilPr3 = $this->interlock;
        parent::tearDown();
    }

    private function boardCreates(): void
    {
        Http::fake(['board.test/*' => fn ($request) => Http::response(['ok' => true, 'taskId' => 'LF-'.$request->data()['ticket']['id']], 201)]);
    }

    private function open(string $title = 'Como guardo um rascunho?', string $description = 'Quero guardar e continuar depois.'): SupportTicket
    {
        $this->actingAs($this->author)->post(route('tickets.store'), ['category' => 'duvida', 'title' => $title, 'description' => $description])
            ->assertSessionHasNoErrors();

        return SupportTicket::where('user_id', $this->author->id)->latest('id')->firstOrFail();
    }

    private function process(SupportTicket $ticket, bool $failed = false): string
    {
        return app(MidaAutomaticTicketSupport::class)->process($ticket->id, $ticket->fresh()->mida_automation['fingerprint'], $failed);
    }

    private function escalationAlerts(): int
    {
        $count = 0;
        foreach ([$this->ceo, $this->admin] as $manager) {
            $count += Notification::sent($manager, SupportTicketSiteAlertNotification::class,
                fn ($n) => $n->event === SupportTicketSiteAlertNotification::ESCALATED)->count();
        }

        return $count;
    }

    private function assertEscalated(SupportTicket $ticket, string $reason): void
    {
        $ticket = $ticket->fresh();
        $this->assertNotNull($ticket->escalated_at);
        $this->assertSame($reason, $ticket->escalation_reason);
        $this->assertSame('escalated', $ticket->mida_automation['state']);
        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->status, 'escalation never changes the status');
    }

    // ── Each PR-2 path ────────────────────────────────────────────────────────────────

    public function test_mida_deciding_a_human_must_answer_escalates_once_with_one_alert_and_one_card(): void
    {
        // Preflight: a security question never reaches the model.
        $this->boardCreates();
        $ticket = $this->open('Permissões', 'Preciso de permissões de gestor.');
        Notification::fake();

        $this->assertSame('done', $this->process($ticket));

        $this->assertEscalated($ticket, TicketEscalation::MIDA_ESCALATED);
        $this->assertSame(2, $this->escalationAlerts(), 'one per manager');
        Http::assertSentCount(1);
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
        $this->assertSame(0, $this->provider->calls);

        // A retry of the same job, and a third call: nothing more.
        $this->assertSame('done', $this->process($ticket));
        $this->assertSame('done', $this->process($ticket));
        $this->assertSame(2, $this->escalationAlerts());
        Http::assertSentCount(1);
    }

    public function test_mida_without_an_authorised_manual_source_escalates_as_mida_escalated(): void
    {
        $this->boardCreates();
        $ticket = $this->open();

        $this->process($ticket);

        $this->assertEscalated($ticket, TicketEscalation::MIDA_ESCALATED);
        $this->assertSame('missing_information', $ticket->fresh()->mida_automation['reason']);
    }

    public function test_a_failing_model_escalates_as_mida_failure(): void
    {
        $this->boardCreates();
        $this->manual->shouldReceive('search')->andReturn([['slug' => 'perfil']]);
        \App\Models\ManualArticle::create(['slug' => 'perfil', 'title' => 'Perfil', 'category' => 'Geral', 'body' => 'Abra o Perfil e guarde.',
            'status' => 'published', 'include_in_mida' => true, 'is_general' => true]);
        $ticket = $this->open();

        $this->process($ticket);

        $this->assertSame(1, $this->provider->calls);
        $this->assertEscalated($ticket, TicketEscalation::MIDA_FAILURE);
        $this->assertSame('service_failure', $ticket->fresh()->mida_automation['reason']);
    }

    public function test_a_job_that_failed_for_good_escalates_as_mida_failure(): void
    {
        $this->boardCreates();
        $ticket = $this->open();

        $this->process($ticket, failed: true);

        $this->assertEscalated($ticket, TicketEscalation::MIDA_FAILURE);
        $this->assertSame('automatic.job_failed', $ticket->fresh()->mida_automation['provenance']['rule_id']);
        $this->assertSame(2, $this->escalationAlerts() - 0);
    }

    public function test_mida_switched_off_in_services_escalates_as_mida_failure(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        config(['services.mida.enabled' => false]);

        $this->process($ticket);

        $this->assertEscalated($ticket, TicketEscalation::MIDA_FAILURE);
        $this->assertSame('automatic.mida_disabled', $ticket->fresh()->mida_automation['provenance']['rule_id']);
    }

    public function test_an_enqueue_failure_escalates_with_a_real_alert_and_the_card_after_the_response(): void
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
        $this->boardCreates();

        $ticket = $this->open();

        $this->assertEscalated($ticket, TicketEscalation::MIDA_ENQUEUE_FAILED);
        $this->assertSame(2, $this->escalationAlerts());
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
    }

    public function test_not_resolved_escalates_with_one_alert_and_the_card(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $fingerprint = MidaAutomaticTicketSupport::fingerprint($ticket);
        $answer = new SupportTicketComment;
        $answer->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'r'.$ticket->id),
            'mida_provenance' => ['kind' => 'answer', 'fingerprint' => $fingerprint, 'rule_id' => null, 'sources' => []], 'body' => 'Resposta sintética.'])->save();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered',
            'fingerprint' => $fingerprint, 'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => true])]);
        Notification::fake();

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasNoErrors();
        // Pressing it again is refused and alerts nobody.
        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved']);

        $this->assertEscalated($ticket, TicketEscalation::AUTHOR_UNRESOLVED);
        $this->assertSame('author_unresolved', $ticket->fresh()->mida_automation['reason']);
        $this->assertSame(2, $this->escalationAlerts());
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
        Http::assertSentCount(1);
    }

    // ── Stale recovery (mida_stale) ───────────────────────────────────────────────────

    private function stale(int $exit = 0): void
    {
        $this->artisan('tickets:escalate-stale-mida')->assertExitCode($exit);
    }

    public function test_a_ticket_still_queued_after_30_minutes_is_escalated_once_not_at_29(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        Notification::fake();

        $this->travel(29)->minutes();
        $this->stale();
        $this->assertNull($ticket->fresh()->escalated_at);
        Http::assertNothingSent();

        $this->travel(2)->minutes();
        $this->stale();
        $this->stale();

        $this->assertEscalated($ticket, TicketEscalation::MIDA_STALE);
        $this->assertSame('automatic.stale', $ticket->fresh()->mida_automation['provenance']['rule_id']);
        $this->assertSame(2, $this->escalationAlerts());
        Http::assertSentCount(1);
    }

    public function test_a_ticket_whose_job_is_running_is_left_for_the_next_run(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->travel(40)->minutes();
        $lock = Cache::lock('mida-ticket-auto:'.$ticket->id, 600);
        $this->assertTrue($lock->get());

        $this->stale();
        $this->assertNull($ticket->fresh()->escalated_at);

        $lock->release();
        $this->stale();
        $this->assertEscalated($ticket, TicketEscalation::MIDA_STALE);
    }

    public function test_a_job_that_runs_after_the_stale_escalation_publishes_nothing_and_alerts_no_one(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->travel(40)->minutes();
        $this->stale();
        Notification::fake();

        $this->assertSame('done', $this->process($ticket));

        $this->assertEscalated($ticket, TicketEscalation::MIDA_STALE);
        $this->assertSame(0, $ticket->comments()->count());
        $this->assertSame(0, $this->provider->calls);
        Notification::assertNothingSent();
    }

    public function test_the_stale_recovery_runs_with_the_flag_off(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        config(['mida_ticket_support.enabled' => false]);
        $this->travel(31)->minutes();

        $this->stale();

        $this->assertEscalated($ticket, TicketEscalation::MIDA_STALE);
    }

    public function test_a_ticket_whose_queued_write_failed_is_escalated_from_its_creation_time(): void
    {
        $this->boardCreates();
        DB::beforeExecuting(function (string $sql, array $bindings) {
            if (str_starts_with($sql, 'update') && str_contains(implode('|', array_map('strval', $bindings)), '"state":"queued"')) {
                throw new \RuntimeException('injected write failure');
            }
        });
        $ticket = $this->open();
        $this->assertNull($ticket->mida_automation);

        $this->travel(31)->minutes();
        $this->stale();

        $this->assertEscalated($ticket, TicketEscalation::MIDA_STALE);
    }

    public function test_resolved_or_closed_tickets_and_answered_ones_are_not_taken_by_the_stale_recovery(): void
    {
        $this->boardCreates();
        $resolved = $this->open();
        SupportTicket::whereKey($resolved->id)->toBase()->update(['status' => SupportTicket::STATUS_RESOLVED]);
        $answered = $this->open();
        SupportTicket::whereKey($answered->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered'])]);
        $this->travel(2)->hours();

        $this->stale();

        $this->assertNull($resolved->fresh()->escalated_at);
        $this->assertNull($answered->fresh()->escalated_at);
        Http::assertNothingSent();
    }

    public function test_a_legacy_immediate_ticket_stuck_queued_is_escalated_and_keeps_its_one_card(): void
    {
        $this->boardCreates();
        config(['mida_ticket_support.enabled' => false]);
        $legacy = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Antigo',
            'description' => 'Sintético.', 'status' => SupportTicket::STATUS_OPEN]);
        ProjectsTasksTicketSync::push($legacy);
        Http::assertSentCount(1);
        SupportTicket::whereKey($legacy->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'queued',
            'fingerprint' => 'x', 'queued_at' => now()->toISOString()])]);
        $this->travel(31)->minutes();

        $this->stale();

        $this->assertEscalated($legacy, TicketEscalation::MIDA_STALE);
        Http::assertSentCount(1);
        $this->assertNull($legacy->fresh()->projectstasks_card_mode);
    }

    public function test_a_failed_alert_keeps_nothing_and_the_next_stale_run_escalates_it(): void
    {
        $this->boardCreates();
        $ticket = $this->open();
        $this->travel(31)->minutes();
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('alerts down'));

        $this->stale(1);
        $this->assertNull($ticket->fresh()->escalated_at);
        $this->assertSame('queued', $ticket->fresh()->mida_automation['state']);

        Notification::swap(new \Illuminate\Support\Testing\Fakes\NotificationFake);
        $this->stale();
        $this->assertEscalated($ticket, TicketEscalation::MIDA_STALE);
    }

    // ── The service itself ─────────────────────────────────────────────────────────────

    public function test_the_first_reason_wins_and_unknown_reasons_are_refused(): void
    {
        $ticket = $this->open();
        $this->assertTrue(TicketEscalation::mark($ticket->id, TicketEscalation::MIDA_FAILURE));
        $this->assertFalse(TicketEscalation::mark($ticket->id, TicketEscalation::AUTHOR_UNRESOLVED));
        $this->assertSame(TicketEscalation::MIDA_FAILURE, $ticket->fresh()->escalation_reason);

        $this->expectException(\InvalidArgumentException::class);
        TicketEscalation::mark($ticket->id, 'free text reason');
    }

    public function test_concurrent_escalation_paths_give_one_alert_and_one_card(): void
    {
        // The ticket is also stale-eligible, so the stale recovery races the Mida job.
        $ticket = $this->open();
        $this->travel(31)->minutes();
        // The real in-app database channel: the per-ticket key is checked against stored alerts.
        Notification::swap(new \Illuminate\Notifications\ChannelManager($this->app));
        $events = [];
        Http::fake(['board.test/*' => function ($request) use ($ticket, &$events) {
            $events[] = $request->data()['event'];
            if (count($events) === 1) {
                // While process() creates the card (holding the Mida lock), the stale recovery and
                // a retry of the job arrive.
                $this->artisan('tickets:escalate-stale-mida')->assertExitCode(0);
                $this->assertSame('busy', $this->process($ticket));
            }

            return Http::response(['ok' => true, 'taskId' => 'LF-'.$ticket->id], 201);
        }]);

        $this->assertSame('done', $this->process($ticket));
        $this->assertSame('done', $this->process($ticket));
        $this->stale();

        $this->assertSame(['created'], $events);
        $this->assertSame(2, DB::table('notifications')->where('data', 'like', '%support_ticket_escalated%')->count(), 'one per manager');
        $this->assertSame(1, $this->ceo->notifications()->where('data', 'like', '%support_ticket_escalated%')->count());
        $this->assertEscalated($ticket, TicketEscalation::MIDA_ESCALATED);
    }

    public function test_a_board_failure_leaves_the_card_to_the_sweep_and_an_invalid_id_confirms_nothing(): void
    {
        $ticket = $this->open();
        Http::fake(['board.test/*' => Http::sequence()->push(['error' => 'down'], 503)->push(['ok' => true, 'taskId' => '   '], 201)
            ->push(['ok' => true, 'taskId' => 'LF-77'], 201)]);

        // The escalation's own card attempt (process()) meets a 503.
        $this->assertSame('done', $this->process($ticket, failed: true));
        $this->assertEscalated($ticket, TicketEscalation::MIDA_FAILURE);
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(1);
        $this->assertNull($ticket->fresh()->projectstasks_task_id);
        $this->artisan('tickets:sync-projectstasks')->assertExitCode(0);

        $this->assertSame('LF-77', $ticket->fresh()->projectstasks_task_id);
        $this->assertNotNull($ticket->fresh()->escalated_at);
    }

    public function test_logs_carry_ids_and_codes_only_and_pages_expose_no_escalation_field(): void
    {
        $logged = [];
        $this->app['events']->listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });
        Http::fake(['board.test/*' => Http::response(['error' => 'down'], 503)]);
        $ticket = $this->open('Título Sintético Único', 'Descrição Sintética Única');
        $this->travel(31)->minutes();
        $this->stale();

        $this->assertNotEmpty(array_filter($logged, fn ($l) => str_contains($l, 'mida_stale')));
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('Sintética Única', $line);
            $this->assertStringNotContainsString('Sintético Único', $line);
            $this->assertStringNotContainsString('Autor Sintético', $line);
        }
        foreach ([$this->author, $this->ceo] as $viewer) {
            $this->actingAs($viewer)->get(route('tickets.show', $ticket->id))->assertInertia(fn (Assert $page) => $page
                ->missing('ticket.escalation_reason')->missing('ticket.escalated_at'));
        }
        $this->actingAs($this->author)->get(route('tickets.show', $ticket->id))->assertInertia(fn (Assert $page) => $page
            ->where('midaAutomation', null));
    }
    // ── Pending escalation alerts: an escalation recorded by process() is always delivered ──

    /** Alerts stored in the real in-app channel (the per-ticket key is checked against them). */
    private function realAlerts(): void
    {
        Notification::swap(new \Illuminate\Notifications\ChannelManager($this->app));
    }

    private function storedEscalationAlerts(): int
    {
        return DB::table('notifications')->where('data', 'like', '%support_ticket_escalated%')->count();
    }

    /** process() escalates (preflight: no model call) while every alert fails, as a job would. */
    private function escalatedWithAFailedAlert(): SupportTicket
    {
        $this->boardCreates();
        $ticket = $this->open('Permissões', 'Preciso de permissões de gestor.');
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('alerts down'));
        try {
            $this->process($ticket);
            $this->fail('the failed alert must surface, so the job retries');
        } catch (\RuntimeException $e) {
            $this->assertSame('alerts down', $e->getMessage());
        }
        $audit = $ticket->fresh()->mida_automation;
        $this->assertSame(['escalated', false], [$audit['state'], $audit['notified']]);
        $this->assertSame(TicketEscalation::MIDA_ESCALATED, $ticket->fresh()->escalation_reason);

        return $ticket;
    }

    public function test_the_flag_turned_off_between_the_escalation_and_its_delivery_still_alerts_once(): void
    {
        $this->boardCreates();
        $ticket = $this->open('Permissões', 'Preciso de permissões de gestor.');
        $this->realAlerts();
        // The flag goes off right after the escalation is recorded, before deliver() runs.
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'escalation_reason')) {
                config(['mida_ticket_support.enabled' => false]);
            }
        });

        $this->assertSame('done', $this->process($ticket));

        $this->assertFalse((bool) config('mida_ticket_support.enabled'));
        $this->assertSame(2, $this->storedEscalationAlerts(), 'one per manager');
        $this->assertTrue($ticket->fresh()->mida_automation['notified']);
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_an_alert_that_failed_is_delivered_by_a_later_run_even_with_the_flag_off(): void
    {
        $ticket = $this->escalatedWithAFailedAlert();
        config(['mida_ticket_support.enabled' => false]);
        $this->realAlerts();

        // A retry of the job does nothing with the flag off: no Mida work, no alert.
        $this->assertSame('done', $this->process($ticket));
        $this->assertSame(0, $this->storedEscalationAlerts());

        $this->stale();
        $this->stale();
        $this->stale();

        $this->assertSame(2, $this->storedEscalationAlerts());
        $this->assertTrue($ticket->fresh()->mida_automation['notified']);
        $this->assertSame(TicketEscalation::MIDA_ESCALATED, $ticket->fresh()->escalation_reason, 'the first reason stays');
        $this->assertSame([0, 0], [$this->provider->calls, $ticket->comments()->count()], 'no Mida generation while disabled');
    }

    public function test_a_temporary_alert_failure_is_retried_on_the_next_run(): void
    {
        $ticket = $this->escalatedWithAFailedAlert();
        // Still failing on the first recovery run.
        $this->stale(1);
        $this->assertFalse($ticket->fresh()->mida_automation['notified']);

        $this->realAlerts();
        $this->stale();

        $this->assertSame(2, $this->storedEscalationAlerts());
        $this->assertTrue($ticket->fresh()->mida_automation['notified']);
    }

    public function test_a_partly_sent_alert_is_completed_without_duplicates(): void
    {
        // One manager was alerted before the failure; the retry alerts only the other one.
        $ticket = $this->escalatedWithAFailedAlert();
        $this->realAlerts();
        \App\Services\Tickets\SupportTicketReplyNotifier::notifySupport(
            SupportTicket::find($ticket->id)->forceFill(['assigned_to' => null]), 'escalation:'.$ticket->id);
        $this->assertSame(2, $this->storedEscalationAlerts());
        DB::table('notifications')->where('notifiable_id', $this->admin->id)->delete();

        $this->stale();
        $this->stale();

        $this->assertSame(1, $this->ceo->notifications()->count());
        $this->assertSame(1, $this->admin->notifications()->count());
    }

    public function test_the_recovery_waits_for_a_job_that_holds_the_ticket(): void
    {
        $ticket = $this->escalatedWithAFailedAlert();
        $this->realAlerts();
        $lock = Cache::lock('mida-ticket-auto:'.$ticket->id, 600);
        $this->assertTrue($lock->get());

        $this->stale();
        $this->assertSame(0, $this->storedEscalationAlerts());

        $lock->release();
        $this->stale();
        $this->assertSame(2, $this->storedEscalationAlerts());
    }

    public function test_the_recovery_and_a_job_retry_together_alert_once(): void
    {
        $ticket = $this->escalatedWithAFailedAlert();
        $this->realAlerts();

        $this->assertSame('done', $this->process($ticket));
        $this->stale();
        $this->assertSame('done', $this->process($ticket));

        $this->assertSame(2, $this->storedEscalationAlerts());
    }

    public function test_legacy_and_answered_tickets_are_not_touched_by_the_alert_recovery(): void
    {
        $this->realAlerts();
        // An escalation from before PR-2 (no escalated_at) and an answer: never alerted here.
        $legacy = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Antigo',
            'description' => 'S', 'status' => SupportTicket::STATUS_OPEN]);
        SupportTicket::whereKey($legacy->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated', 'fingerprint' => 'x', 'notified' => false])]);
        $answered = SupportTicket::create(['user_id' => $this->author->id, 'category' => 'duvida', 'title' => 'Resposta',
            'description' => 'S', 'status' => SupportTicket::STATUS_OPEN]);
        SupportTicket::whereKey($answered->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered', 'fingerprint' => 'y',
            'notified' => false, 'author_informed' => true]), 'escalated_at' => now()]);

        $this->stale();

        $this->assertSame(0, DB::table('notifications')->count());
    }
    // ── With the PR-1 interlock on (as shipped until PR-3) ───────────────────────────────

    private function interlockOn(): void
    {
        ProjectsTasksTicketSync::$interlockUntilPr3 = true;
    }

    private function createdEvents(): int
    {
        return Http::recorded()->filter(fn ($r) => $r[0]->data()['event'] === 'created')->count();
    }

    public function test_with_the_interlock_on_a_mida_escalation_reuses_the_card_made_at_submission(): void
    {
        $this->interlockOn();
        $this->boardCreates();
        $ticket = $this->open('Permissões', 'Preciso de permissões de gestor.');
        $this->assertSame(\App\Models\SupportTicket::CARD_IMMEDIATE, $ticket->projectstasks_card_mode);
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id, 'card at submission');
        Notification::fake();

        $this->assertSame('done', $this->process($ticket));
        $this->assertSame('done', $this->process($ticket));

        $this->assertEscalated($ticket, TicketEscalation::MIDA_ESCALATED);
        $this->assertSame(2, $this->escalationAlerts(), 'one per manager');
        $this->assertSame(1, $this->createdEvents(), 'never a second card');
    }

    public function test_with_the_interlock_on_the_stale_recovery_escalates_without_a_second_card(): void
    {
        $this->interlockOn();
        $this->boardCreates();
        $ticket = $this->open();
        Notification::fake();
        $this->travel(31)->minutes();

        $this->stale();
        $this->stale();

        $this->assertEscalated($ticket, TicketEscalation::MIDA_STALE);
        $this->assertSame(2, $this->escalationAlerts());
        $this->assertSame(1, $this->createdEvents());
    }

    public function test_with_the_interlock_on_not_resolved_escalates_on_the_existing_card(): void
    {
        $this->interlockOn();
        $this->boardCreates();
        $ticket = $this->open();
        $fingerprint = MidaAutomaticTicketSupport::fingerprint($ticket);
        $answer = new SupportTicketComment;
        $answer->forceFill(['support_ticket_id' => $ticket->id, 'user_id' => null, 'mida_key' => hash('sha256', 'i'.$ticket->id),
            'mida_provenance' => ['kind' => 'answer', 'fingerprint' => $fingerprint, 'rule_id' => null, 'sources' => []], 'body' => 'Resposta sintética.'])->save();
        SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode(['state' => 'answered',
            'fingerprint' => $fingerprint, 'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => true])]);
        Notification::fake();

        $this->actingAs($this->author)->post(route('tickets.mida-feedback', $ticket->id), ['comment_id' => $answer->id, 'feedback' => 'unresolved'])
            ->assertSessionHasNoErrors();

        $this->assertEscalated($ticket, TicketEscalation::AUTHOR_UNRESOLVED);
        $this->assertSame(2, $this->escalationAlerts());
        $this->assertSame(1, $this->createdEvents());
        $this->assertSame('LF-'.$ticket->id, $ticket->fresh()->projectstasks_task_id);
    }

    public function test_the_interlock_value_is_restored_between_tests(): void
    {
        // setUp turned it off for the deferral tests; tearDown puts back whatever it was.
        $this->assertFalse(ProjectsTasksTicketSync::$interlockUntilPr3);
        $this->assertTrue($this->interlock, 'the interlock ships on');
    }
}
